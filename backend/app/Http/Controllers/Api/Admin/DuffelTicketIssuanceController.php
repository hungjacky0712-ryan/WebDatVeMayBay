<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DuffelTicketIssuanceController extends Controller
{
    private function updateIssuanceState(
        int $bookingId,
        string $status,
        array $extra = []
    ): void {
        DB::transaction(function () use (
            $bookingId,
            $status,
            $extra
        ) {
            $booking = DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->lockForUpdate()
                ->first();

            if (!$booking) {
                throw new RuntimeException('Không tìm thấy đơn đặt vé.');
            }

            $journey = json_decode(
                $booking->DuLieuHanhTrinh ?? '',
                true
            );

            if (!is_array($journey)) {
                throw new RuntimeException(
                    'Dữ liệu hành trình của đơn không hợp lệ.'
                );
            }

            $current = $journey['ThongTinPhatHanhVe'] ?? [];

            $journey['ThongTinPhatHanhVe'] = array_merge(
                is_array($current) ? $current : [],
                $extra,
                [
                    'status' => $status,
                    'updated_at' => now()->toIso8601String(),
                ]
            );

            DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->update([
                    'DuLieuHanhTrinh' => json_encode(
                        $journey,
                        JSON_UNESCAPED_UNICODE |
                        JSON_UNESCAPED_SLASHES |
                        JSON_THROW_ON_ERROR
                    ),
                ]);
        });
    }

    private function nameKey(string $name): string
    {
        $name = Str::ascii($name, 'vi');

        $name = preg_replace(
            '/[^a-zA-Z0-9]/',
            '',
            $name
        ) ?? '';

        return mb_strtolower($name, 'UTF-8');
    }

    /**
     * Lưu chứng từ electronic_ticket Duffel vào VeDienTu.
     * Không tạo số vé hoặc mã QR giả.
     */
    private function persistTickets(
        int $bookingId,
        array $order,
        ?array $payment
    ): array {
        $documents = array_values(array_filter(
            $order['documents'] ?? [],
            fn ($document) =>
                is_array($document) &&
                ($document['type'] ?? '') === 'electronic_ticket'
        ));

        if (!$documents) {
            throw new RuntimeException(
                'Duffel chưa phát hành chứng từ electronic_ticket.'
            );
        }

        $details = DB::table('ChiTietDatVe as ct')
            ->join(
                'HanhKhach as hk',
                'ct.MaHanhKhach',
                '=',
                'hk.MaHanhKhach'
            )
            ->where('ct.MaDatVe', $bookingId)
            ->select([
                'ct.MaChiTiet',
                'hk.HoTen',
            ])
            ->get();

        if ($details->isEmpty()) {
            throw new RuntimeException(
                'Đơn chưa có chi tiết hành khách.'
            );
        }

        $orderPassengers = array_values(
            $order['passengers'] ?? []
        );

        if (count($orderPassengers) !== $details->count()) {
            throw new RuntimeException(
                'Số lượng hành khách từ Duffel không khớp dữ liệu nội bộ.'
            );
        }

        $detailByName = [];

        foreach ($details as $detail) {
            $key = $this->nameKey((string) $detail->HoTen);

            if ($key === '' || isset($detailByName[$key])) {
                throw new RuntimeException(
                    'Không thể xác định duy nhất hành khách trong dữ liệu nội bộ.'
                );
            }

            $detailByName[$key] = (int) $detail->MaChiTiet;
        }

        // Ánh xạ passenger ID Duffel sang MaChiTiet nội bộ bằng họ tên.
        $detailByPassengerId = [];

        foreach ($orderPassengers as $passenger) {
            $passengerId = trim(
                (string) ($passenger['id'] ?? '')
            );

            $fullName = trim(
                (string) ($passenger['family_name'] ?? '') . ' ' .
                (string) ($passenger['given_name'] ?? '')
            );

            $key = $this->nameKey($fullName);

            if (
                $passengerId === '' ||
                $key === '' ||
                !isset($detailByName[$key]) ||
                isset($detailByPassengerId[$passengerId])
            ) {
                throw new RuntimeException(
                    'Không thể ghép chính xác hành khách Duffel với chi tiết đặt vé.'
                );
            }

            $detailByPassengerId[$passengerId] =
                $detailByName[$key];
        }

        if (count($documents) !== $details->count()) {
            throw new RuntimeException(
                'Số chứng từ điện tử không khớp số hành khách. Cần kiểm tra chứng từ Duffel trước khi lưu vé.'
            );
        }

        $ticketRows = [];
        $seenPassengerIds = [];
        $seenTicketNumbers = [];

        foreach ($documents as $document) {
            $ticketNumber = trim(
                (string) ($document['unique_identifier'] ?? '')
            );

            $passengerIds = $document['passenger_ids'] ?? [];

            if (
                $ticketNumber === '' ||
                mb_strlen($ticketNumber, 'UTF-8') > 40 ||
                !is_array($passengerIds) ||
                count($passengerIds) !== 1
            ) {
                throw new RuntimeException(
                    'Thông tin chứng từ điện tử Duffel không phù hợp cấu trúc VeDienTu.'
                );
            }

            $passengerId = (string) $passengerIds[0];

            if (
                !isset($detailByPassengerId[$passengerId]) ||
                isset($seenPassengerIds[$passengerId]) ||
                isset($seenTicketNumbers[$ticketNumber])
            ) {
                throw new RuntimeException(
                    'Chứng từ Duffel bị trùng hoặc không xác định được hành khách.'
                );
            }

            $seenPassengerIds[$passengerId] = true;
            $seenTicketNumbers[$ticketNumber] = true;

            $ticketRows[] = [
                'MaChiTiet' => $detailByPassengerId[$passengerId],
                'SoVe' => $ticketNumber,
            ];
        }

        if (count($ticketRows) !== $details->count()) {
            throw new RuntimeException(
                'Chưa có đủ vé điện tử cho toàn bộ hành khách.'
            );
        }

        $inserted = 0;

        DB::transaction(function () use (
            $bookingId,
            $ticketRows,
            $order,
            $payment,
            &$inserted
        ) {
            $booking = DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->lockForUpdate()
                ->first();

            if (!$booking) {
                throw new RuntimeException(
                    'Không tìm thấy đơn đặt vé khi lưu chứng từ.'
                );
            }

            foreach ($ticketRows as $ticket) {
                $existingByDetail = DB::table('VeDienTu')
                    ->where('MaChiTiet', $ticket['MaChiTiet'])
                    ->first();

                if ($existingByDetail) {
                    if ($existingByDetail->SoVe === $ticket['SoVe']) {
                        continue;
                    }

                    throw new RuntimeException(
                        'Chi tiết hành khách đã có số vé khác. Cần Admin kiểm tra trước khi cập nhật.'
                    );
                }

                $existingByNumber = DB::table('VeDienTu')
                    ->where('SoVe', $ticket['SoVe'])
                    ->first();

                if ($existingByNumber) {
                    throw new RuntimeException(
                        'Số vé Duffel đã tồn tại trong hệ thống.'
                    );
                }

                DB::table('VeDienTu')->insert([
                    'MaChiTiet' => $ticket['MaChiTiet'],
                    'SoVe' => $ticket['SoVe'],
                    'MaQR' => null,
                    'NgayPhatHanh' => now(),
                    'TrangThai' => 'DaPhatHanh',
                ]);

                $inserted++;
            }

            $journey = json_decode(
                $booking->DuLieuHanhTrinh ?? '',
                true
            );

            if (!is_array($journey)) {
                throw new RuntimeException(
                    'Dữ liệu hành trình không hợp lệ khi cập nhật vé.'
                );
            }

            $journey['DuLieuOrder'] = $order;

            $journey['ThongTinPhatHanhVe'] = [
                'status' => 'completed',
                'payment_id' => $payment['id'] ?? null,
                'payment_status' => $payment['status'] ?? 'succeeded',
                'payment_amount' => $payment['amount'] ?? null,
                'payment_currency' => $payment['currency'] ?? null,
                'live_mode' => $payment['live_mode'] ?? ($order['live_mode'] ?? null),
                'ticket_count' => count($ticketRows),
                'issued_at' => now()->toIso8601String(),
            ];

            DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->update([
                    'DuLieuHanhTrinh' => json_encode(
                        $journey,
                        JSON_UNESCAPED_UNICODE |
                        JSON_UNESCAPED_SLASHES |
                        JSON_THROW_ON_ERROR
                    ),
                    // Chỉ xác nhận đơn khi đã lưu đủ vé điện tử thật.
                    'TrangThai' => 'DaXacNhan',
                ]);
        });

        return [
            'ticket_count' => count($ticketRows),
            'inserted_count' => $inserted,
        ];
    }

    /**
     * Admin duyệt xuất vé: thanh toán Order HOLD bằng Duffel Balance
     * (nếu Order còn chờ thanh toán) và lưu electronic_ticket vào VeDienTu.
     */
    public function issue(Request $request, int $id)
    {
        $paymentSubmitted = false;
        $paymentSucceeded = false;
        $reconcileOnly = false;

        try {
            $context = DB::transaction(function () use ($id) {
                $booking = DB::table('DatVe')
                    ->where('MaDatVe', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new RuntimeException(
                        'Không tìm thấy đơn đặt vé.'
                    );
                }

                if (
                    ($booking->NguonDatVe ?? '') !== 'Duffel' ||
                    empty($booking->MaOrderDuffel)
                ) {
                    throw new RuntimeException(
                        'Đơn này không phải đơn HOLD của Duffel.'
                    );
                }

                if (!in_array(
                    $booking->TrangThai,
                    ['ChoXacNhan', 'DaXacNhan'],
                    true
                )) {
                    throw new RuntimeException(
                        'Đơn chưa ở trạng thái chờ xác nhận sau thanh toán.'
                    );
                }

                $paidPayment = DB::table('ThanhToan')
                    ->where('MaDatVe', $id)
                    ->where('TrangThai', 'DaThanhToan')
                    ->orderByDesc('MaThanhToan')
                    ->first();

                if (!$paidPayment) {
                    throw new RuntimeException(
                        'Khách hàng chưa được Admin xác nhận đã thanh toán.'
                    );
                }

                $cancelled = DB::table('booking_cancellations')
                    ->where('booking_id', $id)
                    ->where('status', 'confirmed')
                    ->exists();

                if ($cancelled) {
                    throw new RuntimeException(
                        'Đơn đã bị hủy. Không thể phát hành vé.'
                    );
                }

                $detailsCount = DB::table('ChiTietDatVe')
                    ->where('MaDatVe', $id)
                    ->count();

                $existingTicketCount = DB::table('VeDienTu as vdt')
                    ->join(
                        'ChiTietDatVe as ct',
                        'vdt.MaChiTiet',
                        '=',
                        'ct.MaChiTiet'
                    )
                    ->where('ct.MaDatVe', $id)
                    ->count();

                if (
                    $detailsCount > 0 &&
                    $existingTicketCount === $detailsCount
                ) {
                    // Đồng bộ đơn cũ đã có đủ vé nhưng trạng thái chưa cập nhật.
                    DB::table('DatVe')
                        ->where('MaDatVe', $id)
                        ->update([
                            'TrangThai' => 'DaXacNhan',
                        ]);

                    return [
                        'already_issued' => true,
                        'ticket_count' => $existingTicketCount,
                    ];
                }

                $journey = json_decode(
                    $booking->DuLieuHanhTrinh ?? '',
                    true
                );

                if (!is_array($journey)) {
                    throw new RuntimeException(
                        'Không đọc được dữ liệu Order Duffel đã lưu.'
                    );
                }

                $meta = $journey['ThongTinPhatHanhVe'] ?? [];
                $previousStatus = $meta['status'] ?? '';

                $reconcileStatuses = [
                    'payment_submitting',
                    'payment_unknown',
                    'payment_pending',
                    'payment_succeeded_waiting_documents',
                    'reconciling',
                    'completed',
                ];

                $reconcileOnly = in_array(
                    $previousStatus,
                    $reconcileStatuses,
                    true
                );

                if ($previousStatus === 'processing') {
                    $startedAt = strtotime(
                        (string) ($meta['attempt_started_at'] ?? '')
                    );

                    if (
                        $startedAt &&
                        $startedAt > now()->subMinutes(15)->timestamp
                    ) {
                        throw new RuntimeException(
                            'Yêu cầu phát hành vé đang được xử lý. Vui lòng không bấm lại liên tục.'
                        );
                    }

                    $reconcileOnly = true;
                }

                $journey['ThongTinPhatHanhVe'] = array_merge(
                    is_array($meta) ? $meta : [],
                    [
                        'status' => $reconcileOnly
                            ? 'reconciling'
                            : 'processing',
                        'attempt_started_at' => now()->toIso8601String(),
                    ]
                );

                DB::table('DatVe')
                    ->where('MaDatVe', $id)
                    ->update([
                        'DuLieuHanhTrinh' => json_encode(
                            $journey,
                            JSON_UNESCAPED_UNICODE |
                            JSON_UNESCAPED_SLASHES |
                            JSON_THROW_ON_ERROR
                        ),
                    ]);

                return [
                    'already_issued' => false,
                    'booking' => $booking,
                    'journey' => $journey,
                    'reconcile_only' => $reconcileOnly,
                ];
            });

            if ($context['already_issued']) {
                return response()->json([
                    'success' => true,
                    'message' => 'Đơn đã có đủ vé điện tử. Không cần phát hành lại.',
                    'data' => [
                        'ticket_count' => $context['ticket_count'],
                        'status' => 'completed',
                    ],
                ]);
            }

            $booking = $context['booking'];
            $journey = $context['journey'];
            $reconcileOnly = $context['reconcile_only'];

            $token = config('services.duffel.token');
            $baseUrl = rtrim(
                (string) config('services.duffel.base_url', ''),
                '/'
            );

            if (!$token || !$baseUrl) {
                throw new RuntimeException(
                    'Chưa cấu hình Duffel API.'
                );
            }

            $client = Http::withToken($token)
                ->acceptJson()
                ->withHeaders([
                    'Duffel-Version' => 'v2',
                ])
                ->connectTimeout(10)
                ->timeout(130);

            // Luôn lấy Order mới nhất trước khi quyết định thanh toán.
            $orderResponse = $client->get(
                $baseUrl . '/air/orders/' .
                rawurlencode($booking->MaOrderDuffel)
            );

            if (!$orderResponse->successful()) {
                $this->updateIssuanceState(
                    $id,
                    $reconcileOnly ? 'payment_unknown' : 'failed',
                    ['error_message' => 'Không thể lấy Order mới nhất từ Duffel.']
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Không thể kiểm tra Order Duffel. Chưa thực hiện thanh toán mới.',
                ], 502);
            }

            $order = $orderResponse->json('data');

            if (
                !is_array($order) ||
                ($order['id'] ?? null) !== $booking->MaOrderDuffel
            ) {
                throw new RuntimeException(
                    'Order trả về từ Duffel không khớp đơn nội bộ.'
                );
            }

            // Nếu Order đã phát hành chứng từ và không còn chờ thanh toán,
            // chỉ lưu chứng từ, không gửi thanh toán lần nữa.
            $awaitingPayment = data_get(
                $order,
                'payment_status.awaiting_payment'
            );

            $documents = array_values(array_filter(
                $order['documents'] ?? [],
                fn ($document) =>
                    is_array($document) &&
                    ($document['type'] ?? '') === 'electronic_ticket'
            ));

            if ($awaitingPayment === false && $documents) {
                $result = $this->persistTickets(
                    $id,
                    $order,
                    null
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Đã lưu các vé điện tử Duffel đã phát hành.',
                    'data' => array_merge(
                        $result,
                        ['status' => 'completed']
                    ),
                ]);
            }

            // Kiểm tra lịch sử thanh toán Duffel để chống trừ tiền hai lần.
            $paymentsResponse = $client->get(
                $baseUrl . '/air/payments',
                ['order_id' => $booking->MaOrderDuffel]
            );

            if (!$paymentsResponse->successful()) {
                $this->updateIssuanceState(
                    $id,
                    $reconcileOnly ? 'payment_unknown' : 'failed',
                    ['error_message' => 'Không thể kiểm tra lịch sử thanh toán Duffel.']
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Không thể đối soát lịch sử thanh toán Duffel. Chưa gửi thanh toán mới.',
                ], 502);
            }

            $payments = $paymentsResponse->json('data') ?? [];

            if (!is_array($payments)) {
                $payments = [];
            }

            $hasPending = collect($payments)->contains(
                fn ($item) => ($item['status'] ?? '') === 'pending'
            );

            $successfulPayment = collect($payments)
                ->filter(
                    fn ($item) => ($item['status'] ?? '') === 'succeeded'
                )
                ->sortByDesc('created_at')
                ->first();

            $latestPayment = collect($payments)
                ->sortByDesc('created_at')
                ->first();

            if ($hasPending) {
                $this->updateIssuanceState(
                    $id,
                    'payment_pending',
                    [
                        'payment_id' => $latestPayment['id'] ?? null,
                        'error_message' => null,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel đang xử lý giao dịch thanh toán. Hệ thống chưa gửi thêm giao dịch.',
                ], 409);
            }

            if ($successfulPayment) {
                // Đã có payment thành công: chỉ truy vấn Order, tuyệt đối không trả tiền lần nữa.
                $freshResponse = $client->get(
                    $baseUrl . '/air/orders/' .
                    rawurlencode($booking->MaOrderDuffel)
                );

                if (!$freshResponse->successful()) {
                    $this->updateIssuanceState(
                        $id,
                        'payment_succeeded_waiting_documents',
                        ['payment_id' => $successfulPayment['id'] ?? null]
                    );

                    return response()->json([
                        'success' => false,
                        'message' => 'Duffel đã ghi nhận thanh toán. Chưa thể lấy lại chứng từ điện tử; không gửi thanh toán lần nữa.',
                    ], 409);
                }

                $freshOrder = $freshResponse->json('data');

                $freshDocuments = array_values(array_filter(
                    $freshOrder['documents'] ?? [],
                    fn ($document) =>
                        is_array($document) &&
                        ($document['type'] ?? '') === 'electronic_ticket'
                ));

                if (
                    data_get($freshOrder, 'payment_status.awaiting_payment') !== false ||
                    !$freshDocuments
                ) {
                    $this->updateIssuanceState(
                        $id,
                        'payment_succeeded_waiting_documents',
                        ['payment_id' => $successfulPayment['id'] ?? null]
                    );

                    return response()->json([
                        'success' => false,
                        'message' => 'Duffel đã thanh toán nhưng chưa trả đủ chứng từ electronic_ticket. Không thanh toán lại.',
                    ], 409);
                }

                $result = $this->persistTickets(
                    $id,
                    $freshOrder,
                    $successfulPayment
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Đã lưu vé điện tử từ giao dịch Duffel đã thành công.',
                    'data' => array_merge(
                        $result,
                        ['status' => 'completed']
                    ),
                ]);
            }

            if ($awaitingPayment !== true) {
                $this->updateIssuanceState(
                    $id,
                    'payment_unknown',
                    ['error_message' => 'Order không chờ thanh toán nhưng chưa xác nhận được chứng từ điện tử.']
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Order không còn chờ thanh toán nhưng chưa xác nhận được vé đã phát hành. Cần đối soát Duffel.',
                ], 409);
            }

            if ($reconcileOnly) {
                $onlyFailedPayments = !empty($payments) &&
                    collect($payments)->every(
                        fn ($item) => in_array(
                            $item['status'] ?? '',
                            ['failed', 'cancelled'],
                            true
                        )
                    );

                if ($onlyFailedPayments) {
                    $this->updateIssuanceState(
                        $id,
                        'failed',
                        [
                            'payment_id' => $latestPayment['id'] ?? null,
                            'error_message' => 'Giao dịch Duffel trước đó thất bại.',
                        ]
                    );

                    return response()->json([
                        'success' => false,
                        'message' => 'Giao dịch Duffel trước đó đã thất bại. Hãy kiểm tra trạng thái và thực hiện lại bằng thao tác Admin mới.',
                    ], 409);
                }

                $this->updateIssuanceState(
                    $id,
                    'payment_unknown',
                    ['error_message' => 'Chưa xác định được kết quả thanh toán trước đó.']
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Chưa xác định được kết quả thanh toán trước đó. Đã khóa thanh toán mới để tránh trừ tiền hai lần; cần đối soát Duffel.',
                ], 409);
            }

            // Chỉ cho phép thanh toán khi Order được xác nhận là Test Mode.
            // Fail-closed: live_mode true hoặc không có đều bị từ chối.
            if (
                !array_key_exists('live_mode', $order) ||
                $order['live_mode'] !== false
            ) {
                $this->updateIssuanceState(
                    $id,
                    'blocked_live_mode',
                    [
                        'live_mode' => $order['live_mode'] ?? null,
                        'error_message' => 'Thanh toán Duffel chỉ được phép trong Test Mode.',
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Đã chặn thanh toán vì Order không được xác nhận là Test Mode. Không có khoản thanh toán mới nào được gửi.',
                    'live_mode' => $order['live_mode'] ?? null,
                ], 403);
            }

            // Đối chiếu lại số tiền gốc khách đã thanh toán.
            $savedAmount = data_get(
                $journey,
                'GiaGoc',
                data_get($journey, 'DuLieuOrder.total_amount')
            );

            $savedCurrency = strtoupper(trim((string) data_get(
                $journey,
                'TienTeGoc',
                data_get($journey, 'DuLieuOrder.total_currency', '')
            )));

            $latestAmount = $order['total_amount'] ?? null;
            $latestCurrency = strtoupper(
                trim((string) ($order['total_currency'] ?? ''))
            );

            if (
                !is_numeric($savedAmount) ||
                !is_numeric($latestAmount) ||
                $savedCurrency === '' ||
                $savedCurrency !== $latestCurrency ||
                abs((float) $savedAmount - (float) $latestAmount) > 0.009
            ) {
                $this->updateIssuanceState(
                    $id,
                    'failed',
                    [
                        'error_message' => 'Giá Order Duffel đã thay đổi so với giá khách thanh toán.',
                        'latest_amount' => $latestAmount,
                        'latest_currency' => $latestCurrency,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Giá hoặc tiền tệ của Order Duffel đã thay đổi so với đơn khách đã thanh toán. Không tự động trừ số dư Duffel; cần Admin xử lý chênh lệch trước.',
                ], 409);
            }

            // Đánh dấu trước khi gửi request để lần gọi sau không trả tiền lặp.
            $this->updateIssuanceState(
                $id,
                'payment_submitting',
                [
                    'amount' => (string) $latestAmount,
                    'currency' => $latestCurrency,
                ]
            );

            $paymentSubmitted = true;

            $paymentResponse = $client->post(
                $baseUrl . '/air/payments',
                [
                    'data' => [
                        'order_id' => $booking->MaOrderDuffel,
                        'payment' => [
                            'type' => 'balance',
                            'currency' => $latestCurrency,
                            'amount' => (string) $latestAmount,
                        ],
                    ],
                ]
            );

            if (!$paymentResponse->successful()) {
                $status = $paymentResponse->status();
                $paymentErrors = $paymentResponse->json('errors');
                $paymentMeta = $paymentResponse->json('meta');
                $paymentRequestId = data_get($paymentMeta, 'request_id');

                // 5xx có thể đã tạo payment ở phía Duffel. Lưu request_id để đối soát;
                // tuyệt đối không tự gửi lại POST /air/payments trong trường hợp chưa rõ kết quả.
                $uncertain = $status >= 500;

                // Ghi log trước khi cập nhật DB để vẫn giữ request_id nếu DB gặp lỗi.
                Log::warning('Duffel ticket payment failed', [
                    'booking_id' => $id,
                    'order_id' => $booking->MaOrderDuffel,
                    'status' => $status,
                    'request_id' => $paymentRequestId,
                    'meta' => $paymentMeta,
                    'errors' => $paymentErrors,
                ]);

                $this->updateIssuanceState(
                    $id,
                    $uncertain ? 'payment_unknown' : 'failed',
                    [
                        'duffel_http_status' => $status,
                        'duffel_request_id' => $paymentRequestId,
                        'duffel_meta' => $paymentMeta,
                        'duffel_errors' => $paymentErrors,
                        'error_message' => $uncertain
                            ? 'Duffel trả lỗi 5xx sau khi gửi yêu cầu thanh toán; cần đối soát trước khi thử lại.'
                            : 'Duffel từ chối yêu cầu thanh toán.',
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => $uncertain
                        ? 'Duffel trả lỗi máy chủ sau khi nhận yêu cầu. Đã khóa gửi lại thanh toán để tránh trừ tiền hai lần; cần đối soát.'
                        : 'Duffel từ chối thanh toán. Vui lòng kiểm tra số dư và lỗi trả về trước khi thử lại.',
                    'duffel_status' => $status,
                    'duffel_request_id' => $paymentRequestId,
                ], $uncertain ? 502 : 422);
            }

            $payment = $paymentResponse->json('data');

            if (!is_array($payment) || empty($payment['id'])) {
                $this->updateIssuanceState(
                    $id,
                    'payment_unknown',
                    ['error_message' => 'Duffel không trả mã giao dịch thanh toán.']
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không trả mã giao dịch thanh toán. Không gửi lại yêu cầu để tránh thanh toán trùng.',
                ], 502);
            }

            if (($payment['status'] ?? '') === 'failed') {
                $this->updateIssuanceState(
                    $id,
                    'failed',
                    [
                        'payment_id' => $payment['id'],
                        'failure_reason' => $payment['failure_reason'] ?? null,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel từ chối thanh toán: ' .
                        ($payment['failure_reason'] ?? 'Không xác định'),
                ], 422);
            }

            if (($payment['status'] ?? '') === 'pending') {
                $this->updateIssuanceState(
                    $id,
                    'payment_pending',
                    ['payment_id' => $payment['id']]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel đang xử lý thanh toán. Hệ thống sẽ không gửi giao dịch thứ hai.',
                ], 409);
            }

            if (($payment['status'] ?? '') !== 'succeeded') {
                $this->updateIssuanceState(
                    $id,
                    'payment_unknown',
                    [
                        'payment_id' => $payment['id'],
                        'payment_status' => $payment['status'] ?? null,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Chưa xác định được trạng thái thanh toán Duffel. Không gửi lại giao dịch.',
                ], 409);
            }

            $paymentSucceeded = true;

            $this->updateIssuanceState(
                $id,
                'payment_succeeded_waiting_documents',
                ['payment_id' => $payment['id']]
            );

            // Đọc lại Order sau khi thanh toán.
            $finalResponse = $client->get(
                $baseUrl . '/air/orders/' .
                rawurlencode($booking->MaOrderDuffel)
            );

            if (!$finalResponse->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel đã thanh toán thành công nhưng chưa thể lấy chứng từ. Không thanh toán lại.',
                ], 502);
            }

            $finalOrder = $finalResponse->json('data');

            if (
                data_get($finalOrder, 'payment_status.awaiting_payment') !== false
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel đã nhận thanh toán nhưng Order vẫn đang cập nhật. Không thanh toán lại.',
                ], 409);
            }

            $finalDocuments = array_values(array_filter(
                $finalOrder['documents'] ?? [],
                fn ($document) =>
                    is_array($document) &&
                    ($document['type'] ?? '') === 'electronic_ticket'
            ));

            if (!$finalDocuments) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel đã thanh toán nhưng chưa phát hành electronic_ticket. Không tạo vé nội bộ giả và không thanh toán lại.',
                ], 409);
            }

            $result = $this->persistTickets(
                $id,
                $finalOrder,
                $payment
            );

            return response()->json([
                'success' => true,
                'message' => 'Duffel đã thanh toán và vé điện tử đã được lưu.',
                'data' => array_merge(
                    $result,
                    [
                        'status' => 'completed',
                        'payment_id' => $payment['id'],
                        'live_mode' => $payment['live_mode'] ?? null,
                    ]
                ),
            ]);

        } catch (RuntimeException $e) {
            if (isset($id)) {
                $this->updateIssuanceState(
                    $id,
                    $paymentSucceeded
                        ? 'payment_succeeded_waiting_documents'
                        : ($paymentSubmitted || $reconcileOnly ? 'payment_unknown' : 'failed'),
                    ['error_message' => mb_substr($e->getMessage(), 0, 1000)]
                );
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);

        } catch (Throwable $e) {
            Log::error('Duffel ticket issuance failed', [
                'booking_id' => $id,
                'message' => $e->getMessage(),
            ]);

            try {
                $this->updateIssuanceState(
                    $id,
                    $paymentSucceeded
                        ? 'payment_succeeded_waiting_documents'
                        : ($paymentSubmitted || $reconcileOnly ? 'payment_unknown' : 'failed'),
                    ['error_message' => 'Lỗi hệ thống khi xử lý phát hành vé.']
                );
            } catch (Throwable $stateError) {
                Log::error('Could not save Duffel issuance state', [
                    'booking_id' => $id,
                    'message' => $stateError->getMessage(),
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => $paymentSubmitted
                    ? 'Có lỗi sau khi gửi yêu cầu thanh toán Duffel. Hệ thống đã khóa gửi lại để tránh thanh toán trùng; cần đối soát.'
                    : 'Không thể xử lý phát hành vé Duffel.',
            ], 500);
        }
    }
}
