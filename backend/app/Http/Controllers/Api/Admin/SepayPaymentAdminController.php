<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SepayPaymentAdminController extends Controller
{
    public function index(Request $request)
    {
        $query = DB::table('sepay_payment_requests as r')
            ->leftJoin('sepay_webhook_events as e', 'e.payment_request_id', '=', 'r.id')
            ->leftJoin('DatVe as dv', 'r.booking_id', '=', 'dv.MaDatVe')
            ->leftJoin('NguoiDung as nd', 'dv.MaNguoiDung', '=', 'nd.MaNguoiDung')
            ->select([
                'r.id as payment_request_id',
                'r.booking_id',
                'r.payment_id',
                'r.payment_code',
                'r.expected_amount',
                'r.bank_code',
                'r.account_number',
                'r.status as payment_status',
                'r.expires_at',
                'r.confirmed_at',
                'r.admin_note',
                'e.id as webhook_event_id',
                'e.sepay_transaction_id',
                'e.gateway',
                'e.transaction_date',
                'e.content as transfer_content',
                'e.transfer_type',
                'e.transfer_amount',
                'e.reference_code',
                'e.match_status',
                'dv.MaDatCho',
                'dv.TrangThai as booking_status',
                'nd.HoTen as customer_name',
                'nd.Email as customer_email',
            ]);

        if ($request->filled('status')) {
            $query->where('r.status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $keyword = '%' . trim($request->input('search')) . '%';
            $query->where(function ($q) use ($keyword) {
                $q->where('r.payment_code', 'like', $keyword)
                    ->orWhere('e.sepay_transaction_id', 'like', $keyword)
                    ->orWhere('dv.MaDatCho', 'like', $keyword)
                    ->orWhere('nd.Email', 'like', $keyword)
                    ->orWhere('nd.HoTen', 'like', $keyword);
            });
        }

        $payments = $query
            ->orderByDesc('r.id')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $payments->items(),
            'pagination' => [
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'per_page' => $payments->perPage(),
                'total' => $payments->total(),
            ],
        ]);
    }

    public function show(int $id)
    {
        $payment = DB::table('sepay_payment_requests as r')
            ->leftJoin('sepay_webhook_events as e', 'e.payment_request_id', '=', 'r.id')
            ->leftJoin('DatVe as dv', 'r.booking_id', '=', 'dv.MaDatVe')
            ->leftJoin('NguoiDung as nd', 'dv.MaNguoiDung', '=', 'nd.MaNguoiDung')
            ->where('r.id', $id)
            ->select([
                'r.*',
                'e.id as webhook_event_id',
                'e.sepay_transaction_id',
                'e.gateway',
                'e.account_number as received_account_number',
                'e.transaction_date',
                'e.content as transfer_content',
                'e.transfer_amount',
                'e.reference_code',
                'e.match_status',
                'dv.MaDatCho',
                'dv.TrangThai as booking_status',
                'nd.HoTen as customer_name',
                'nd.Email as customer_email',
            ])
            ->orderByDesc('e.id')
            ->first();

        if (!$payment) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy yêu cầu thanh toán.',
            ], 404);
        }

        return response()->json(['success' => true, 'data' => $payment]);
    }

    public function confirm(Request $request, int $eventId)
    {
        try {
            $result = DB::transaction(function () use ($request, $eventId) {
                $event = DB::table('sepay_webhook_events')
                    ->where('id', $eventId)
                    ->lockForUpdate()
                    ->first();

                if (!$event || !$event->payment_request_id) {
                    throw new RuntimeException('Giao dịch không gắn với yêu cầu thanh toán hợp lệ.');
                }

                $paymentRequest = DB::table('sepay_payment_requests')
                    ->where('id', $event->payment_request_id)
                    ->lockForUpdate()
                    ->first();

                if (!$paymentRequest) {
                    throw new RuntimeException('Không tìm thấy yêu cầu thanh toán.');
                }

                if ($paymentRequest->status === 'confirmed') {
                    return 'already_confirmed';
                }

                if ($paymentRequest->status !== 'detected' || $event->match_status !== 'matched') {
                    throw new RuntimeException('Giao dịch chưa khớp mã, tài khoản và số tiền. Không thể xác nhận.');
                }

                if (strtolower((string) $event->transfer_type) !== 'in'
                    || abs((float) $event->transfer_amount - (float) $paymentRequest->expected_amount) > 0.009) {
                    throw new RuntimeException('Số tiền hoặc loại giao dịch không hợp lệ.');
                }

                $booking = DB::table('DatVe')
                    ->where('MaDatVe', $paymentRequest->booking_id)
                    ->lockForUpdate()
                    ->first();

                $payment = DB::table('ThanhToan')
                    ->where('MaThanhToan', $paymentRequest->payment_id)
                    ->lockForUpdate()
                    ->first();

                if (!$booking || !$payment) {
                    throw new RuntimeException('Không tìm thấy đơn đặt vé hoặc bản ghi ThanhToan liên quan.');
                }

                if ($booking->TrangThai !== 'ChoThanhToan' || $payment->TrangThai !== 'ChoThanhToan') {
                    throw new RuntimeException('Đơn đặt vé hoặc thanh toán không còn ở trạng thái chờ.');
                }

                $admin = $request->user();
                $adminId = $admin->MaNguoiDung ?? $admin->getAuthIdentifier();
                $transactionCode = substr('SEPAY-' . $event->sepay_transaction_id, 0, 50);

                DB::table('ThanhToan')
                    ->where('MaThanhToan', $paymentRequest->payment_id)
                    ->update([
                        'TrangThai' => 'DaThanhToan',
                        'MaGiaoDich' => $transactionCode,
                        'NgayThanhToan' => now(),
                    ]);

                // Tiền đã được DVMB xác nhận nhận; vé vẫn chờ bước xử lý/phát hành riêng.
                DB::table('DatVe')
                    ->where('MaDatVe', $paymentRequest->booking_id)
                    ->update(['TrangThai' => 'ChoXacNhan']);

                DB::table('sepay_payment_requests')
                    ->where('id', $paymentRequest->id)
                    ->update([
                        'status' => 'confirmed',
                        'confirmed_by' => $adminId,
                        'confirmed_at' => now(),
                        'admin_note' => trim((string) $request->input('note', '')) ?: null,
                        'updated_at' => now(),
                    ]);

                DB::table('sepay_webhook_events')
                    ->where('id', $event->id)
                    ->update([
                        'match_status' => 'confirmed',
                        'updated_at' => now(),
                    ]);

                return 'confirmed';
            });

            return response()->json([
                'success' => true,
                'message' => $result === 'already_confirmed'
                    ? 'Giao dịch này đã được xác nhận trước đó.'
                    : 'Admin đã xác nhận khoản tiền nhận được. Đơn đặt vé chuyển sang trạng thái chờ xử lý.',
                'data' => ['status' => $result],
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
                'message' => 'Không thể xác nhận giao dịch SePay.',
            ], 500);
        }
    }
}
