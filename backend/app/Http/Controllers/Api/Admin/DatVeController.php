<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class DatVeController extends Controller
{
    /**
     * Danh sách đặt vé dành cho Admin.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $query = DB::table('DatVe as dv')
            ->join(
                'NguoiDung as nd',
                'dv.MaNguoiDung',
                '=',
                'nd.MaNguoiDung'
            )
            ->select([
                'dv.MaDatVe',
                'dv.MaDatCho',
                'dv.MaNguoiDung',
                'dv.NgayDat',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'dv.TrangThai',
                'dv.NguonDatVe',
                'dv.MaOrderDuffel',
                'dv.TongTien',
                'nd.HoTen as TenKhachHang',
                'nd.Email as EmailTaiKhoan',
                'nd.SoDienThoai as SDTTaiKhoan',
            ])
            ->selectSub(
                DB::table('ChiTietDatVe as ct')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('ct.MaDatVe', 'dv.MaDatVe'),
                'SoLuongChiTiet'
            )
            ->orderByDesc('dv.NgayDat');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('dv.MaDatCho', 'like', "%{$search}%")
                    ->orWhere('dv.EmailLienHe', 'like', "%{$search}%")
                    ->orWhere('dv.SDTLienHe', 'like', "%{$search}%")
                    ->orWhere('nd.HoTen', 'like', "%{$search}%")
                    ->orWhere('nd.Email', 'like', "%{$search}%");
            });
        }

        $bookings = $query->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $bookings->items(),
            'pagination' => [
                'current_page' => $bookings->currentPage(),
                'last_page' => $bookings->lastPage(),
                'per_page' => $bookings->perPage(),
                'total' => $bookings->total(),
            ],
        ]);
    }

    /**
     * Chi tiết một đơn đặt vé.
     */
    public function show($id)
    {
        $booking = DB::table('DatVe as dv')
            ->join(
                'NguoiDung as nd',
                'dv.MaNguoiDung',
                '=',
                'nd.MaNguoiDung'
            )
            ->where('dv.MaDatVe', $id)
            ->select([
                'dv.MaDatVe',
                'dv.MaDatCho',
                'dv.MaNguoiDung',
                'dv.NgayDat',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'dv.TrangThai',
                'dv.NguonDatVe',
                'dv.MaOrderDuffel',
                'dv.TongTien',
                'nd.HoTen as TenKhachHang',
                'nd.Email as EmailTaiKhoan',
                'nd.SoDienThoai as SDTTaiKhoan',
            ])
            ->selectSub(
                DB::table('booking_cancellations')
                    ->select('status')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'CancellationStatus'
            )
->first();

        if (!$booking) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy đơn đặt vé.',
            ], 404);
        }

        $details = DB::table('ChiTietDatVe as ct')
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
            ->leftJoin(
                'VeDienTu as vdt',
                'ct.MaChiTiet',
                '=',
                'vdt.MaChiTiet'
            )
            ->where('ct.MaDatVe', $id)
            ->select([
                'ct.MaChiTiet',
                'ct.MaHanhKhach',
                'ct.MaChuyenBay',
                'ct.MaGiaVe',
                'ct.SoGhe',
                'ct.GiaVe',

                'hk.HoTen as TenHanhKhach',
                'hk.CCCD',
                'hk.NgaySinh',
                'hk.GioiTinh',
                'hk.QuocTich',

                'cb.SoHieuChuyenBay',
                'cb.GioKhoiHanh',
                'cb.GioDen',
                'cb.TrangThai as TrangThaiChuyenBay',

                'vdt.MaVe',
                'vdt.SoVe',
                'vdt.MaQR',
                'vdt.NgayPhatHanh',
                'vdt.TrangThai as TrangThaiVe',
            ])
            ->get();

        $payments = DB::table('ThanhToan')
            ->where('MaDatVe', $id)
            ->select([
                'MaThanhToan',
                'MaDatVe',
                'PhuongThuc',
                'SoTien',
                'TrangThai',
                'MaGiaoDich',
                'NgayThanhToan',
            ])
            ->orderByDesc('NgayThanhToan')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'booking' => $booking,
                'details' => $details,
                'payments' => $payments,
            ],
        ]);
    }

    /**
     * Admin hủy đơn Duffel đang chờ thanh toán.
     * Không hủy đơn có tiền đã nhận hoặc giao dịch ngân hàng đã khớp.
     */
    public function cancelUnpaid(Request $request, int $id)
    {
        $cancellationId = null;
        $confirmationSubmitted = false;

        try {
            $context = DB::transaction(function () use (
                $id,
                &$cancellationId
            ) {
                $booking = DB::table('DatVe')
                    ->where('MaDatVe', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new \RuntimeException('Không tìm thấy đơn đặt vé.');
                }

                if (
                    $booking->NguonDatVe !== 'Duffel' ||
                    empty($booking->MaOrderDuffel)
                ) {
                    throw new \RuntimeException(
                        'Đơn này không có Order Duffel để hủy tự động.'
                    );
                }

                if ($booking->TrangThai !== 'ChoThanhToan') {
                    throw new \RuntimeException(
                        'Chỉ có thể hủy đơn đang chờ thanh toán.'
                    );
                }

                $paid = DB::table('ThanhToan')
                    ->where('MaDatVe', $id)
                    ->where('TrangThai', 'DaThanhToan')
                    ->exists();

                if ($paid) {
                    throw new \RuntimeException(
                        'Đơn đã thanh toán. Không thể hủy theo luồng chưa thanh toán.'
                    );
                }

                $matchedTransfer = DB::table('sepay_webhook_events as e')
                    ->join(
                        'sepay_payment_requests as r',
                        'e.payment_request_id',
                        '=',
                        'r.id'
                    )
                    ->where('r.booking_id', $id)
                    ->where(function ($query) {
                        $query->whereIn('e.match_status', [
                            'matched',
                            'confirmed',
                            'cancellation_in_progress',
                        ])->orWhere('r.status', 'detected');
                    })
                    ->exists();

                if ($matchedTransfer) {
                    throw new \RuntimeException(
                        'Đơn đã có giao dịch chuyển khoản cần Admin đối soát. Chưa thể hủy tự động.'
                    );
                }

                $latest = DB::table('booking_cancellations')
                    ->where('booking_id', $id)
                    ->orderByDesc('id')
                    ->first();

                if ($latest && $latest->status === 'confirmed') {
                    return [
                        'already_cancelled' => true,
                        'booking' => $booking,
                    ];
                }

                if (
                    $latest &&
                    in_array($latest->status, ['quoting', 'confirming'], true)
                ) {
                    throw new \RuntimeException(
                        'Yêu cầu hủy đơn đang được xử lý. Không gửi yêu cầu khác.'
                    );
                }

                $reuseQuote = $latest
                    && $latest->status === 'quoted'
                    && $latest->duffel_cancellation_id
                    && (
                        !$latest->expires_at ||
                        strtotime((string) $latest->expires_at) > time()
                    );

                if ($reuseQuote) {
                    $cancellationId = (int) $latest->id;
                } else {
                    if ($latest && $latest->status === 'quoted') {
                        DB::table('booking_cancellations')
                            ->where('id', $latest->id)
                            ->update([
                                'status' => 'expired',
                                'updated_at' => now(),
                            ]);
                    }

                    $cancellationId = DB::table('booking_cancellations')
                        ->insertGetId([
                            'booking_id' => $id,
                            'status' => 'quoting',
                            'requested_at' => now(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                }

                return [
                    'already_cancelled' => false,
                    'booking' => $booking,
                    'reuse_quote' => $reuseQuote,
                ];
            });

            if ($context['already_cancelled']) {
                return response()->json([
                    'success' => true,
                    'message' => 'Đơn này đã được hủy trước đó.',
                ]);
            }

            $booking = $context['booking'];
            $reuseQuote = $context['reuse_quote'] ?? false;

            $token = config('services.duffel.token');
            $baseUrl = rtrim(
                (string) config('services.duffel.base_url', ''),
                '/'
            );

            if (!$token || !$baseUrl) {
                throw new \RuntimeException('Chưa cấu hình Duffel API.');
            }

            $client = Http::withToken($token)
                ->acceptJson()
                ->withHeaders(['Duffel-Version' => 'v2'])
                ->connectTimeout(10)
                ->timeout(40);

            $orderResponse = $client->get(
                $baseUrl . '/air/orders/' .
                rawurlencode($booking->MaOrderDuffel)
            );

            if (!$orderResponse->successful()) {
                throw new \RuntimeException(
                    'Không thể kiểm tra Order trên Duffel.'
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
                    'Order Duffel không còn chờ thanh toán. Không thể hủy theo luồng này.'
                );
            }

            if (!$reuseQuote) {
                if (!in_array(
                    'cancel',
                    $order['available_actions'] ?? [],
                    true
                )) {
                    throw new \RuntimeException(
                        'Duffel không hỗ trợ hủy Order này.'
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
                    throw new \RuntimeException(
                        'Duffel không thể tạo báo giá hủy.'
                    );
                }

                $quote = $quoteResponse->json('data');

                if (!is_array($quote) || empty($quote['id'])) {
                    throw new \RuntimeException(
                        'Duffel không trả mã báo giá hủy hợp lệ.'
                    );
                }

                DB::table('booking_cancellations')
                    ->where('id', $cancellationId)
                    ->update([
                        'duffel_cancellation_id' => $quote['id'],
                        'status' => 'quoted',
                        'refund_amount' => $quote['refund_amount'] ?? null,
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
            }

            $canConfirm = DB::transaction(function () use ($id, $cancellationId) {
                $lockedBooking = DB::table('DatVe')
                    ->where('MaDatVe', $id)
                    ->lockForUpdate()
                    ->first();

                if (
                    !$lockedBooking ||
                    $lockedBooking->TrangThai !== 'ChoThanhToan'
                ) {
                    return false;
                }

                $paid = DB::table('ThanhToan')
                    ->where('MaDatVe', $id)
                    ->where('TrangThai', 'DaThanhToan')
                    ->exists();

                $matched = DB::table('sepay_webhook_events as e')
                    ->join(
                        'sepay_payment_requests as r',
                        'e.payment_request_id',
                        '=',
                        'r.id'
                    )
                    ->where('r.booking_id', $id)
                    ->where(function ($query) {
                        $query->whereIn('e.match_status', [
                            'matched',
                            'confirmed',
                            'cancellation_in_progress',
                        ])->orWhere('r.status', 'detected');
                    })
                    ->exists();

                if ($paid || $matched) {
                    return false;
                }

                DB::table('booking_cancellations')
                    ->where('id', $cancellationId)
                    ->update([
                        'status' => 'confirming',
                        'updated_at' => now(),
                    ]);

                return true;
            });

            if (!$canConfirm) {
                DB::table('booking_cancellations')
                    ->where('id', $cancellationId)
                    ->where('status', 'quoted')
                    ->update(['updated_at' => now()]);

                return response()->json([
                    'success' => false,
                    'message' => 'Trạng thái thanh toán đã thay đổi hoặc có giao dịch mới. Chưa xác nhận hủy.',
                ], 409);
            }

            $confirmationSubmitted = true;

            $confirmResponse = $client->post(
                $baseUrl . '/air/order_cancellations/' .
                rawurlencode(
                    DB::table('booking_cancellations')
                        ->where('id', $cancellationId)
                        ->value('duffel_cancellation_id')
                ) .
                '/actions/confirm'
            );

            if (!$confirmResponse->successful()) {
                // Chỉ cho phép thử lại khi Duffel trả lỗi 4xx rõ ràng.
                // Lỗi 5xx giữ confirming để tránh xác nhận lặp.
                if ($confirmResponse->status() < 500) {
                    DB::table('booking_cancellations')
                        ->where('id', $cancellationId)
                        ->update([
                            'status' => 'quoted',
                            'error_message' => 'Duffel từ chối xác nhận hủy.',
                            'updated_at' => now(),
                        ]);
                }

                return response()->json([
                    'success' => false,
                    'message' => $confirmResponse->status() >= 500
                        ? 'Duffel trả lỗi máy chủ trong lúc xác nhận hủy. Đơn đang được khóa để đối soát, không bấm lại.'
                        : 'Duffel chưa xác nhận hủy. Vui lòng kiểm tra lại.',
                ], 502);
            }

            $confirmation = $confirmResponse->json('data');

            DB::transaction(function () use (
                $id,
                $cancellationId,
                $confirmation
            ) {
                DB::table('booking_cancellations')
                    ->where('id', $cancellationId)
                    ->update([
                        'status' => 'confirmed',
                        'confirmation_payload' => json_encode(
                            is_array($confirmation) ? $confirmation : [],
                            JSON_UNESCAPED_UNICODE |
                            JSON_UNESCAPED_SLASHES |
                            JSON_THROW_ON_ERROR
                        ),
                        'confirmed_at' => now(),
                        'updated_at' => now(),
                    ]);

                // Đóng các QR chưa nhận giao dịch.
                DB::table('sepay_payment_requests')
                    ->where('booking_id', $id)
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
                ->where('r.booking_id', $id)
                ->where('e.match_status', 'cancellation_in_progress')
                ->exists();

            return response()->json([
                'success' => true,
                'message' => 'Đã hủy Order HOLD trên Duffel và đóng mã thanh toán SePay đang chờ.',
                'warning' => $lateTransfer
                    ? 'Có giao dịch chuyển khoản phát sinh trong lúc hủy. Admin cần kiểm tra và đối soát.'
                    : null,
                'data' => [
                    'booking_id' => $id,
                    'cancellation_status' => 'confirmed',
                ],
            ]);

        } catch (\Throwable $e) {
            if ($cancellationId && !$confirmationSubmitted) {
                DB::table('booking_cancellations')
                    ->where('id', $cancellationId)
                    ->whereIn('status', ['quoting', 'quoted'])
                    ->update([
                        'status' => 'failed',
                        'error_message' => mb_substr(
                            $e->getMessage(),
                            0,
                            1000
                        ),
                        'updated_at' => now(),
                    ]);
            }

            report($e);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}