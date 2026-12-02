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

        $marketingCarrier =
            $firstSegment['marketing_carrier'] ?? [];

        $operatingCarrier =
            $firstSegment['operating_carrier'] ?? [];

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
     * Tìm kiếm chuyến bay Duffel.
     */
    public function search(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'from' => 'required|string|size:3',
            'to' => 'required|string|size:3|different:from',
            'departure' => 'required|date_format:Y-m-d|after_or_equal:today',
            'return_date' => 'nullable|date_format:Y-m-d|after:departure',
            'passengers' => 'nullable|integer|min:1|max:9',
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

            // 2. Payload Duffel.
            $payload = [
                'data' => [
                    'slices' => $slices,

                    'passengers' => array_fill(
                        0,
                        $passengerCount,
                        ['type' => 'adult']
                    ),

                    'cabin_class' => $cabinClass,
                    'max_connections' => 1,
                ],
            ];

            // 3. Gọi Duffel.
            $response = Http::withToken($token)
                ->withHeaders([
                    'Duffel-Version' => 'v2',
                    'Accept' => 'application/json',
                ])
                ->connectTimeout(10)
                ->timeout(60)
                ->post(
                    $baseUrl . '/air/offer_requests?return_offers=true',
                    $payload
                );

            if (!$response->successful()) {
                Log::warning('Duffel API error', [
                    'status' => $response->status(),
                    'response' => $response->json(),
                    'payload' => $payload,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không thể tìm chuyến bay.',
                    'status' => $response->status(),
                    'error' => $response->json(),
                ], 502);
            }

            $offers = $response->json('data.offers') ?? [];

            $flights = [];

            // 4. Xử lý từng Offer.
            foreach ($offers as $offer) {
                $offerSlices = $offer['slices'] ?? [];

                if (empty($offerSlices)) {
                    continue;
                }

                if ($isRoundTrip && count($offerSlices) < 2) {
                    continue;
                }

                $outbound = $this->formatSlice($offerSlices[0]);

                if (!$outbound) {
                    continue;
                }

                $returnDetails = null;

                if ($isRoundTrip) {
                    $returnDetails = $this->formatSlice(
                        $offerSlices[1]
                    );

                    if (!$returnDetails) {
                        continue;
                    }
                }

                $offerId = $offer['id'] ?? null;

                if (!$offerId) {
                    continue;
                }

                $originalAmount = (float) (
                    $offer['total_amount'] ?? 0
                );

                $originalCurrency = strtoupper(
                    $offer['total_currency'] ?? ''
                );

                if ($originalCurrency === '') {
                    continue;
                }

                // 5. Quy đổi giá đúng một lần.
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

                // 6. Dữ liệu trả về cho frontend.
                $flight = [
                    'MaChuyenBay' => $offerId,

                    'offer_id' => $offerId,

                    'CabinClass' => $cabinClass,

                    'TenHang' => $outbound['TenHang'],

                    'SoHieuChuyenBay' =>
                        $outbound['SoHieuChuyenBay'],

                    // Chiều đi.
                    'GioKhoiHanh' =>
                        $outbound['GioKhoiHanh'],

                    'GioDen' =>
                        $outbound['GioDen'],

                    'IATADi' => $outbound['IATADi'],

                    'IATADen' => $outbound['IATADen'],

                    'TenSanBayDi' =>
                        $outbound['TenSanBayDi'],

                    'TenSanBayDen' =>
                        $outbound['TenSanBayDen'],

                    'SoChang' => $outbound['SoChang'],

                    'SoDiemDung' => $outbound['SoDiemDung'],

                    'CacChangBay' =>
                        $outbound['CacChangBay'],

                    // Chiều về.
                    'ChieuVe' => $returnDetails,

                    // Hành trình.
                    'LoaiHanhTrinh' =>
                        $isRoundTrip ? 'round_trip' : 'one_way',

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

                    'ThoiGianCapNhatTyGia' =>
                        $conversion['rate_updated_at'],

                    'TyGiaDuPhong' =>
                        $conversion['is_stale'],

                    // Hạng vé.
                    'GiaVe' => [
                        [
                            'MaGiaVe' => $offerId,

                            'TenHangVe' => $fareName,

                            'GiaVe' => $displayAmount,

                            'TienTe' => $displayCurrency,

                            'GiaGoc' =>
                                $conversion['original_amount'],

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

            // 7. Log.
            Log::info('Duffel flight search completed', [
                'from' => $from,
                'to' => $to,
                'departure' => $request->input('departure'),
                'return_date' => $returnDate,
                'is_round_trip' => $isRoundTrip,
                'cabin_class' => $cabinClass,
                'passenger_count' => $passengerCount,
                'offer_count' => count($offers),
                'flight_count' => count($flights),
            ]);

            // 8. Trả kết quả.
            return response()->json([
                'success' => true,
                'message' => 'Tìm chuyến bay thành công.',
                'total' => count($flights),
                'trip_type' =>
                    $isRoundTrip ? 'round_trip' : 'one_way',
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
