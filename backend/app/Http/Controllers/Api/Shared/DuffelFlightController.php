<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Controller;
use App\Services\CurrencyRateService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class DuffelFlightController extends Controller
{
    private const MAX_OFFERS_PER_SEARCH = 20;

    private function formatSegments(array $segments): array
    {
        $details = [];

        foreach ($segments as $segment) {
            $marketing = $segment['marketing_carrier'] ?? [];
            $operating = $segment['operating_carrier'] ?? [];

            $details[] = [
                'HangHangKhong' => $marketing['name'] ?? $operating['name'] ?? 'Chưa cập nhật',
                'SoHieuChuyenBay' => $segment['marketing_carrier_flight_number'] ?? $segment['operating_carrier_flight_number'] ?? '',
                'SanBayDi' => $segment['origin']['iata_code'] ?? '',
                'TenSanBayDi' => $segment['origin']['name'] ?? '',
                'SanBayDen' => $segment['destination']['iata_code'] ?? '',
                'TenSanBayDen' => $segment['destination']['name'] ?? '',
                'GioKhoiHanh' => $segment['departing_at'] ?? null,
                'GioDen' => $segment['arriving_at'] ?? null,
            ];
        }

        return $details;
    }

    private function formatSlice(array $slice): ?array
    {
        $segments = $slice['segments'] ?? [];

        if (!$segments) {
            return null;
        }

        $first = $segments[0];
        $last = $segments[count($segments) - 1];
        $marketing = $first['marketing_carrier'] ?? [];
        $operating = $first['operating_carrier'] ?? [];

        return [
            'GioKhoiHanh' => $first['departing_at'] ?? null,
            'GioDen' => $last['arriving_at'] ?? null,
            'IATADi' => $first['origin']['iata_code'] ?? '',
            'TenSanBayDi' => $first['origin']['name'] ?? '',
            'IATADen' => $last['destination']['iata_code'] ?? '',
            'TenSanBayDen' => $last['destination']['name'] ?? '',
            'SoChang' => count($segments),
            'SoDiemDung' => max(0, count($segments) - 1),
            'CacChangBay' => $this->formatSegments($segments),
            'HanhTrinh' => $segments,
            'TenHang' => $marketing['name'] ?? $operating['name'] ?? 'Chưa cập nhật',
            'SoHieuChuyenBay' => $first['marketing_carrier_flight_number'] ?? $first['operating_carrier_flight_number'] ?? '',
        ];
    }

    private function convertOfferPrice(float $amount, string $currency): array
    {
        $currency = strtoupper(trim($currency));

        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('Giá Offer Duffel không hợp lệ.');
        }

        if ($currency === 'GBP') {
            return app(CurrencyRateService::class)->convertGbpToVnd($amount);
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

    private function getSnapshotSigningKey(): ?string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            return null;
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            return ($decoded === false || $decoded === '') ? null : $decoded;
        }

        return $key;
    }

    /**
     * Snapshot token được ký tại thời điểm tìm kiếm.
     * Hạn token là 15 phút độc lập với expires_at của Offer:
     * Offer có thể hết hạn trong khi snapshot vẫn còn hạn để tạo yêu cầu nội bộ.
     * Snapshot không xác nhận chỗ, giá hiện tại hoặc việc giữ chỗ với hãng.
     */
    private function createSnapshotToken(array $offer, array $flight, int $passengerCount): ?string
    {
        try {
            $key = $this->getSnapshotSigningKey();
            $offerId = $offer['id'] ?? null;
            $offerExpiry = $offer['expires_at'] ?? null;

            if (!$key || !$offerId || !$offerExpiry || $passengerCount < 1 || $passengerCount > 9) {
                return null;
            }

            $now = now();
            $offerExpiresAt = Carbon::parse($offerExpiry);

            $payload = [
                'version' => 1,
                'type' => 'DVMB_INTERNAL_FLIGHT_SNAPSHOT',
                'offer_id' => (string) $offerId,
                'issued_at' => $now->timestamp,
                'offer_expires_at' => $offerExpiresAt->timestamp,
                'snapshot_expires_at' => $now->copy()->addMinutes(60)->timestamp,
                'passenger_count' => $passengerCount,
                'GiaGoc' => $flight['GiaGoc'] ?? null,
                'TienTeGoc' => $flight['TienTeGoc'] ?? null,
                'TongGia' => $flight['TongGia'] ?? null,
                'TienTe' => $flight['TienTe'] ?? null,
                'TyGia' => $flight['TyGia'] ?? null,
                'NguonTyGia' => $flight['NguonTyGia'] ?? null,
                'ThoiGianCapNhatTyGia' => $flight['ThoiGianCapNhatTyGia'] ?? null,
                'TyGiaDuPhong' => $flight['TyGiaDuPhong'] ?? false,
                'CabinClass' => $flight['CabinClass'] ?? null,
                'TenHang' => $flight['TenHang'] ?? null,
                'SoHieuChuyenBay' => $flight['SoHieuChuyenBay'] ?? null,
                'GioKhoiHanh' => $flight['GioKhoiHanh'] ?? null,
                'GioDen' => $flight['GioDen'] ?? null,
                'IATADi' => $flight['IATADi'] ?? null,
                'IATADen' => $flight['IATADen'] ?? null,
                'TenSanBayDi' => $flight['TenSanBayDi'] ?? null,
                'TenSanBayDen' => $flight['TenSanBayDen'] ?? null,
                'LoaiHanhTrinh' => $flight['LoaiHanhTrinh'] ?? null,
                'HanhTrinh' => $flight['HanhTrinh'] ?? [],
                'CacChangBay' => $flight['CacChangBay'] ?? [],
                'ChieuVe' => $flight['ChieuVe'] ?? null,
            ];

            if (
                $payload['TienTe'] !== 'VND' ||
                !is_numeric($payload['TongGia']) ||
                (float) $payload['TongGia'] <= 0 ||
                empty($payload['HanhTrinh'])
            ) {
                return null;
            }

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return null;
            }

            $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
            $signature = hash_hmac('sha256', $encoded, $key);

            return $encoded . '.' . $signature;
        } catch (Throwable $e) {
            Log::warning('Không thể tạo snapshot token Duffel', ['message' => $e->getMessage()]);
            return null;
        }
    }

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
            $baseUrl = rtrim(config('services.duffel.base_url') ?? '', '/');

            if (!$token || !$baseUrl) {
                return response()->json(['success' => false, 'message' => 'Chưa cấu hình Duffel API.'], 500);
            }

            $from = strtoupper($request->input('from'));
            $to = strtoupper($request->input('to'));
            $returnDate = $request->input('return_date');
            $isRoundTrip = !empty($returnDate);
            $passengerCount = (int) $request->input('passengers', 1);
            $cabinClass = $request->input('cabin_class', 'economy');
            $passengerAges = $request->input('passenger_ages');

            if (is_array($passengerAges) && count($passengerAges) !== $passengerCount) {
                return response()->json([
                    'success' => false,
                    'message' => 'Số tuổi hành khách không khớp với số lượng hành khách.',
                ], 422);
            }

            $slices = [[
                'origin' => $from,
                'destination' => $to,
                'departure_date' => $request->input('departure'),
            ]];

            if ($isRoundTrip) {
                $slices[] = [
                    'origin' => $to,
                    'destination' => $from,
                    'departure_date' => $returnDate,
                ];
            }

            $duffelPassengers = is_array($passengerAges)
                ? array_map(static fn ($age) => ['age' => (int) $age], $passengerAges)
                : array_fill(0, $passengerCount, ['type' => 'adult']);

            $payload = ['data' => [
                'slices' => $slices,
                'passengers' => $duffelPassengers,
                'cabin_class' => $cabinClass,
                'max_connections' => 1,
            ]];

            $headers = ['Duffel-Version' => 'v2', 'Accept' => 'application/json'];

            // Lấy Offers ngay trong phản hồi Offer Request để giảm một lượt gọi API.
            // Ít thời gian chờ hơn đồng nghĩa giảm nguy cơ Offer cũ trước khi khách chọn.
            $offerRequestResponse = Http::withToken($token)
                ->withHeaders($headers)->connectTimeout(10)->timeout(60)
                ->post($baseUrl . '/air/offer_requests?return_offers=true', $payload);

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

            if (!$offerRequestId) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không trả về mã yêu cầu tìm kiếm hợp lệ.',
                ], 502);
            }

            // Duffel trả data.offers khi return_offers=true.
            // Chỉ gọi GET /air/offers làm phương án tương thích nếu phản hồi không có mảng offers.
            $offers = $offerRequestResponse->json('data.offers');
            $hasMoreOffers = !empty($offerRequestResponse->json('meta.after'));

            if (!is_array($offers)) {
                $offersResponse = Http::withToken($token)
                    ->withHeaders($headers)->connectTimeout(10)->timeout(60)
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
            }

            if (!is_array($offers)) {
                $offers = [];
            }

            $offers = array_slice($offers, 0, self::MAX_OFFERS_PER_SEARCH);

            $flights = [];
            $skipped = ['expired' => 0, 'partial' => 0, 'invalid' => 0];

            foreach ($offers as $offer) {
                $expiresAt = $offer['expires_at'] ?? null;
                $expiryTimestamp = $expiresAt ? strtotime($expiresAt) : false;

                if (!$expiryTimestamp || $expiryTimestamp <= time()) {
                    $skipped['expired']++;
                    continue;
                }

                if (($offer['partial'] ?? false) === true) {
                    $skipped['partial']++;
                    continue;
                }

                $offerSlices = $offer['slices'] ?? [];
                if (!$offerSlices || ($isRoundTrip && count($offerSlices) < 2)) {
                    $skipped['invalid']++;
                    continue;
                }

                $outbound = $this->formatSlice($offerSlices[0]);
                $returnDetails = $isRoundTrip ? $this->formatSlice($offerSlices[1]) : null;

                if (!$outbound || ($isRoundTrip && !$returnDetails) || empty($offer['id'])) {
                    $skipped['invalid']++;
                    continue;
                }

                $originalAmount = (float) ($offer['total_amount'] ?? 0);
                $originalCurrency = strtoupper($offer['total_currency'] ?? '');

                if ($originalCurrency === '') {
                    $skipped['invalid']++;
                    continue;
                }

                $conversion = $this->convertOfferPrice($originalAmount, $originalCurrency);
                $fareName = match ($cabinClass) {
                    'economy' => 'Phổ thông',
                    'premium_economy' => 'Phổ thông đặc biệt',
                    'business' => 'Thương gia',
                    'first' => 'Hạng nhất',
                    default => 'Chưa xác định',
                };

                $requiresInstantPayment = data_get($offer, 'payment_requirements.requires_instant_payment');

                $flight = [
                    'MaChuyenBay' => $offer['id'],
                    'offer_id' => $offer['id'],
                    'CabinClass' => $cabinClass,
                    'TenHang' => $outbound['TenHang'],
                    'SoHieuChuyenBay' => $outbound['SoHieuChuyenBay'],
                    'requires_instant_payment' => $requiresInstantPayment,
                    'can_hold' => $requiresInstantPayment === false,
                    'GioKhoiHanh' => $outbound['GioKhoiHanh'],
                    'GioDen' => $outbound['GioDen'],
                    'IATADi' => $outbound['IATADi'],
                    'IATADen' => $outbound['IATADen'],
                    'TenSanBayDi' => $outbound['TenSanBayDi'],
                    'TenSanBayDen' => $outbound['TenSanBayDen'],
                    'SoChang' => $outbound['SoChang'],
                    'SoDiemDung' => $outbound['SoDiemDung'],
                    'CacChangBay' => $outbound['CacChangBay'],
                    'ChieuVe' => $returnDetails,
                    'LoaiHanhTrinh' => $isRoundTrip ? 'round_trip' : 'one_way',
                    'TrangThai' => 'Scheduled',
                    'HanhTrinh' => $offerSlices,
                    'GiaGoc' => $conversion['original_amount'],
                    'TienTeGoc' => $originalCurrency,
                    'TienTe' => $conversion['currency'],
                    'TongGia' => $conversion['converted_amount'],
                    'TyGia' => $conversion['exchange_rate'],
                    'NguonTyGia' => $conversion['rate_provider'],
                    'ThoiGianCapNhatTyGia' => $conversion['rate_updated_at'],
                    'TyGiaDuPhong' => $conversion['is_stale'],
                    'GiaVe' => [[
                        'MaGiaVe' => $offer['id'],
                        'TenHangVe' => $fareName,
                        'GiaVe' => $conversion['converted_amount'],
                        'TienTe' => $conversion['currency'],
                        'GiaGoc' => $conversion['original_amount'],
                        'TienTeGoc' => $originalCurrency,
                        'HanhLyKg' => null,
                        'SoGheConTrong' => null,
                    ]],
                    'OfferGoc' => $offer,
                ];

                $flight['snapshot_token'] = $this->createSnapshotToken($offer, $flight, $passengerCount);
                $flights[] = $flight;
            }

            Log::info('Duffel flight search completed', [
                'from' => $from,
                'to' => $to,
                'departure' => $request->input('departure'),
                'return_date' => $returnDate,
                'cabin_class' => $cabinClass,
                'passenger_count' => $passengerCount,
                'offer_request_id' => $offerRequestId,
                'offer_count' => count($offers),
                'flight_count' => count($flights),
                'snapshot_token_count' => count(array_filter(array_column($flights, 'snapshot_token'))),
                'has_more_offers' => $hasMoreOffers,
                'test_mode' => ($offerRequestData['live_mode'] ?? null) === false,
                'skipped' => $skipped,
            ]);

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
