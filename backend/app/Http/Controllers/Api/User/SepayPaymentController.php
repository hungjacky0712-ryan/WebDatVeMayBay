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
                'message' => 'Chưa cấu hình tài khoản SePay Test Mode trên backend.',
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
                    throw new RuntimeException('Không tìm thấy đơn đặt vé thuộc tài khoản của bạn.');
                }

                if ($booking->TrangThai !== 'ChoThanhToan') {
                    throw new RuntimeException('Đơn đặt vé không còn ở trạng thái chờ thanh toán.');
                }

                if (($booking->NguonDatVe ?? '') !== 'Duffel') {
                    throw new RuntimeException('Đơn đặt vé không có nguồn dữ liệu chuyến bay hợp lệ.');
                }

                // Cho phép thanh toán đơn có Order Duffel thật hoặc bản sao chuyến đã chọn.
                // Bản sao phải do backend lưu trong DuLieuHanhTrinh; không tin dữ liệu từ URL/frontend.
                $journeyData = json_decode(
                    (string) ($booking->DuLieuHanhTrinh ?? ''),
                    true
                );

                $hasDuffelOrder = !empty($booking->MaOrderDuffel);
                $hasSnapshot = is_array($journeyData)
                    && ($journeyData['LoaiDuLieu'] ?? null) === 'BanSaoChuyenDaChon'
                    && is_array($journeyData['DuLieuChon'] ?? null)
                    && !empty($journeyData['DuLieuChon']['offer_id'])
                    && !empty($journeyData['DuLieuChon']['HanhTrinh']);

                if (!$hasDuffelOrder && !$hasSnapshot) {
                    throw new RuntimeException('Đơn đặt vé chưa có Order Duffel hoặc bản sao hành trình hợp lệ.');
                }

                $amount = (float) $booking->TongTien;
                if ($amount <= 0 || $amount > 9999999999.99) {
                    throw new RuntimeException('Số tiền thanh toán không hợp lệ.');
                }

                if (($booking->TienTe ?? 'VND') !== 'VND') {
                    throw new RuntimeException('Đơn đặt vé chưa được quy đổi sang VND.');
                }

                $cancellationInProgress = DB::table('booking_cancellations')
                    ->where('booking_id', $booking->MaDatVe)
                    ->whereIn('status', ['quoting', 'quoted', 'confirming', 'confirmed'])
                    ->exists();

                if ($cancellationInProgress) {
                    throw new RuntimeException(
                        'Đơn đang có yêu cầu hủy hoặc đã được hủy. Không thể tạo mã thanh toán mới.'
                    );
                }

                $existing = DB::table('sepay_payment_requests')
                    ->where('booking_id', $booking->MaDatVe)
                    ->whereIn('status', ['pending', 'detected', 'confirmed'])
                    ->orderByDesc('id')
                    ->first();

                if ($existing && in_array($existing->status, ['detected', 'confirmed'], true)) {
                    return $existing;
                }

                if (
                    $existing &&
                    $existing->status === 'pending' &&
                    strtotime((string) $existing->expires_at) > time()
                ) {
                    return $existing;
                }

                $prefix = strtoupper((string) config('services.sepay.payment_prefix', 'DVMB'));
                $paymentCode = '';
                for ($attempt = 0; $attempt < 10; $attempt++) {
                    $candidate = $prefix . strtoupper(Str::random(7));
                    if (!DB::table('sepay_payment_requests')->where('payment_code', $candidate)->exists()) {
                        $paymentCode = $candidate;
                        break;
                    }
                }
                if ($paymentCode === '') {
                    throw new RuntimeException('Không thể tạo mã thanh toán duy nhất. Vui lòng thử lại.');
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
                        ->update(['SoTien' => $amount]);
                }

                $expiresAt = now()->addMinutes(max(5, (int) config('services.sepay.payment_expire_minutes', 15)));
                $qrBaseUrl = rtrim((string) config('services.sepay.qr_base_url', 'https://vietqr.app/img'), '?');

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
                $qrUrl = $qrBaseUrl . '?' . http_build_query($qrParams, '', '&', PHP_QUERY_RFC3986);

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

                return DB::table('sepay_payment_requests')->where('id', $requestId)->first();
            });

            return response()->json([
                'success' => true,
                'message' => 'Đã tạo thông tin chuyển khoản SePay.',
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

        if ($payment->status === 'pending' && strtotime((string) $payment->expires_at) < time()) {
            DB::table('sepay_payment_requests')
                ->where('id', $payment->id)
                ->where('status', 'pending')
                ->update(['status' => 'expired', 'updated_at' => now()]);
            $payment->status = 'expired';
        }

        $event = DB::table('sepay_webhook_events')
            ->where('payment_request_id', $payment->id)
            ->orderByDesc('id')
            ->first(['match_status', 'transfer_amount', 'transaction_date', 'reference_code']);

        return response()->json([
            'success' => true,
            'data' => array_merge($this->present($payment), [
                'latest_event' => $event,
            ]),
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
