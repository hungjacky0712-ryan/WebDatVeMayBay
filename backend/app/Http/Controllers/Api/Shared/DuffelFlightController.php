<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Controller;
use App\Services\CurrencyRateService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class DuffelFlightController extends Controller
{
    /**
     * Số Offer tối đa lấy về trong một lần tìm kiếm.
     */
    private const MAX_OFFERS_PER_SEARCH = 20;

    /**
     * Chuẩn hóa danh sách chặng bay.
     */
    private function formatSegments(array $segments): array
    {
        $details = [];

        foreach ($segments as $segment) {
            $marketingCarrier = $segment['marketing_carrier'] ?? [];
            $operatingCarrier = $segment['operating_carrier'] ?? [];

            $details[] = [
                'HangHangKhong' =>
                    $marketingCarrier['name']
                    ?? $operatingCarrier['name']
                    ?? 'Chưa cập nhật',

                'SoHieuChuyenBay' =>
                    $segment['marketing_carrier_flight_number']
                    ?? $segment['operating_carrier_flight_number']
                    ?? '',

                'SanBayDi' =>
                    $segment['origin']['iata_code'] ?? '',

                'TenSanBayDi' =>
                    $segment['origin']['name'] ?? '',

                'SanBayDen' =>
                    $segment['destination']['iata_code'] ?? '',

                'TenSanBayDen' =>
                    $segment['destination']['name'] ?? '',

                'GioKhoiHanh' =>
                    $segment['departing_at'] ?? null,

                'GioDen' =>
                    $segment['arriving_at'] ?? null,
            ];
        }

        return $details;
    }

    /**
     * Chuẩn hóa một chiều bay.
     */
    private function formatSlice(array $slice): ?array
    {
        $segments = $slice['segments'] ?? [];

        if (empty($segments)) {
            return null;
        }

        $firstSegment = $segments[0];
        $lastSegment = $segments[count($segments) - 1];
        $totalSegments = count($segments);

        $marketingCarrier = $firstSegment['marketing_carrier'] ?? [];
        $operatingCarrier = $firstSegment['operating_carrier'] ?? [];

        return [
            'GioKhoiHanh' =>
                $firstSegment['departing_at'] ?? null,

            'GioDen' =>
                $lastSegment['arriving_at'] ?? null,

            'IATADi' =>
                $firstSegment['origin']['iata_code'] ?? '',

            'TenSanBayDi' =>
                $firstSegment['origin']['name'] ?? '',

            'IATADen' =>
                $lastSegment['destination']['iata_code'] ?? '',

            'TenSanBayDen' =>
                $lastSegment['destination']['name'] ?? '',

            'SoChang' => $totalSegments,

            'SoDiemDung' => max(0, $totalSegments - 1),

            'CacChangBay' => $this->formatSegments($segments),

            'HanhTrinh' => $segments,

            'TenHang' =>
                $marketingCarrier['name']
                ?? $operatingCarrier['name']
                ?? 'Chưa cập nhật',

            'SoHieuChuyenBay' =>
                $firstSegment['marketing_carrier_flight_number']
                ?? $firstSegment['operating_carrier_flight_number']
                ?? '',
        ];
    }

    /**
     * Quy đổi giá Offer về VND.
     * Không cộng phụ thu.
     */
    private function convertOfferPrice(
        float $amount,
        string $currency
    ): array {
        $currency = strtoupper(trim($currency));

        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('Giá Offer Duffel không hợp lệ.');
        }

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

        // Không giả mạo đồng tiền chưa hỗ trợ thành VND.
        return [
            'original_amount' => round($amount, 2),
            'original_currency' => $currency,
            'converted_amount' => round($amount, 2),
            'currency' => $currency,
            'exchange_rate' => null,
            'rate_provider' => null,
            'rate_updated_at' => null,
            'is_stale' => false,
        ];
    }

    /**
     * Tìm kiếm tối đa 20 Offer Duffel trong một lần.
     *
     * Nếu frontend gửi passenger_ages, mỗi hành khách được gửi sang Duffel
     * bằng age thay vì type=adult. Đây là cách Duffel khuyến nghị để tránh
     * sai lệch loại hành khách giữa lúc tìm kiếm và lúc tạo Order.
     * Nếu passenger_ages không được gửi, vẫn giữ tương thích với các caller cũ.
     */
    public function search(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'from' => 'required|string|size:3',
            'to' => 'required|string|size:3|different:from',
            'departure' => 'required|date_format:Y-m-d|after_or_equal:today',
            'return_date' => 'nullable|date_format:Y-m-d|after:departure',
            'passengers' => 'nullable|integer|min:1|max:9',
            'passenger_ages' => 'sometimes|array|min:1|max:9',
            'passenger_ages.*' => 'required|integer|min:18|max:120',
            'cabin_class' => 'nullable|in:economy,premium_economy,business,first',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Dữ liệu tìm kiếm không hợp lệ.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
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

            $from = strtoupper($request->input('from'));
            $to = strtoupper($request->input('to'));
            $returnDate = $request->input('return_date');
            $isRoundTrip = !empty($returnDate);
            $passengerCount = (int) $request->input('passengers', 1);
            $cabinClass = $request->input('cabin_class', 'economy');
            $passengerAges = $request->input('passenger_ages');

            if (
                is_array($passengerAges) &&
                count($passengerAges) !== $passengerCount
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Số tuổi hành khách không khớp với số lượng hành khách.',
                ], 422);
            }

            // 1. Tạo hành trình.
            $slices = [
                [
                    'origin' => $from,
                    'destination' => $to,
                    'departure_date' => $request->input('departure'),
                ],
            ];

            if ($isRoundTrip) {
                $slices[] = [
                    'origin' => $to,
                    'destination' => $from,
                    'departure_date' => $returnDate,
                ];
            }

            // 2. Tạo passenger payload.
            // Duffel chỉ cho phép age hoặc type, không gửi đồng thời cả hai.
            if (is_array($passengerAges)) {
                $duffelPassengers = array_map(
                    static fn ($age) => ['age' => (int) $age],
                    $passengerAges
                );
            } else {
                // Tương thích với các client cũ chưa gửi ngày sinh.
                $duffelPassengers = array_fill(
                    0,
                    $passengerCount,
                    ['type' => 'adult']
                );
            }

            // 3. Payload Duffel.
            $payload = [
                'data' => [
                    'slices' => $slices,
                    'passengers' => $duffelPassengers,
                    'cabin_class' => $cabinClass,
                    'max_connections' => 1,
                ],
            ];

            // 4. Tạo Offer Request nhưng không nhận toàn bộ Offer trong response.
            // Danh sách Offer sẽ được lấy riêng bằng API phân trang, giới hạn 20.
            $offerRequestResponse = Http::withToken($token)
                ->withHeaders([
                    'Duffel-Version' => 'v2',
                    'Accept' => 'application/json',
                ])
                ->connectTimeout(10)
                ->timeout(60)
                ->post(
                    $baseUrl . '/air/offer_requests?return_offers=false',
                    $payload
                );

            if (!$offerRequestResponse->successful()) {
                Log::warning('Duffel offer request failed', [
                    'status' => $offerRequestResponse->status(),
                    'response' => $offerRequestResponse->json(),
                    'from' => $from,
                    'to' => $to,
                    'departure' => $request->input('departure'),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không thể tạo yêu cầu tìm chuyến bay.',
                    'status' => $offerRequestResponse->status(),
                    'error' => $offerRequestResponse->json(),
                ], 502);
            }

            $offerRequestData = $offerRequestResponse->json('data') ?? [];
            $offerRequestId = $offerRequestData['id'] ?? null;
            $isTestMode = ($offerRequestData['live_mode'] ?? null) === false;

            if (!$offerRequestId) {
                Log::warning('Duffel offer request missing ID', [
                    'response' => $offerRequestResponse->json(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không trả về mã yêu cầu tìm kiếm hợp lệ.',
                ], 502);
            }

            // 5. Lấy đúng trang đầu gồm tối đa 20 Offer, sắp xếp giá tăng dần.
            // Không gửi cursor after nên không tải các trang tiếp theo.
            $offersResponse = Http::withToken($token)
                ->withHeaders([
                    'Duffel-Version' => 'v2',
                    'Accept' => 'application/json',
                ])
                ->connectTimeout(10)
                ->timeout(60)
                ->get($baseUrl . '/air/offers', [
                    'offer_request_id' => $offerRequestId,
                    'limit' => self::MAX_OFFERS_PER_SEARCH,
                    'sort' => 'total_amount',
                    'max_connections' => 1,
                ]);

            if (!$offersResponse->successful()) {
                Log::warning('Duffel list offers failed', [
                    'status' => $offersResponse->status(),
                    'offer_request_id' => $offerRequestId,
                    'response' => $offersResponse->json(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không thể lấy danh sách chuyến bay.',
                    'status' => $offersResponse->status(),
                    'error' => $offersResponse->json(),
                ], 502);
            }

            $offers = $offersResponse->json('data') ?? [];
            $hasMoreOffers = !empty($offersResponse->json('meta.after'));
            $flights = [];

            $skipped = [
                'expired' => 0,
                'partial' => 0,
                'invalid' => 0,
            ];

            // 6. Xử lý các Offer trong trang đầu (tối đa 20).
            // Không lọc theo hãng ZZ và không loại Offer chỉ vì không hỗ trợ HOLD.
            foreach ($offers as $offer) {
                // Không nhận Offer đã hết hạn.
                $expiresAt = data_get($offer, 'expires_at');
                $expiryTimestamp = $expiresAt ? strtotime($expiresAt) : false;

                if (!$expiryTimestamp || $expiryTimestamp <= time()) {
                    $skipped['expired']++;
                    continue;
                }

                // Partial Offer chưa thể đặt trực tiếp.
                if (data_get($offer, 'partial', false) === true) {
                    $skipped['partial']++;
                    continue;
                }

                $offerSlices = $offer['slices'] ?? [];

                if (empty($offerSlices)) {
                    $skipped['invalid']++;
                    continue;
                }

                if ($isRoundTrip && count($offerSlices) < 2) {
                    $skipped['invalid']++;
                    continue;
                }

                $outbound = $this->formatSlice($offerSlices[0]);

                if (!$outbound) {
                    $skipped['invalid']++;
                    continue;
                }

                $returnDetails = null;

                if ($isRoundTrip) {
                    $returnDetails = $this->formatSlice($offerSlices[1]);

                    if (!$returnDetails) {
                        $skipped['invalid']++;
                        continue;
                    }
                }

                $offerId = $offer['id'] ?? null;

                if (!$offerId) {
                    $skipped['invalid']++;
                    continue;
                }

                $originalAmount = (float) ($offer['total_amount'] ?? 0);
                $originalCurrency = strtoupper($offer['total_currency'] ?? '');

                if ($originalCurrency === '') {
                    $skipped['invalid']++;
                    continue;
                }

                // 7. Quy đổi giá đúng một lần.
                $conversion = $this->convertOfferPrice(
                    $originalAmount,
                    $originalCurrency
                );

                $displayAmount = $conversion['converted_amount'];
                $displayCurrency = $conversion['currency'];

                $fareName = match ($cabinClass) {
                    'economy' => 'Phổ thông',
                    'premium_economy' => 'Phổ thông đặc biệt',
                    'business' => 'Thương gia',
                    'first' => 'Hạng nhất',
                    default => 'Chưa xác định',
                };

                // Cho frontend biết Offer hỗ trợ HOLD hay yêu cầu thanh toán ngay.
                $requiresInstantPayment = data_get(
                    $offer,
                    'payment_requirements.requires_instant_payment'
                );

                // 8. Dữ liệu trả về cho frontend.
                $flight = [
                    'MaChuyenBay' => $offerId,
                    'offer_id' => $offerId,
                    'CabinClass' => $cabinClass,

                    'TenHang' => $outbound['TenHang'],
                    'SoHieuChuyenBay' => $outbound['SoHieuChuyenBay'],

                    // Phân biệt khả năng thanh toán của Offer.
                    'requires_instant_payment' => $requiresInstantPayment,
                    'can_hold' => $requiresInstantPayment === false,

                    // Chiều đi.
                    'GioKhoiHanh' => $outbound['GioKhoiHanh'],
                    'GioDen' => $outbound['GioDen'],
                    'IATADi' => $outbound['IATADi'],
                    'IATADen' => $outbound['IATADen'],
                    'TenSanBayDi' => $outbound['TenSanBayDi'],
                    'TenSanBayDen' => $outbound['TenSanBayDen'],
                    'SoChang' => $outbound['SoChang'],
                    'SoDiemDung' => $outbound['SoDiemDung'],
                    'CacChangBay' => $outbound['CacChangBay'],

                    // Chiều về.
                    'ChieuVe' => $returnDetails,

                    // Hành trình.
                    'LoaiHanhTrinh' => $isRoundTrip ? 'round_trip' : 'one_way',
                    'TrangThai' => 'Scheduled',
                    'HanhTrinh' => $offerSlices,

                    // Giá gốc.
                    'GiaGoc' => $conversion['original_amount'],
                    'TienTeGoc' => $originalCurrency,

                    // Giá hiển thị.
                    'TienTe' => $displayCurrency,
                    'TongGia' => $displayAmount,
                    'TyGia' => $conversion['exchange_rate'],
                    'NguonTyGia' => $conversion['rate_provider'],
                    'ThoiGianCapNhatTyGia' => $conversion['rate_updated_at'],
                    'TyGiaDuPhong' => $conversion['is_stale'],

                    // Hạng vé.
                    'GiaVe' => [
                        [
                            'MaGiaVe' => $offerId,
                            'TenHangVe' => $fareName,
                            'GiaVe' => $displayAmount,
                            'TienTe' => $displayCurrency,
                            'GiaGoc' => $conversion['original_amount'],
                            'TienTeGoc' => $originalCurrency,
                            'HanhLyKg' => null,
                            'SoGheConTrong' => null,
                        ],
                    ],

                    // Giữ nguyên Offer để đặt vé.
                    'OfferGoc' => $offer,
                ];

                $flights[] = $flight;
            }

            // 9. Log.
            Log::info('Duffel flight search completed', [
                'from' => $from,
                'to' => $to,
                'departure' => $request->input('departure'),
                'return_date' => $returnDate,
                'is_round_trip' => $isRoundTrip,
                'cabin_class' => $cabinClass,
                'passenger_count' => $passengerCount,
                'passenger_age_mode' => is_array($passengerAges) ? 'age' : 'adult_type',
                'offer_request_id' => $offerRequestId,
                'offer_limit' => self::MAX_OFFERS_PER_SEARCH,
                'offer_count' => count($offers),
                'flight_count' => count($flights),
                'has_more_offers' => $hasMoreOffers,
                'test_mode' => $isTestMode,
                'skipped' => $skipped,
            ]);

            // 10. Trả kết quả.
            return response()->json([
                'success' => true,
                'message' => 'Tìm chuyến bay thành công.',
                'total' => count($flights),
                'limit' => self::MAX_OFFERS_PER_SEARCH,
                'has_more' => $hasMoreOffers,
                'trip_type' => $isRoundTrip ? 'round_trip' : 'one_way',
                'cabin_class' => $cabinClass,
                'passengers' => $passengerCount,
                'data' => $flights,
            ]);
        } catch (Throwable $e) {
            Log::error('Duffel search exception', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Lỗi kết nối hoặc xử lý dữ liệu Duffel API.',
            ], 500);
        }
    }
}
