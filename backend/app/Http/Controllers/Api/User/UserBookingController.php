<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Services\CurrencyRateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class UserBookingController extends Controller
{
    /**
     * Quy đổi tiền tệ về VND, không cộng phụ thu.
     */
    private function convertToVnd(float $amount, string $currency): array
    {
        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('Tổng tiền Duffel không hợp lệ.');
        }

        $currency = strtoupper(trim($currency));

        if ($currency === 'GBP') {
            return app(CurrencyRateService::class)
                ->convertGbpToVnd($amount);
        }

        if ($currency === 'VND') {
            return [
                'original_amount' => round($amount, 2),
                'original_currency' => 'VND',
                'converted_amount' => (int) round($amount),
                'currency' => 'VND',
                'exchange_rate' => 1,
                'rate_provider' => 'Direct',
                'rate_updated_at' => now()->toIso8601String(),
                'is_stale' => false,
            ];
        }

        throw new RuntimeException(
            'Đồng tiền ' . $currency . ' chưa được hỗ trợ.'
        );
    }

    /**
     * Kiểm tra tỷ giá trước khi tạo đơn HOLD.
     */
    private function prepareExchangeRate(string $currency): void
    {
        $currency = strtoupper(trim($currency));

        if ($currency === 'GBP') {
            app(CurrencyRateService::class)->getGbpVndRate();
            return;
        }

        if ($currency !== 'VND') {
            throw new RuntimeException(
                'Đồng tiền ' . $currency . ' chưa được hỗ trợ.'
            );
        }
    }

    /**
     * Tạo mã đặt chỗ nội bộ tối đa 10 ký tự.
     */
    private function makeBookingReference(array $order): string
    {
        $reference = trim((string) ($order['booking_reference'] ?? ''));

        if ($reference !== '' && strlen($reference) <= 10) {
            return $reference;
        }

        return strtoupper(Str::random(10));
    }

    /**
     * Tạo đơn giữ chỗ Duffel.
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền đặt vé.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'offer_id' => 'required|string|max:255',

            'passengers' => 'required|array|min:1|max:9',

            'passengers.*.HoTen' => 'required|string|max:100',
            'passengers.*.CCCD' => 'required|string|max:20',
            'passengers.*.NgaySinh' => 'required|date_format:Y-m-d|before:today',
            'passengers.*.GioiTinh' => 'required|in:Nam,Nữ,male,female,m,f',
            'passengers.*.QuocTich' => 'nullable|string|max:50',

            'contact.EmailLienHe' => 'required|email|max:100',
            'contact.SDTLienHe' => 'required|string|max:30',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Thông tin đặt vé chưa hợp lệ.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $token = config('services.duffel.token');
        $baseUrl = rtrim(
            config('services.duffel.base_url') ?? '',
            '/'
        );

        if (!$token || !$baseUrl) {
            return response()->json([
                'success' => false,
                'message' => 'Chưa cấu hình Duffel API.',
            ], 500);
        }

        $offerId = trim($request->input('offer_id'));
        $contact = $request->input('contact');
        $passengers = $request->input('passengers');

        // Kiểm tra CCCD không bị lặp trong cùng đơn.
        $identities = array_column($passengers, 'CCCD');

        if (count($identities) !== count(array_unique($identities))) {
            return response()->json([
                'success' => false,
                'message' => 'Thông tin CCCD của hành khách không được trùng nhau.',
            ], 422);
        }

        // Kiểm tra đơn trùng đang chờ thanh toán.
        $existingBooking = DB::table('DatVe')
            ->where('MaNguoiDung', $user->MaNguoiDung)
            ->where('MaOfferDuffel', $offerId)
            ->where('TrangThai', 'ChoThanhToan')
            ->exists();

        if ($existingBooking) {
            return response()->json([
                'success' => false,
                'message' => 'Bạn đã có đơn đặt chỗ này đang chờ thanh toán.',
            ], 409);
        }

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->withHeaders([
                    'Duffel-Version' => 'v2',
                ])
                ->connectTimeout(10)
                ->timeout(30);

            // 1. Lấy thông tin Offer trực tiếp từ Duffel.
            $offerResponse = $client->get(
                $baseUrl . '/air/offers/' . urlencode($offerId)
            );

            if (!$offerResponse->successful()) {
                $duffelError = $offerResponse->json('errors.0.code');

                Log::warning('Duffel get offer failed', [
                    'status' => $offerResponse->status(),
                    'offer_id' => $offerId,
                    'error_code' => $duffelError,
                    'response' => $offerResponse->json(),
                ]);

                if ($duffelError === 'offer_no_longer_available') {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                        'message' => 'Chuyến bay bạn chọn không còn khả dụng. Vui lòng tìm kiếm và chọn chuyến bay khác.',
                        'retry_search' => true,
                    ], 409);
                }

                return response()->json([
                    'success' => false,
                    'message' => 'Không thể xác minh chuyến bay với Duffel. Vui lòng thử lại.',
                    'duffel_status' => $offerResponse->status(),
                ], 502);
            }

            // Lấy dữ liệu Offer sau khi xác minh thành công.
            $offer = $offerResponse->json('data');

            if (!$offer || empty($offer['id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không trả về thông tin chuyến bay hợp lệ.',
                ], 502);
            }

            // 2. Kiểm tra khả năng giữ chỗ.
            $requiresInstantPayment =
                $offer['payment_requirements']['requires_instant_payment']
                ?? true;

            if ($requiresInstantPayment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Chuyến bay yêu cầu thanh toán ngay. Hiện chưa thể tạo đơn giữ chỗ cho Offer này.',
                ], 422);
            }

            // 3. Kiểm tra tỷ giá trước khi tạo HOLD.
            $offerCurrency = strtoupper(
                $offer['total_currency'] ?? ''
            );

            $this->prepareExchangeRate($offerCurrency);

            // 4. Chuẩn hóa số điện thoại.
            $phone = preg_replace(
                '/[\s().-]/',
                '',
                $contact['SDTLienHe']
            );

            if (str_starts_with($phone, '0')) {
                $phone = '+84' . substr($phone, 1);
            } elseif (str_starts_with($phone, '84')) {
                $phone = '+' . $phone;
            } elseif (!str_starts_with($phone, '+')) {
                $phone = '+' . $phone;
            }

            if (strlen($phone) > 15) {
                return response()->json([
                    'success' => false,
                    'message' => 'Số điện thoại sau khi chuẩn hóa vượt quá 15 ký tự.',
                ], 422);
            }

            // 5. Chuẩn hóa hành khách theo định dạng Duffel.
            $duffelPassengers = [];

            foreach ($passengers as $passenger) {
                $fullName = trim(
                    preg_replace('/\s+/u', ' ', $passenger['HoTen'])
                );

                $nameParts = preg_split('/\s+/u', $fullName);

                if (count($nameParts) < 2) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Họ tên hành khách phải có đầy đủ họ và tên.',
                    ], 422);
                }

                $familyName = array_shift($nameParts);
                $givenName = implode(' ', $nameParts);

                $gender = mb_strtolower($passenger['GioiTinh']);

                $isMale = in_array(
                    $gender,
                    ['nam', 'male', 'm'],
                    true
                );

                $duffelPassengers[] = [
                    'type' => 'adult',
                    'title' => $isMale ? 'mr' : 'ms',
                    'given_name' => $givenName,
                    'family_name' => $familyName,
                    'born_on' => $passenger['NgaySinh'],
                    'gender' => $isMale ? 'm' : 'f',
                    'email' => $contact['EmailLienHe'],
                    'phone_number' => $phone,
                ];
            }

            // 6. Tạo đơn HOLD trên Duffel.
            $orderResponse = $client->post(
                $baseUrl . '/air/orders',
                [
                    'data' => [
                        'type' => 'hold',
                        'selected_offers' => [$offerId],
                        'passengers' => $duffelPassengers,
                    ],
                ]
            );

            if (!$orderResponse->successful()) {
                Log::warning('Duffel create order failed', [
                    'status' => $orderResponse->status(),
                    'offer_id' => $offerId,
                    'response' => $orderResponse->json(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không thể tạo đơn giữ chỗ.',
                    'duffel_status' => $orderResponse->status(),
                    'error' => $orderResponse->json(),
                ], 502);
            }

            $order = $orderResponse->json('data');

            if (empty($order['id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel chưa trả về mã đơn hàng hợp lệ.',
                ], 502);
            }

            // 7. Xác nhận trạng thái thanh toán của Order.
            $awaitingPayment =
                $order['payment_status']['awaiting_payment'] ?? false;

            if (!$awaitingPayment) {
                Log::warning('Duffel order is not awaiting payment', [
                    'order_id' => $order['id'],
                    'payment_status' => $order['payment_status'] ?? null,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Đơn Duffel không ở trạng thái chờ thanh toán. Cần kiểm tra Order trước khi tiếp tục.',
                ], 422);
            }

            // 8. Lấy tổng tiền thực tế từ Order, không lấy từ frontend.
            $originalAmount = (float) (
                $order['total_amount'] ?? 0
            );

            $originalCurrency = strtoupper(
                $order['total_currency'] ?? ''
            );

            $conversion = $this->convertToVnd(
                $originalAmount,
                $originalCurrency
            );

            $totalVnd = (int) $conversion['converted_amount'];

            if ($totalVnd <= 0 || $totalVnd > 999999999999) {
                throw new RuntimeException(
                    'Tổng tiền VND vượt giới hạn lưu trữ.'
                );
            }

            // 9. Lưu dữ liệu hành trình và tỷ giá.
            $journeyData = [
                'NguonDuLieu' => 'Duffel',
                'OfferId' => $offerId,
                'OrderId' => $order['id'],
                'BookingReferenceDuffel' =>
                    $order['booking_reference'] ?? null,
                'GiaGoc' => $conversion['original_amount'],
                'TienTeGoc' => $originalCurrency,
                'TongTienVND' => $totalVnd,
                'TienTe' => 'VND',
                'TyGia' => $conversion['exchange_rate'],
                'NguonTyGia' => $conversion['rate_provider'],
                'ThoiGianCapNhatTyGia' => $conversion['rate_updated_at'],
                'TyGiaDuPhong' => $conversion['is_stale'],
                'SoLuongHanhKhach' => count($passengers),
                'DuLieuOffer' => $offer,
                'DuLieuOrder' => $order,
            ];

            // 10. Mã đặt chỗ nội bộ không vượt quá 10 ký tự.
            $bookingReference = $this->makeBookingReference($order);

            $bookingData = [
                'MaNguoiDung' => $user->MaNguoiDung,
                'MaDatCho' => $bookingReference,
                'NgayDat' => now(),
                'EmailLienHe' => $contact['EmailLienHe'],
                'SDTLienHe' => $phone,
                'TrangThai' => 'ChoThanhToan',
                'TongTien' => $totalVnd,
                'TienTe' => 'VND',
                'NguonDatVe' => 'Duffel',
                'MaOfferDuffel' => $offerId,
                'MaOrderDuffel' => $order['id'],
                'DuLieuHanhTrinh' => json_encode(
                    $journeyData,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
            ];

            // 11. Chia tiền chính xác đến 2 chữ số thập phân.
            $passengerCount = count($passengers);
            $totalCents = (int) round($totalVnd * 100);

            $baseFareCents = intdiv(
                $totalCents,
                $passengerCount
            );

            $remainingCents = $totalCents % $passengerCount;

            // 12. Lưu đơn và hành khách trong một transaction.
            $bookingId = DB::transaction(function () use (
                $bookingData,
                $passengers,
                $user,
                $baseFareCents,
                $remainingCents
            ) {
                $bookingId = DB::table('DatVe')->insertGetId(
                    $bookingData,
                    'MaDatVe'
                );

                foreach ($passengers as $index => $passenger) {
                    $passengerId = DB::table('HanhKhach')
                        ->where('CCCD', $passenger['CCCD'])
                        ->value('MaHanhKhach');

                    if (!$passengerId) {
                        $passengerId = DB::table('HanhKhach')
                            ->insertGetId([
                                'MaNguoiDung' => $user->MaNguoiDung,
                                'HoTen' => trim($passenger['HoTen']),
                                'CCCD' => $passenger['CCCD'],
                                'NgaySinh' => $passenger['NgaySinh'],
                                'GioiTinh' => $passenger['GioiTinh'],
                                'QuocTich' => $passenger['QuocTich']
                                    ?? 'Việt Nam',
                            ], 'MaHanhKhach');
                    }

                    $fareCents = $baseFareCents
                        + ($index < $remainingCents ? 1 : 0);

                    DB::table('ChiTietDatVe')->insert([
                        'MaDatVe' => $bookingId,
                        'MaHanhKhach' => $passengerId,
                        'MaChuyenBay' => null,
                        'MaGiaVe' => null,
                        'SoGhe' => null,
                        'GiaVe' => $fareCents / 100,
                    ]);
                }

                return $bookingId;
            });

            $booking = DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->first();

            return response()->json([
                'success' => true,
                'message' => 'Tạo đơn giữ chỗ thành công. Vui lòng tiếp tục thanh toán.',
                'data' => $booking,
                'currency_info' => [
                    'original_amount' => $conversion['original_amount'],
                    'original_currency' => $originalCurrency,
                    'converted_amount' => $totalVnd,
                    'currency' => 'VND',
                    'exchange_rate' => $conversion['exchange_rate'],
                    'rate_provider' => $conversion['rate_provider'],
                    'rate_updated_at' => $conversion['rate_updated_at'],
                    'is_stale' => $conversion['is_stale'],
                ],
            ], 201);

        } catch (Throwable $e) {
            Log::error('User booking creation failed', [
                'message' => $e->getMessage(),
                'offer_id' => $offerId,
                'user_id' => $user->MaNguoiDung,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Không thể hoàn tất tạo đơn đặt chỗ.',
            ], 500);
        }
    }

    /**
     * Lịch sử đặt vé của khách hàng.
     */
    public function bookings(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền truy cập chức năng này.',
            ], 403);
        }

        $bookings = DB::table('DatVe as dv')
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->select([
                'dv.MaDatVe',
                'dv.MaDatCho',
                'dv.MaNguoiDung',
                'dv.NgayDat',
                'dv.EmailLienHe',
                'dv.SDTLienHe',
                'dv.TrangThai',
                'dv.TongTien',
                'dv.TienTe',
                'dv.NguonDatVe',
                'dv.MaOfferDuffel',
                'dv.MaOrderDuffel',
            ])
            ->orderByDesc('dv.NgayDat')
            ->orderByDesc('dv.MaDatVe')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Lấy lịch sử đặt vé thành công.',
            'total' => $bookings->count(),
            'data' => $bookings,
        ]);
    }

    /**
     * Vé điện tử của khách hàng.
     */
    public function tickets(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền truy cập chức năng này.',
            ], 403);
        }

        $tickets = DB::table('VeDienTu as vdt')
            ->join(
                'ChiTietDatVe as ct',
                'vdt.MaChiTiet',
                '=',
                'ct.MaChiTiet'
            )
            ->join(
                'DatVe as dv',
                'ct.MaDatVe',
                '=',
                'dv.MaDatVe'
            )
            ->leftJoin(
                'HanhKhach as hk',
                'ct.MaHanhKhach',
                '=',
                'hk.MaHanhKhach'
            )
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->select([
                'vdt.MaVe',
                'vdt.MaChiTiet',
                'vdt.SoVe',
                'vdt.MaQR',
                'vdt.NgayPhatHanh',
                'vdt.TrangThai',
                'dv.MaDatCho',
                'hk.HoTen',
            ])
            ->orderByDesc('vdt.NgayPhatHanh')
            ->orderByDesc('vdt.MaVe')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Lấy danh sách vé điện tử thành công.',
            'total' => $tickets->count(),
            'data' => $tickets,
        ]);
    }
}
