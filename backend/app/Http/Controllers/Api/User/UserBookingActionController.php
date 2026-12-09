<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class UserBookingActionController extends Controller
{
    private function getBooking(Request $request, int $bookingId)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return null;
        }

        return DB::table('DatVe')
            ->where('MaDatVe', $bookingId)
            ->where('MaNguoiDung', $user->MaNguoiDung)
            ->first();
    }

    /**
     * Coi cả khoản đã hoàn tiền là khoản thanh toán đã được xử lý.
     * Điều này ngăn luồng hủy đơn chưa thanh toán chạy trên đơn đã hoàn tiền.
     */
    private function isPaid(int $bookingId): bool
    {
        return DB::table('ThanhToan')
            ->where('MaDatVe', $bookingId)
            ->whereIn('TrangThai', ['DaThanhToan', 'DaHoanTien'])
            ->exists();
    }

    private function hasMatchedTransfer(int $bookingId): bool
    {
        return DB::table('sepay_webhook_events as e')
            ->join(
                'sepay_payment_requests as r',
                'e.payment_request_id',
                '=',
                'r.id'
            )
            ->where('r.booking_id', $bookingId)
            ->whereIn('e.match_status', [
                'matched',
                'cancellation_in_progress',
            ])
            ->exists();
    }

    private function duffelClient()
    {
        $token = config('services.duffel.token');
        $baseUrl = rtrim(
            (string) config('services.duffel.base_url', ''),
            '/'
        );

        if (!$token || !$baseUrl) {
            throw new \RuntimeException(
                'Chưa cấu hình Duffel API.'
            );
        }

        return [
            Http::withToken($token)
                ->acceptJson()
                ->withHeaders(['Duffel-Version' => 'v2'])
                ->connectTimeout(10)
                ->timeout(30),
            $baseUrl,
        ];
    }

    /**
     * Tạo báo giá hủy Duffel.
     * Chưa hủy đơn ở bước này.
     */
    public function quoteCancellation(
        Request $request,
        int $bookingId
    ) {
        $booking = $this->getBooking($request, $bookingId);

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy đơn đặt vé hoặc bạn không có quyền truy cập.',
            ], 404);
        }

        if (
            $booking->NguonDatVe !== 'Duffel' ||
            empty($booking->MaOrderDuffel)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn đặt vé này không có Order Duffel để hủy tự động.',
            ], 422);
        }

        if ($booking->TrangThai !== 'ChoThanhToan') {
            return response()->json([
                'success' => false,
                'message' => 'Chỉ hỗ trợ hủy đơn đang chờ thanh toán.',
            ], 409);
        }

        if ($this->isPaid($bookingId)) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn đã thanh toán. Vui lòng gửi yêu cầu hoàn tiền.',
            ], 409);
        }

        if ($this->hasMatchedTransfer($bookingId)) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn đã có giao dịch chuyển khoản cần được Admin kiểm tra. Chưa thể hủy tự động.',
            ], 409);
        }

        $existing = DB::table('booking_cancellations')
            ->where('booking_id', $bookingId)
            ->orderByDesc('id')
            ->first();

        if ($existing) {
            if ($existing->status === 'confirmed') {
                return response()->json([
                    'success' => false,
                    'message' => 'Đơn này đã được hủy.',
                ], 409);
            }

            if (in_array(
                $existing->status,
                ['quoting', 'confirming'],
                true
            )) {
                return response()->json([
                    'success' => false,
                    'message' => 'Yêu cầu hủy đơn đang được xử lý.',
                ], 409);
            }

            if (
                $existing->status === 'quoted' &&
                $existing->expires_at &&
                strtotime((string) $existing->expires_at) > time()
            ) {
                return response()->json([
                    'success' => true,
                    'message' => 'Đã có báo giá hủy còn hiệu lực.',
                    'data' => [
                        'cancellation_id' => $existing->id,
                        'refund_amount' => $existing->refund_amount,
                        'refund_currency' => $existing->refund_currency,
                        'refund_to' => $existing->refund_to,
                        'expires_at' => $existing->expires_at,
                    ],
                ]);
            }
        }

        // Đánh dấu đang tạo báo giá để chặn tạo QR mới trong lúc xử lý.
        $cancellationId = DB::transaction(function () use ($bookingId) {
            $lockedBooking = DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->lockForUpdate()
                ->first();

            if (
                !$lockedBooking ||
                $lockedBooking->TrangThai !== 'ChoThanhToan'
            ) {
                return null;
            }

            if ($this->isPaid($bookingId) || $this->hasMatchedTransfer($bookingId)) {
                return null;
            }

            return DB::table('booking_cancellations')->insertGetId([
                'booking_id' => $bookingId,
                'status' => 'quoting',
                'requested_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        if (!$cancellationId) {
            return response()->json([
                'success' => false,
                'message' => 'Trạng thái thanh toán đã thay đổi. Vui lòng tải lại lịch đặt vé.',
            ], 409);
        }

        try {
            [$client, $baseUrl] = $this->duffelClient();

            $orderResponse = $client->get(
                $baseUrl . '/air/orders/' .
                rawurlencode($booking->MaOrderDuffel)
            );

            if (!$orderResponse->successful()) {
                throw new \RuntimeException(
                    'Không thể kiểm tra trạng thái Order trên Duffel.'
                );
            }

            $order = $orderResponse->json('data');

            if (!is_array($order)) {
                throw new \RuntimeException(
                    'Duffel không trả về Order hợp lệ.'
                );
            }

            if (
                ($order['payment_status']['awaiting_payment'] ?? false)
                !== true
            ) {
                throw new \RuntimeException(
                    'Order không còn ở trạng thái chờ thanh toán. Không thể sử dụng chức năng hủy đơn chưa thanh toán.'
                );
            }

            if (!in_array(
                'cancel',
                $order['available_actions'] ?? [],
                true
            )) {
                throw new \RuntimeException(
                    'Duffel không hỗ trợ hủy tự động Order này.'
                );
            }

            $quoteResponse = $client->post(
                $baseUrl . '/air/order_cancellations',
                [
                    'data' => [
                        'order_id' => $booking->MaOrderDuffel,
                    ],
                ]
            );

            if (!$quoteResponse->successful()) {
                Log::warning('Duffel cancellation quote failed', [
                    'booking_id' => $bookingId,
                    'status' => $quoteResponse->status(),
                    'errors' => $quoteResponse->json('errors'),
                ]);

                throw new \RuntimeException(
                    'Duffel không thể tạo báo giá hủy. Vui lòng thử lại sau.'
                );
            }

            $quote = $quoteResponse->json('data');

            if (!is_array($quote) || empty($quote['id'])) {
                throw new \RuntimeException(
                    'Duffel không trả về mã báo giá hủy hợp lệ.'
                );
            }

            DB::table('booking_cancellations')
                ->where('id', $cancellationId)
                ->update([
                    'duffel_cancellation_id' => $quote['id'],
                    'status' => 'quoted',
                    'refund_amount' => is_numeric($quote['refund_amount'] ?? null)
                        ? $quote['refund_amount']
                        : null,
                    'refund_currency' => $quote['refund_currency'] ?? null,
                    'refund_to' => $quote['refund_to'] ?? null,
                    'expires_at' => $quote['expires_at'] ?? null,
                    'quote_payload' => json_encode(
                        $quote,
                        JSON_UNESCAPED_UNICODE |
                        JSON_UNESCAPED_SLASHES |
                        JSON_THROW_ON_ERROR
                    ),
                    'updated_at' => now(),
                ]);

            return response()->json([
                'success' => true,
                'message' => 'Đã tạo báo giá hủy. Đơn chưa bị hủy; cần xác nhận để hoàn tất.',
                'data' => [
                    'cancellation_id' => $cancellationId,
                    'refund_amount' => $quote['refund_amount'] ?? null,
                    'refund_currency' => $quote['refund_currency'] ?? null,
                    'refund_to' => $quote['refund_to'] ?? null,
                    'expires_at' => $quote['expires_at'] ?? null,
                ],
            ]);

        } catch (Throwable $e) {
            DB::table('booking_cancellations')
                ->where('id', $cancellationId)
                ->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 1000),
                    'updated_at' => now(),
                ]);

            Log::warning('Booking cancellation quote error', [
                'booking_id' => $bookingId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Xác nhận báo giá và hủy Order trên Duffel.
     */
    public function confirmCancellation(
        Request $request,
        int $bookingId
    ) {
        $validator = Validator::make($request->all(), [
            'cancellation_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Thiếu mã báo giá hủy hợp lệ.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $booking = $this->getBooking($request, $bookingId);

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy đơn đặt vé.',
            ], 404);
        }

        $cancellationId = (int) $request->input('cancellation_id');

        $quote = DB::table('booking_cancellations')
            ->where('id', $cancellationId)
            ->where('booking_id', $bookingId)
            ->first();

        if (!$quote) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy báo giá hủy của đơn này.',
            ], 404);
        }

        if ($quote->status === 'confirmed') {
            return response()->json([
                'success' => true,
                'message' => 'Đơn đã được hủy trước đó.',
            ]);
        }

        if ($quote->status !== 'quoted') {
            return response()->json([
                'success' => false,
                'message' => 'Báo giá hủy không còn ở trạng thái có thể xác nhận.',
            ], 409);
        }

        if (
            $quote->expires_at &&
            strtotime((string) $quote->expires_at) <= time()
        ) {
            DB::table('booking_cancellations')
                ->where('id', $cancellationId)
                ->update([
                    'status' => 'expired',
                    'updated_at' => now(),
                ]);

            return response()->json([
                'success' => false,
                'message' => 'Báo giá hủy đã hết hạn. Vui lòng tạo báo giá mới.',
            ], 409);
        }

        if ($booking->TrangThai !== 'ChoThanhToan' || $this->isPaid($bookingId)) {
            return response()->json([
                'success' => false,
                'message' => 'Trạng thái thanh toán đã thay đổi. Không thể xác nhận hủy.',
            ], 409);
        }

        if ($this->hasMatchedTransfer($bookingId)) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn có giao dịch chuyển khoản phát sinh trong lúc báo giá hủy. Cần Admin kiểm tra trước khi tiếp tục.',
            ], 409);
        }

        // Chỉ xác nhận báo giá mới nhất.
        $latestQuote = DB::table('booking_cancellations')
            ->where('booking_id', $bookingId)
            ->orderByDesc('id')
            ->value('id');

        if ((int) $latestQuote !== $cancellationId) {
            return response()->json([
                'success' => false,
                'message' => 'Đây không phải báo giá hủy mới nhất.',
            ], 409);
        }

        DB::table('booking_cancellations')
            ->where('id', $cancellationId)
            ->where('status', 'quoted')
            ->update([
                'status' => 'confirming',
                'updated_at' => now(),
            ]);

        try {
            [$client, $baseUrl] = $this->duffelClient();

            $response = $client->post(
                $baseUrl . '/air/order_cancellations/' .
                rawurlencode($quote->duffel_cancellation_id) .
                '/actions/confirm'
            );

            if (!$response->successful()) {
                Log::warning('Duffel cancellation confirmation failed', [
                    'booking_id' => $bookingId,
                    'cancellation_id' => $quote->duffel_cancellation_id,
                    'status' => $response->status(),
                    'errors' => $response->json('errors'),
                ]);

                DB::table('booking_cancellations')
                    ->where('id', $cancellationId)
                    ->where('status', 'confirming')
                    ->update([
                        'status' => 'quoted',
                        'error_message' => 'Duffel chưa xác nhận hủy. Vui lòng kiểm tra lại báo giá.',
                        'updated_at' => now(),
                    ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel chưa xác nhận hủy đơn. Vui lòng kiểm tra lại.',
                ], 502);
            }

            $confirmation = $response->json('data');

            DB::transaction(function () use (
                $bookingId,
                $cancellationId,
                $confirmation
            ) {
                DB::table('booking_cancellations')
                    ->where('id', $cancellationId)
                    ->update([
                        'status' => 'confirmed',
                        'confirmation_payload' => json_encode(
                            $confirmation,
                            JSON_UNESCAPED_UNICODE |
                            JSON_UNESCAPED_SLASHES |
                            JSON_THROW_ON_ERROR
                        ),
                        'confirmed_at' => now(),
                        'updated_at' => now(),
                    ]);

                // Đóng QR chưa có giao dịch được ghép thành công.
                DB::table('sepay_payment_requests')
                    ->where('booking_id', $bookingId)
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'cancelled',
                        'updated_at' => now(),
                    ]);
            });

            $lateTransfer = DB::table('sepay_webhook_events as e')
                ->join(
                    'sepay_payment_requests as r',
                    'e.payment_request_id',
                    '=',
                    'r.id'
                )
                ->where('r.booking_id', $bookingId)
                ->where('e.match_status', 'cancellation_in_progress')
                ->exists();

            return response()->json([
                'success' => true,
                'message' => 'Duffel đã xác nhận hủy đơn đặt vé.',
                'warning' => $lateTransfer
                    ? 'Có giao dịch chuyển khoản phát sinh trong lúc hủy. Vui lòng liên hệ Admin để đối soát.'
                    : null,
                'data' => [
                    'booking_id' => $bookingId,
                    'cancellation_id' => $cancellationId,
                    'status' => 'confirmed',
                    'refund_amount' => $confirmation['refund_amount'] ?? $quote->refund_amount,
                    'refund_currency' => $confirmation['refund_currency'] ?? $quote->refund_currency,
                    'refund_to' => $confirmation['refund_to'] ?? $quote->refund_to,
                ],
            ]);

        } catch (Throwable $e) {
            DB::table('booking_cancellations')
                ->where('id', $cancellationId)
                ->where('status', 'confirming')
                ->update([
                    'status' => 'quoted',
                    'error_message' => mb_substr($e->getMessage(), 0, 1000),
                    'updated_at' => now(),
                ]);

            Log::error('Duffel cancellation confirmation error', [
                'booking_id' => $bookingId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Không thể xác nhận hủy với Duffel. Vui lòng kiểm tra lại trạng thái đơn trước khi thử lại.',
            ], 502);
        }
    }

    /**
     * Tạo yêu cầu hoàn tiền. Không tự đánh dấu đã hoàn tiền.
     */
    public function createRefundRequest(
        Request $request,
        int $bookingId
    ) {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:5|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Vui lòng nhập lý do yêu cầu hoàn tiền.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $booking = $this->getBooking($request, $bookingId);

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy đơn đặt vé.',
            ], 404);
        }

        $user = $request->user();

        $result = DB::transaction(function () use (
            $bookingId,
            $user,
            $request
        ) {
            // Khóa đơn để tuần tự hóa các yêu cầu hoàn tiền cùng một đơn.
            $lockedBooking = DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->where('MaNguoiDung', $user->MaNguoiDung)
                ->lockForUpdate()
                ->first();

            if (!$lockedBooking) {
                return ['error' => 'Không tìm thấy đơn đặt vé.', 'status' => 404];
            }

            // Không cho phép gửi yêu cầu mới nếu đơn đã có yêu cầu hoàn tất.
            $alreadyRefunded = DB::table('booking_refund_requests')
                ->where('booking_id', $bookingId)
                ->where('status', 'refunded')
                ->exists();

            $paymentAlreadyRefunded = DB::table('ThanhToan')
                ->where('MaDatVe', $bookingId)
                ->where('TrangThai', 'DaHoanTien')
                ->exists();

            if ($alreadyRefunded || $paymentAlreadyRefunded) {
                return [
                    'error' => 'Đơn đặt vé này đã được hoàn tiền. Không thể gửi thêm yêu cầu hoàn tiền.',
                    'status' => 409,
                ];
            }

            $payment = DB::table('ThanhToan')
                ->where('MaDatVe', $bookingId)
                ->where('TrangThai', 'DaThanhToan')
                ->orderByDesc('MaThanhToan')
                ->lockForUpdate()
                ->first();

            if (!$payment) {
                return [
                    'error' => 'Đơn chưa có thanh toán thành công nên chưa thể gửi yêu cầu hoàn tiền.',
                    'status' => 409,
                ];
            }

            $existing = DB::table('booking_refund_requests')
                ->where('booking_id', $bookingId)
                ->whereIn('status', [
                    'pending_review',
                    'approved',
                ])
                ->first();

            if ($existing) {
                return [
                    'existing' => $existing,
                ];
            }

            $id = DB::table('booking_refund_requests')->insertGetId([
                'booking_id' => $bookingId,
                'payment_id' => $payment->MaThanhToan,
                'customer_id' => $user->MaNguoiDung,
                'amount' => $payment->SoTien,
                'currency' => 'VND',
                'status' => 'pending_review',
                'reason' => trim($request->input('reason')),
                'requested_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return [
                'request' => DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->first(),
            ];
        });

        if (isset($result['error'])) {
            return response()->json([
                'success' => false,
                'message' => $result['error'],
            ], $result['status']);
        }

        return response()->json([
            'success' => true,
            'message' => isset($result['existing'])
                ? 'Đơn đã có yêu cầu hoàn tiền đang chờ xử lý.'
                : 'Đã gửi yêu cầu hoàn tiền. Admin sẽ kiểm tra và phản hồi.',
            'data' => $result['existing'] ?? $result['request'],
        ], 201);
    }

    /**
     * Tải PDF từ vé điện tử đã được phát hành trong VeDienTu.
     */
    public function downloadTicket(
        Request $request,
        int $bookingId
    ) {
        $booking = $this->getBooking($request, $bookingId);

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy đơn đặt vé.',
            ], 404);
        }

        $tickets = DB::table('VeDienTu as vdt')
            ->join(
                'ChiTietDatVe as ct',
                'vdt.MaChiTiet',
                '=',
                'ct.MaChiTiet'
            )
            ->leftJoin(
                'HanhKhach as hk',
                'ct.MaHanhKhach',
                '=',
                'hk.MaHanhKhach'
            )
            ->leftJoin(
                'ChuyenBay as cb',
                'ct.MaChuyenBay',
                '=',
                'cb.MaChuyenBay'
            )
            ->where('ct.MaDatVe', $bookingId)
            ->select([
                'vdt.MaVe',
                'vdt.SoVe',
                'vdt.MaQR',
                'vdt.NgayPhatHanh',
                'vdt.TrangThai as TrangThaiVe',
                'hk.HoTen',
                'cb.SoHieuChuyenBay',
                'cb.GioKhoiHanh',
                'cb.GioDen',
            ])
            ->orderBy('vdt.MaVe')
            ->get();

        if ($tickets->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Vé điện tử chưa được phát hành. Hiện chưa thể tải PDF.',
            ], 409);
        }

        $journey = json_decode(
            $booking->DuLieuHanhTrinh ?? '',
            true
        );

        $slices = data_get($journey, 'DuLieuOrder.slices', []);

        if (empty($slices)) {
            $slices = data_get($journey, 'DuLieuOffer.slices', []);
        }

        $escape = static function ($value): string {
            return htmlspecialchars(
                (string) ($value ?? ''),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
        };

        $html = '
        <!DOCTYPE html>
        <html lang="vi">
        <head>
            <meta charset="UTF-8">
            <style>
                body {
                    font-family: DejaVu Sans, sans-serif;
                    font-size: 12px;
                    color: #1f2937;
                }
                h1 { text-align: center; color: #174ea6; }
                h2 { color: #174ea6; margin-top: 24px; }
                table {
                    width: 100%;
                    border-collapse: collapse;
                    margin-top: 10px;
                }
                th, td {
                    border: 1px solid #d1d5db;
                    padding: 8px;
                    text-align: left;
                }
                th { background: #eff6ff; }
                .meta { margin: 16px 0; line-height: 1.8; }
                .note { margin-top: 24px; color: #6b7280; }
            </style>
        </head>
        <body>
            <h1>VÉ ĐIỆN TỬ - DVMB AIR</h1>
            <div class="meta">
                <strong>Mã đặt chỗ:</strong> ' . $escape($booking->MaDatCho) . '<br>
                <strong>Mã đơn:</strong> ' . $escape($booking->MaDatVe) . '<br>
                <strong>Ngày đặt:</strong> ' . $escape($booking->NgayDat) . '<br>
            </div>
        ';

        if (is_array($slices)) {
            $html .= '<h2>Hành trình</h2><table>
                <tr><th>Chặng</th><th>Hãng bay</th><th>Khởi hành</th><th>Đến</th></tr>';

            foreach ($slices as $slice) {
                foreach (($slice['segments'] ?? []) as $segment) {
                    $origin = $segment['origin']['iata_code'] ?? '';
                    $destination = $segment['destination']['iata_code'] ?? '';
                    $carrier = $segment['operating_carrier']['name']
                        ?? $segment['marketing_carrier']['name']
                        ?? '';

                    $html .= '<tr>
                        <td>' . $escape($origin . ' - ' . $destination) . '</td>
                        <td>' . $escape($carrier) . '</td>
                        <td>' . $escape($segment['departing_at'] ?? '') . '</td>
                        <td>' . $escape($segment['arriving_at'] ?? '') . '</td>
                    </tr>';
                }
            }

            $html .= '</table>';
        }

        $html .= '<h2>Thông tin vé đã phát hành</h2>
            <table>
                <tr>
                    <th>Hành khách</th>
                    <th>Số vé</th>
                    <th>Mã QR</th>
                    <th>Ngày phát hành</th>
                    <th>Trạng thái</th>
                </tr>';

        foreach ($tickets as $ticket) {
            $html .= '<tr>
                <td>' . $escape($ticket->HoTen) . '</td>
                <td>' . $escape($ticket->SoVe) . '</td>
                <td>' . $escape($ticket->MaQR) . '</td>
                <td>' . $escape($ticket->NgayPhatHanh) . '</td>
                <td>' . $escape($ticket->TrangThaiVe) . '</td>
            </tr>';
        }

        $html .= '</table>
            <p class="note">
                Tài liệu được tạo từ dữ liệu vé điện tử đã phát hành trong hệ thống DVMB Air.
            </p>
        </body>
        </html>';

        $filename = 'DVMB-Air-' .
            preg_replace('/[^A-Za-z0-9_-]/', '', (string) $booking->MaDatCho) .
            '.pdf';

        try {
    $pdf = Pdf::loadHTML($html)
        ->setPaper('a4', 'portrait');

    $pdfContent = $pdf->output();

    return response($pdfContent, 200, [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        'Content-Length' => (string) strlen($pdfContent),
        'Cache-Control' => 'private, no-store, max-age=0',
        'X-Content-Type-Options' => 'nosniff',
    ]);
} catch (Throwable $e) {
    Log::error('DVMB PDF ticket generation failed', [
        'booking_id' => $bookingId,
        'message' => $e->getMessage(),
    ]);

    return response()->json([
        'success' => false,
        'message' => 'Không thể tạo file PDF vé điện tử.',
    ], 500);
}
    }
}
