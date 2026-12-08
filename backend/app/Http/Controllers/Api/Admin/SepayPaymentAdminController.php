<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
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

    /**
     * Danh sách yêu cầu hoàn tiền.
     */
    public function refundIndex(Request $request)
    {
        $query = DB::table('booking_refund_requests as rr')
            ->join('DatVe as dv', 'rr.booking_id', '=', 'dv.MaDatVe')
            ->join('NguoiDung as nd', 'rr.customer_id', '=', 'nd.MaNguoiDung')
            ->leftJoin('ThanhToan as tt', 'rr.payment_id', '=', 'tt.MaThanhToan')
            ->select([
                'rr.id',
                'rr.booking_id',
                'rr.payment_id',
                'rr.customer_id',
                'rr.amount',
                'rr.currency',
                'rr.status',
                'rr.reason',
                'rr.admin_note',
                'rr.refund_transaction_id',
                'rr.requested_at',
                'rr.processed_at',
                'rr.refunded_at',
                'rr.created_at',
                'dv.MaDatCho',
                'dv.TrangThai as booking_status',
                'nd.HoTen as customer_name',
                'nd.Email as customer_email',
                'tt.PhuongThuc',
                'tt.MaGiaoDich',
            ]);

        if ($request->filled('status')) {
            $query->where(
                'rr.status',
                $request->input('status')
            );
        }

        if ($request->filled('search')) {
            $keyword = '%' . trim($request->input('search')) . '%';

            $query->where(function ($q) use ($keyword) {
                $q->where('dv.MaDatCho', 'like', $keyword)
                    ->orWhere('nd.HoTen', 'like', $keyword)
                    ->orWhere('nd.Email', 'like', $keyword)
                    ->orWhere('rr.reason', 'like', $keyword);
            });
        }

        $requests = $query
            ->orderByDesc('rr.id')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $requests->items(),
            'pagination' => [
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
                'per_page' => $requests->perPage(),
                'total' => $requests->total(),
            ],
        ]);
    }

    /**
     * Chi tiết yêu cầu hoàn tiền.
     */
    public function refundShow(int $id)
    {
        $item = DB::table('booking_refund_requests as rr')
            ->join('DatVe as dv', 'rr.booking_id', '=', 'dv.MaDatVe')
            ->join('NguoiDung as nd', 'rr.customer_id', '=', 'nd.MaNguoiDung')
            ->leftJoin('ThanhToan as tt', 'rr.payment_id', '=', 'tt.MaThanhToan')
            ->where('rr.id', $id)
            ->select([
                'rr.*',
                'dv.MaDatCho',
                'dv.TrangThai as booking_status',
                'dv.TongTien as booking_amount',
                'nd.HoTen as customer_name',
                'nd.Email as customer_email',
                'tt.PhuongThuc',
                'tt.SoTien as payment_amount',
                'tt.TrangThai as payment_status',
                'tt.MaGiaoDich as payment_transaction_id',
                'tt.NgayThanhToan',
            ])
            ->first();

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy yêu cầu hoàn tiền.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $item,
        ]);
    }

    /**
     * Duyệt yêu cầu hoàn tiền.
     * Duyệt không có nghĩa là tiền đã được chuyển.
     */
    public function approveRefund(Request $request, int $id)
    {
        $validated = $request->validate([
            'admin_note' => 'nullable|string|max:1000',
        ]);

        try {
            DB::transaction(function () use ($request, $id, $validated) {
                // Đọc booking_id trước, sau đó khóa theo thứ tự booking -> refund -> payment.
                $initialRefund = DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->first();

                if (!$initialRefund) {
                    throw new RuntimeException('Không tìm thấy yêu cầu hoàn tiền.');
                }

                $booking = DB::table('DatVe')
                    ->where('MaDatVe', $initialRefund->booking_id)
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new RuntimeException('Không tìm thấy đơn đặt vé liên quan.');
                }

                $refund = DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$refund || (int) $refund->booking_id !== (int) $booking->MaDatVe) {
                    throw new RuntimeException('Yêu cầu hoàn tiền không còn hợp lệ.');
                }

                if ($refund->status !== 'pending_review') {
                    throw new RuntimeException('Chỉ có thể duyệt yêu cầu đang chờ xử lý.');
                }

                if ((int) $booking->MaNguoiDung !== (int) $refund->customer_id) {
                    throw new RuntimeException('Khách hàng của yêu cầu không khớp với chủ đơn đặt vé.');
                }

                $payment = DB::table('ThanhToan')
                    ->where('MaThanhToan', $refund->payment_id)
                    ->where('MaDatVe', $refund->booking_id)
                    ->lockForUpdate()
                    ->first();

                if (
                    !$payment ||
                    $payment->TrangThai !== 'DaThanhToan' ||
                    abs((float) $payment->SoTien - (float) $refund->amount) > 0.009
                ) {
                    throw new RuntimeException(
                        'Không thể duyệt vì thông tin thanh toán gốc không còn hợp lệ hoặc đã được hoàn tiền.'
                    );
                }

                // Khóa booking tuần tự hóa các lần duyệt khác nhau của cùng đơn.
                $otherProcessedRefund = DB::table('booking_refund_requests')
                    ->where('booking_id', $refund->booking_id)
                    ->where('id', '<>', $id)
                    ->whereIn('status', ['approved', 'refunded'])
                    ->exists();

                if ($otherProcessedRefund) {
                    throw new RuntimeException(
                        'Đơn này đã có một yêu cầu hoàn tiền khác được duyệt hoặc hoàn tất.'
                    );
                }

                $admin = $request->user();
                $adminId = $admin->MaNguoiDung ?? $admin->getAuthIdentifier();

                DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->update([
                        'status' => 'approved',
                        'admin_note' => trim(
                            (string) ($validated['admin_note'] ?? '')
                        ) ?: null,
                        'processed_by' => $adminId,
                        'processed_at' => now(),
                        'updated_at' => now(),
                    ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Đã duyệt yêu cầu. Cần thực hiện chuyển tiền hoàn riêng.',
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
                'message' => 'Không thể duyệt yêu cầu hoàn tiền.',
            ], 500);
        }
    }

    /**
     * Từ chối yêu cầu hoàn tiền.
     */
    public function rejectRefund(Request $request, int $id)
    {
        $validated = $request->validate([
            'admin_note' => 'required|string|min:3|max:1000',
        ]);

        try {
            DB::transaction(function () use ($request, $id, $validated) {
                $refund = DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$refund) {
                    throw new RuntimeException('Không tìm thấy yêu cầu hoàn tiền.');
                }

                if ($refund->status !== 'pending_review') {
                    throw new RuntimeException('Chỉ có thể từ chối yêu cầu đang chờ xử lý.');
                }

                $admin = $request->user();
                $adminId = $admin->MaNguoiDung ?? $admin->getAuthIdentifier();

                DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->update([
                        'status' => 'rejected',
                        'admin_note' => trim($validated['admin_note']),
                        'processed_by' => $adminId,
                        'processed_at' => now(),
                        'updated_at' => now(),
                    ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Đã từ chối yêu cầu hoàn tiền.',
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
                'message' => 'Không thể từ chối yêu cầu hoàn tiền.',
            ], 500);
        }
    }

    /**
     * Xác nhận đã chuyển tiền hoàn thực tế.
     * Chỉ cập nhật sau khi Admin đã thực hiện chuyển tiền bên ngoài hệ thống.
     */
    public function markRefunded(Request $request, int $id)
    {
        $validated = $request->validate([
            'refund_transaction_id' => 'required|string|max:100',
            'admin_note' => 'nullable|string|max:1000',
        ]);

        try {
            DB::transaction(function () use ($request, $id, $validated) {
                // Đọc booking_id trước, sau đó khóa theo thứ tự booking -> refund -> payment.
                $initialRefund = DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->first();

                if (!$initialRefund) {
                    throw new RuntimeException('Không tìm thấy yêu cầu hoàn tiền.');
                }

                $booking = DB::table('DatVe')
                    ->where('MaDatVe', $initialRefund->booking_id)
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new RuntimeException('Không tìm thấy đơn đặt vé liên quan.');
                }

                $refund = DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$refund || (int) $refund->booking_id !== (int) $booking->MaDatVe) {
                    throw new RuntimeException('Yêu cầu hoàn tiền không còn hợp lệ.');
                }

                if ($refund->status !== 'approved') {
                    throw new RuntimeException(
                        'Yêu cầu phải được duyệt trước khi xác nhận hoàn tiền.'
                    );
                }

                if ((int) $booking->MaNguoiDung !== (int) $refund->customer_id) {
                    throw new RuntimeException('Khách hàng của yêu cầu không khớp với chủ đơn đặt vé.');
                }

                $payment = DB::table('ThanhToan')
                    ->where('MaThanhToan', $refund->payment_id)
                    ->where('MaDatVe', $refund->booking_id)
                    ->lockForUpdate()
                    ->first();

                if (
                    !$payment ||
                    $payment->TrangThai !== 'DaThanhToan' ||
                    abs((float) $payment->SoTien - (float) $refund->amount) > 0.009
                ) {
                    throw new RuntimeException(
                        'Không thể xác nhận hoàn tiền vì thanh toán gốc không còn hợp lệ hoặc đã được hoàn tiền.'
                    );
                }

                $transactionId = trim((string) $validated['refund_transaction_id']);
                if ($transactionId === '') {
                    throw new RuntimeException('Mã giao dịch hoàn tiền không được để trống.');
                }

                $otherProcessedRefund = DB::table('booking_refund_requests')
                    ->where('booking_id', $refund->booking_id)
                    ->where('id', '<>', $id)
                    ->whereIn('status', ['approved', 'refunded'])
                    ->exists();

                if ($otherProcessedRefund) {
                    throw new RuntimeException(
                        'Đơn này đã có một yêu cầu hoàn tiền khác được duyệt hoặc hoàn tất.'
                    );
                }

                $duplicate = DB::table('booking_refund_requests')
                    ->where('refund_transaction_id', $transactionId)
                    ->where('id', '<>', $id)
                    ->exists();

                if ($duplicate) {
                    throw new RuntimeException('Mã giao dịch hoàn tiền đã được sử dụng.');
                }

                $admin = $request->user();
                $adminId = $admin->MaNguoiDung ?? $admin->getAuthIdentifier();

                // Giữ ghi chú lúc duyệt; nếu có ghi chú hoàn tiền mới thì nối thêm.
                $refundNote = trim((string) ($validated['admin_note'] ?? ''));
                $adminNote = trim((string) ($refund->admin_note ?? ''));
                if ($refundNote !== '') {
                    $adminNote = $adminNote === ''
                        ? $refundNote
                        : $adminNote . "\n[Hoàn tiền] " . $refundNote;
                }

                // Cả hai thay đổi nằm trong một transaction để không bị lệch trạng thái.
                DB::table('ThanhToan')
                    ->where('MaThanhToan', $payment->MaThanhToan)
                    ->update([
                        'TrangThai' => 'DaHoanTien',
                    ]);

                DB::table('booking_refund_requests')
                    ->where('id', $id)
                    ->update([
                        'status' => 'refunded',
                        'refund_transaction_id' => $transactionId,
                        'refunded_by' => $adminId,
                        'admin_note' => $adminNote !== '' ? $adminNote : null,
                        'refunded_at' => now(),
                        'updated_at' => now(),
                        // Giữ processed_by/processed_at để bảo toàn người và thời điểm duyệt.
                    ]);
            });

            return response()->json([
                'success' => true,
                'message' => 'Đã ghi nhận giao dịch hoàn tiền và cập nhật trạng thái thanh toán.',
            ]);
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $nativeCode = (int) ($e->errorInfo[1] ?? 0);

            if ($sqlState === '23505' || in_array($nativeCode, [2601, 2627], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Mã giao dịch hoàn tiền đã được sử dụng.',
                ], 422);
            }

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Không thể cập nhật trạng thái hoàn tiền.',
            ], 500);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Không thể cập nhật trạng thái hoàn tiền.',
            ], 500);
        }
    }

}
