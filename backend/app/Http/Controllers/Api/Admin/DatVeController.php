<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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

        $qrConfirmation = DB::table('QRXacNhanDatVe')
            ->where('MaDatVe', $id)
            ->select([
                'MaQR',
                'MaDatVe',
                'MaXacNhan',
                'DuLieuQR',
                'NgayPhatHanh',
            ])
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'booking' => $booking,
                'details' => $details,
                'payments' => $payments,
                'qr_confirmation' => $qrConfirmation,
            ],
        ]);
    }

    /**
     * Thống kê đơn đặt vé dành cho Admin.
     * Mỗi MaDatVe chỉ được tính là một đơn, không đếm hành khách/chặng bay.
     */
    public function statistics()
    {
        $bookings = DB::table('DatVe');

        return response()->json([
            'success' => true,
            'data' => [
                'tongDonDatVe' => (clone $bookings)->count('MaDatVe'),
                'donDaXacNhan' => (clone $bookings)
                    ->whereIn('TrangThai', ['DaXacNhan', 'HoanThanh'])
                    ->count('MaDatVe'),
                'choXacNhan' => (clone $bookings)
                    ->where('TrangThai', 'ChoXacNhan')
                    ->count('MaDatVe'),
                'choThanhToan' => (clone $bookings)
                    ->where('TrangThai', 'ChoThanhToan')
                    ->count('MaDatVe'),
                'qrNoiBoDaPhatHanh' => DB::table('QRXacNhanDatVe as qr')
                    ->join('DatVe as dv', 'dv.MaDatVe', '=', 'qr.MaDatVe')
                    ->where('dv.NguonDatVe', 'DVMB_NOI_BO')
                    ->count('qr.MaDatVe'),
            ],
        ]);
    }

    /**
     * Phát hành một QR xác nhận nội bộ cho toàn bộ đơn DVMB_NOI_BO.
     * QR chỉ xác nhận quy trình nội bộ; không phải vé hãng hoặc xác nhận giữ chỗ.
     * Việc lưu QR và chuyển trạng thái được thực hiện trong cùng transaction.
     */
    public function issueBookingQr(Request $request, int $id)
    {
        try {
            $result = DB::transaction(function () use ($request, $id) {
                $booking = DB::table('DatVe')
                    ->where('MaDatVe', $id)
                    ->lockForUpdate()
                    ->first();

                if (!$booking) {
                    throw new \RuntimeException('Không tìm thấy đơn đặt vé.');
                }

                if ($booking->NguonDatVe !== 'DVMB_NOI_BO') {
                    throw new \RuntimeException(
                        'QR xác nhận nội bộ chỉ áp dụng cho đơn DVMB Air nội bộ; đơn Duffel dùng luồng phát hành vé riêng.'
                    );
                }

                $journey = json_decode((string) ($booking->DuLieuHanhTrinh ?? ''), true);
                $journey = is_array($journey) ? $journey : [];
                if (($journey['LoaiDuLieu'] ?? '') !== 'YeuCauDatChoNoiBo') {
                    throw new \RuntimeException(
                        'Dữ liệu hành trình không phải yêu cầu đặt chỗ nội bộ hợp lệ.'
                    );
                }

                if (!in_array($booking->TrangThai, ['ChoXacNhan', 'DaXacNhan'], true)) {
                    throw new \RuntimeException(
                        'Chỉ phát hành QR cho đơn đã được xác nhận thanh toán và đang chờ xác nhận hoặc đã xác nhận.'
                    );
                }

                $paid = DB::table('ThanhToan')
                    ->where('MaDatVe', $id)
                    ->where('TrangThai', 'DaThanhToan')
                    ->exists();

                if (!$paid) {
                    throw new \RuntimeException(
                        'Chỉ được phát hành QR sau khi thanh toán đã ở trạng thái DaThanhToan.'
                    );
                }

                $existing = DB::table('QRXacNhanDatVe')
                    ->where('MaDatVe', $id)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    // Sửa trạng thái cho các bản ghi QR đã có trước đó nhưng chưa đồng bộ.
                    if ($booking->TrangThai === 'ChoXacNhan') {
                        DB::table('DatVe')
                            ->where('MaDatVe', $id)
                            ->where('TrangThai', 'ChoXacNhan')
                            ->update(['TrangThai' => 'DaXacNhan']);
                    }

                    return [
                        'created' => false,
                        'MaXacNhan' => $existing->MaXacNhan,
                        'NgayPhatHanh' => $existing->NgayPhatHanh,
                    ];
                }

                $passengers = DB::table('ChiTietDatVe as ct')
                    ->leftJoin('HanhKhach as hk', 'ct.MaHanhKhach', '=', 'hk.MaHanhKhach')
                    ->where('ct.MaDatVe', $id)
                    ->orderBy('ct.MaChiTiet')
                    ->get(['hk.HoTen', 'ct.SoGhe']);

                if ($passengers->isEmpty()) {
                    throw new \RuntimeException(
                        'Đơn chưa có thông tin hành khách để phát hành QR.'
                    );
                }

                $slices = data_get($journey, 'DuLieuOrder.slices')
                    ?: data_get($journey, 'DuLieuOffer.slices')
                    ?: data_get($journey, 'DuLieuSnapshot.slices')
                    ?: data_get($journey, 'DuLieuSnapshot.DuLieuOffer.slices')
                    ?: data_get($journey, 'slices', []);

                $itinerary = [];
                foreach ((array) $slices as $slice) {
                    foreach ((array) data_get($slice, 'segments', []) as $segment) {
                        $itinerary[] = [
                            'flight' => data_get($segment, 'marketing_carrier_flight_number')
                                ?: data_get($segment, 'operating_carrier_flight_number'),
                            'airline' => data_get($segment, 'operating_carrier.name')
                                ?: data_get($segment, 'marketing_carrier.name'),
                            'from' => data_get($segment, 'origin.iata_code'),
                            'from_name' => data_get($segment, 'origin.name'),
                            'to' => data_get($segment, 'destination.iata_code'),
                            'to_name' => data_get($segment, 'destination.name'),
                            'departure' => data_get($segment, 'departing_at'),
                            'arrival' => data_get($segment, 'arriving_at'),
                        ];
                    }
                }

                do {
                    $confirmationCode = Str::upper(Str::random(12));
                } while (DB::table('QRXacNhanDatVe')
                    ->where('MaXacNhan', $confirmationCode)
                    ->exists());
                $issuedAt = now();
                $bookerName = DB::table('NguoiDung')
                    ->where('MaNguoiDung', $booking->MaNguoiDung)
                    ->value('HoTen');

                // Không đưa CCCD, ngày sinh, email hoặc số điện thoại vào QR công khai.
                $data = [
                    'type' => 'DVMB_AIR_BOOKING_CONFIRMATION',
                    'version' => 1,
                    'label' => 'Xác nhận đặt chỗ nội bộ DVMB Air - không phải vé hãng hàng không',
                    'confirmation_code' => $confirmationCode,
                    'booking_id' => (int) $booking->MaDatVe,
                    'booking_reference' => (string) $booking->MaDatCho,
                    'booking_date' => $booking->NgayDat,
                    'issued_at' => $issuedAt->toIso8601String(),
                    'booker_name' => (string) ($bookerName ?? ''),
                    'passengers' => $passengers->map(fn ($passenger) => [
                        'name' => (string) ($passenger->HoTen ?? ''),
                        'seat' => $passenger->SoGhe ?: null,
                    ])->values()->all(),
                    'itinerary' => $itinerary,
                    'total_amount' => (float) $booking->TongTien,
                    'currency' => $booking->TienTe ?: 'VND',
                    'payment_status' => 'DaThanhToan',
                    'booking_status' => 'DaXacNhan',
                    'confirmation_scope' => 'DVMB_INTERNAL_ONLY',
                    'airline_ticket_issued' => false,
                    'airline_seat_held' => false,
                ];

                $canonical = json_encode(
                    $data,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                );
                $appKey = (string) config('app.key');
                if ($appKey === '') {
                    throw new \RuntimeException('Thiếu APP_KEY để ký dữ liệu QR.');
                }
                $signature = hash_hmac('sha256', $canonical, $appKey);
                $qrPayload = json_encode(
                    [
                        'data' => $data,
                        'signature_algorithm' => 'HMAC-SHA256',
                        'signature' => $signature,
                    ],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                );

                DB::table('QRXacNhanDatVe')->insert([
                    'MaDatVe' => $id,
                    'MaXacNhan' => $confirmationCode,
                    'DuLieuQR' => $qrPayload,
                    'MaNguoiDungAdmin' => $request->user()->MaNguoiDung ?? null,
                    'NgayPhatHanh' => $issuedAt,
                ]);

                DB::table('DatVe')
                    ->where('MaDatVe', $id)
                    ->where('TrangThai', 'ChoXacNhan')
                    ->update(['TrangThai' => 'DaXacNhan']);

                return [
                    'created' => true,
                    'MaXacNhan' => $confirmationCode,
                    'NgayPhatHanh' => $issuedAt->toIso8601String(),
                ];
            });

            return response()->json([
                'success' => true,
                'created' => $result['created'],
                'message' => $result['created']
                    ? 'Đã phát hành QR xác nhận nội bộ DVMB Air và chuyển đơn sang DaXacNhan.'
                    : 'Đơn đã có QR. Hệ thống giữ nguyên QR hiện có, không tạo bản trùng.',
                'data' => [
                    'MaDatVe' => $id,
                    'MaXacNhan' => $result['MaXacNhan'],
                    'NgayPhatHanh' => $result['NgayPhatHanh'],
                ],
            ]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'success' => false,
                'message' => 'Không thể phát hành QR xác nhận đặt vé lúc này.',
            ], 500);
        }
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
