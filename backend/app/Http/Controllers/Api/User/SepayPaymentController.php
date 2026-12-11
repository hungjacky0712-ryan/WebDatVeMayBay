<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SepayPaymentController extends Controller
{
    public function store(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền tạo yêu cầu thanh toán.',
            ], 403);
        }

        $validated = $request->validate([
            'booking_id' => 'required|integer|min:1',
        ]);

        $bankCode = trim((string) config('services.sepay.bank_code', ''));
        $accountNumber = trim((string) config('services.sepay.account_number', ''));
        $accountHolder = trim((string) config('services.sepay.account_holder', ''));

        if ($bankCode === '' || $accountNumber === '') {
            return response()->json([
                'success' => false,
                'message' => 'Chưa cấu hình tài khoản SePay trên backend.',
            ], 503);
        }

        try {
            $payment = DB::transaction(function () use (
                $validated,
                $user,
                $bankCode,
                $accountNumber,
                $accountHolder
            ) {
                $booking = DB::table('DatVe')
                    ->where('MaDatVe', $validated['booking_id'])
                    ->where('MaNguoiDung', $user->MaNguoiDung)
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new RuntimeException(
                        'Không tìm thấy đơn đặt vé thuộc tài khoản của bạn.'
                    );
                }

                // Kiểm tra yêu cầu thanh toán cũ trước trạng thái booking.
                // Khi Admin đã xác nhận, DatVe có thể chuyển khỏi ChoThanhToan;
                // khách vẫn phải mở lại được biên nhận đã xác nhận.
                $existing = DB::table('sepay_payment_requests')
                    ->where('booking_id', $booking->MaDatVe)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if (
                    $existing &&
                    in_array($existing->status, ['detected', 'confirmed'], true)
                ) {
                    return $existing;
                }

                if ($booking->TrangThai !== 'ChoThanhToan') {
                    throw new RuntimeException(
                        'Đơn đặt vé không còn ở trạng thái chờ thanh toán.'
                    );
                }

                $journey = json_decode(
                    (string) ($booking->DuLieuHanhTrinh ?? ''),
                    true
                );
                $journey = is_array($journey) ? $journey : [];

                $hasDuffelOrder =
                    ($booking->NguonDatVe ?? '') === 'Duffel' &&
                    !empty($booking->MaOrderDuffel);

                $isVerifiedInternalRequest =
                    ($booking->NguonDatVe ?? '') === 'DVMB_NOI_BO' &&
                    ($journey['LoaiDuLieu'] ?? '') === 'YeuCauDatChoNoiBo' &&
                    ($journey['DaXacMinhGia'] ?? false) === true &&
                    !empty($journey['OfferId']) &&
                    hash_equals(
                        (string) $booking->MaOfferDuffel,
                        (string) $journey['OfferId']
                    ) &&
                    empty($booking->MaOrderDuffel);

                if (!$hasDuffelOrder && !$isVerifiedInternalRequest) {
                    throw new RuntimeException(
                        'Đơn chưa có Order Duffel hợp lệ hoặc yêu cầu nội bộ chưa được xác minh giá.'
                    );
                }

                $amount = (float) $booking->TongTien;
                if (!is_finite($amount) || $amount <= 0 || $amount > 9999999999.99) {
                    throw new RuntimeException('Số tiền thanh toán không hợp lệ.');
                }

                if (strtoupper((string) ($booking->TienTe ?? '')) !== 'VND') {
                    throw new RuntimeException(
                        'Đơn đặt vé chưa được quy đổi sang VND.'
                    );
                }

                $cancellationInProgress = DB::table('booking_cancellations')
                    ->where('booking_id', $booking->MaDatVe)
                    ->whereIn('status', [
                        'quoting',
                        'quoted',
                        'confirming',
                        'confirmed',
                    ])
                    ->exists();

                if ($cancellationInProgress) {
                    throw new RuntimeException(
                        'Đơn đang có yêu cầu hủy hoặc đã được hủy. Không thể tạo mã thanh toán mới.'
                    );
                }

                // Nếu đã có giao dịch đang phát hiện, không tạo QR khác.
                if ($existing && $existing->status === 'detected') {
                    return $existing;
                }

                // Tái sử dụng QR đang còn hạn.
                if (
                    $existing &&
                    $existing->status === 'pending' &&
                    strtotime((string) $existing->expires_at) > time()
                ) {
                    return $existing;
                }

                // Hết hạn thì đánh dấu rõ trước khi tạo yêu cầu mới.
                if ($existing && $existing->status === 'pending') {
                    DB::table('sepay_payment_requests')
                        ->where('id', $existing->id)
                        ->where('status', 'pending')
                        ->update([
                            'status' => 'expired',
                            'updated_at' => now(),
                        ]);
                }

                $prefix = strtoupper(
                    (string) config('services.sepay.payment_prefix', 'DVMB')
                );
                $paymentCode = '';

                for ($attempt = 0; $attempt < 10; $attempt++) {
                    $candidate = $prefix . strtoupper(Str::random(7));

                    $exists = DB::table('sepay_payment_requests')
                        ->where('payment_code', $candidate)
                        ->exists();

                    if (!$exists) {
                        $paymentCode = $candidate;
                        break;
                    }
                }

                if ($paymentCode === '') {
                    throw new RuntimeException(
                        'Không thể tạo mã thanh toán duy nhất. Vui lòng thử lại.'
                    );
                }

                $paymentId = DB::table('ThanhToan')
                    ->where('MaDatVe', $booking->MaDatVe)
                    ->where('PhuongThuc', 'SePay QR')
                    ->where('TrangThai', 'ChoThanhToan')
                    ->orderByDesc('MaThanhToan')
                    ->value('MaThanhToan');

                if (!$paymentId) {
                    $paymentId = DB::table('ThanhToan')->insertGetId([
                        'MaDatVe' => $booking->MaDatVe,
                        'PhuongThuc' => 'SePay QR',
                        'SoTien' => $amount,
                        'TrangThai' => 'ChoThanhToan',
                        'MaGiaoDich' => null,
                        'NgayThanhToan' => null,
                    ], 'MaThanhToan');
                } else {
                    DB::table('ThanhToan')
                        ->where('MaThanhToan', $paymentId)
                        ->update([
                            'SoTien' => $amount,
                            'MaGiaoDich' => null,
                            'NgayThanhToan' => null,
                        ]);
                }

                $expiresAt = now()->addMinutes(
                    max(5, (int) config('services.sepay.payment_expire_minutes', 15))
                );

                $qrBaseUrl = rtrim(
                    (string) config(
                        'services.sepay.qr_base_url',
                        'https://vietqr.app/img'
                    ),
                    '?'
                );

                $qrParams = [
                    'acc' => $accountNumber,
                    'bank' => $bankCode,
                    'amount' => (int) round($amount),
                    'des' => $paymentCode,
                    'template' => 'compact',
                    'showinfo' => 'true',
                ];

                if ($accountHolder !== '') {
                    $qrParams['holder'] = Str::ascii($accountHolder);
                }

                $qrUrl = $qrBaseUrl . '?' . http_build_query(
                    $qrParams,
                    '',
                    '&',
                    PHP_QUERY_RFC3986
                );

                $requestId = DB::table('sepay_payment_requests')->insertGetId([
                    'booking_id' => $booking->MaDatVe,
                    'payment_id' => $paymentId,
                    'payment_code' => $paymentCode,
                    'expected_amount' => $amount,
                    'bank_code' => $bankCode,
                    'account_number' => $accountNumber,
                    'account_holder' => $accountHolder ?: null,
                    'qr_url' => $qrUrl,
                    'status' => 'pending',
                    'expires_at' => $expiresAt,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return DB::table('sepay_payment_requests')
                    ->where('id', $requestId)
                    ->first();
            });

            return response()->json([
                'success' => true,
                'message' => 'Đã tạo hoặc khôi phục thông tin chuyển khoản SePay.',
                'data' => $this->present($payment),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Không thể tạo yêu cầu thanh toán SePay.',
            ], 500);
        }
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền xem yêu cầu thanh toán.',
            ], 403);
        }

        $payment = DB::table('sepay_payment_requests as r')
            ->join('DatVe as dv', 'r.booking_id', '=', 'dv.MaDatVe')
            ->where('r.id', $id)
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->select('r.*')
            ->first();

        if (!$payment) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy yêu cầu thanh toán.',
            ], 404);
        }

        if (
            $payment->status === 'pending' &&
            strtotime((string) $payment->expires_at) <= time()
        ) {
            DB::table('sepay_payment_requests')
                ->where('id', $payment->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'expired',
                    'updated_at' => now(),
                ]);

            $payment->status = 'expired';
        }

        $event = DB::table('sepay_webhook_events')
            ->where('payment_request_id', $payment->id)
            ->orderByDesc('id')
            ->first([
                'match_status',
                'transfer_amount',
                'transaction_date',
                'reference_code',
                'sepay_transaction_id',
            ]);

        return response()->json([
            'success' => true,
            'data' => array_merge(
                $this->present($payment),
                ['latest_event' => $event]
            ),
        ]);
    }

    private function present(object $payment): array
    {
        $paymentRecord = DB::table('ThanhToan')
            ->where('MaThanhToan', $payment->payment_id)
            ->first([
                'MaThanhToan',
                'MaDatVe',
                'PhuongThuc',
                'SoTien',
                'TrangThai',
                'MaGiaoDich',
                'NgayThanhToan',
            ]);

        $latestEvent = DB::table('sepay_webhook_events')
            ->where('payment_request_id', $payment->id)
            ->orderByDesc('id')
            ->first([
                'sepay_transaction_id',
                'transaction_date',
                'reference_code',
                'transfer_amount',
                'transfer_type',
                'match_status',
            ]);

        return [
            'id' => $payment->id,
            'booking_id' => $payment->booking_id,
            'payment_code' => $payment->payment_code,
            'expected_amount' => (float) $payment->expected_amount,
            'bank_code' => $payment->bank_code,
            'account_number' => $payment->account_number,
            'account_holder' => $payment->account_holder,
            'qr_url' => $payment->qr_url,
            'status' => $payment->status,
            'expires_at' => $payment->expires_at,
            'confirmed_at' => $payment->confirmed_at ?? null,
            'payment_record' => $paymentRecord,
            'latest_event' => $latestEvent,
        ];
    }
}
