<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Services\CurrencyRateService;
use Carbon\Carbon;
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
    private function normalizeName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    private function isValidPassengerName(string $name): bool
    {
        $name = $this->normalizeName($name);

        return $name !== ''
            && mb_strlen($name, 'UTF-8') <= 20
            && preg_match("/^[\\p{L}\\p{M}]+(?:[ '\\-][\\p{L}\\p{M}]+)*$/u", $name) === 1;
    }

    /**
     * Tạo tên Latin phía máy chủ. Frontend chỉ hiển thị bản xem trước;
     * backend tự chuyển đổi lại, không tin giá trị tên chuyển đổi từ client.
     */
    private function toDuffelName(string $name): string
    {
        $ascii = Str::ascii($this->normalizeName($name));
        $ascii = strtoupper($ascii);
        $ascii = preg_replace("/[^A-Z0-9\\s'-]/", " ", $ascii) ?? '';
        return trim(preg_replace('/\\s+/', ' ', $ascii) ?? '');
    }

    private function isValidDuffelName(string $name): bool
    {
        return $name !== ''
            && mb_strlen($name, 'UTF-8') <= 20
            && preg_match("/^[A-Z0-9]+(?:[ '\\-][A-Z0-9]+)*$/", $name) === 1;
    }

    private function normalizePhone(string $phone): ?string
    {
        $phone = preg_replace('/[\\s().-]/', '', trim($phone)) ?? '';

        if (str_starts_with($phone, '0')) {
            $phone = '+84' . substr($phone, 1);
        } elseif (str_starts_with($phone, '84')) {
            $phone = '+' . $phone;
        } elseif (!str_starts_with($phone, '+')) {
            $phone = '+' . $phone;
        }

        return preg_match('/^\\+[1-9][0-9]{7,14}$/', $phone) ? $phone : null;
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
     * Token được DuffelFlightController ký bằng HMAC-SHA256.
     * Snapshot chỉ chứng minh giá/tiêu chí đã hiển thị trước đó;
     * không được dùng thay cho GET Offer mới từ Duffel.
     */
    private function verifySnapshotToken(string $token, string $offerId): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signature] = $parts;
        $key = $this->getSnapshotSigningKey();

        if (!$key || $encoded === '' || $signature === '') {
            return null;
        }

        $expected = hash_hmac('sha256', $encoded, $key);
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        $base64 = strtr($encoded, '-_', '+/');
        $padding = strlen($base64) % 4;
        if ($padding !== 0) {
            $base64 .= str_repeat('=', 4 - $padding);
        }

        $json = base64_decode($base64, true);
        if ($json === false) {
            return null;
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            return null;
        }

        if (
            !is_array($payload) ||
            ($payload['type'] ?? null) !== 'DVMB_INTERNAL_FLIGHT_SNAPSHOT' ||
            (string) ($payload['offer_id'] ?? '') !== $offerId ||
            (int) ($payload['version'] ?? 0) !== 1
        ) {
            return null;
        }

        return $payload;
    }

    private function convertToVnd(float $amount, string $currency): array
    {
        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('Tổng tiền Duffel không hợp lệ.');
        }

        $currency = strtoupper(trim($currency));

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

        throw new RuntimeException('Đồng tiền ' . $currency . ' chưa được hỗ trợ.');
    }

    private function makeBookingReference(): string
    {
        return strtoupper(Str::random(10));
    }

    private function saveBooking(
        object $user,
        array $contact,
        array $passengers,
        string $offerId,
        int $totalVnd,
        array $journeyData
    ): object {
        $passengerCount = count($passengers);

        $bookingData = [
            'MaNguoiDung' => $user->MaNguoiDung,
            'MaDatCho' => $this->makeBookingReference(),
            'NgayDat' => now(),
            'EmailLienHe' => $contact['EmailLienHe'],
            'SDTLienHe' => $contact['SDTLienHe'],
            'TrangThai' => 'ChoThanhToan',
            'TongTien' => $totalVnd,
            'TienTe' => 'VND',
            'NguonDatVe' => 'DVMB_NOI_BO',
            'MaOfferDuffel' => $offerId,
            'MaOrderDuffel' => null,
            'DuLieuHanhTrinh' => json_encode(
                $journeyData,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
        ];

        $totalCents = $totalVnd * 100;
        $baseFareCents = intdiv($totalCents, $passengerCount);
        $remainingCents = $totalCents % $passengerCount;

        $bookingId = DB::transaction(function () use (
            $bookingData,
            $passengers,
            $user,
            $baseFareCents,
            $remainingCents
        ) {
            $id = DB::table('DatVe')->insertGetId($bookingData, 'MaDatVe');

            foreach ($passengers as $index => $passenger) {
                $passengerId = DB::table('HanhKhach')
                    ->where('MaNguoiDung', $user->MaNguoiDung)
                    ->where('CCCD', $passenger['CCCD'])
                    ->value('MaHanhKhach');

                if (!$passengerId) {
                    $passengerId = DB::table('HanhKhach')->insertGetId([
                        'MaNguoiDung' => $user->MaNguoiDung,
                        'HoTen' => $passenger['HoTen'],
                        'CCCD' => $passenger['CCCD'],
                        'NgaySinh' => $passenger['NgaySinh'],
                        'GioiTinh' => $passenger['GioiTinh'],
                        'QuocTich' => $passenger['QuocTich'],
                    ], 'MaHanhKhach');
                } else {
                    DB::table('HanhKhach')
                        ->where('MaHanhKhach', $passengerId)
                        ->update([
                            'HoTen' => $passenger['HoTen'],
                            'NgaySinh' => $passenger['NgaySinh'],
                            'GioiTinh' => $passenger['GioiTinh'],
                            'QuocTich' => $passenger['QuocTich'],
                        ]);
                }

                $fareCents = $baseFareCents + ($index < $remainingCents ? 1 : 0);

                DB::table('ChiTietDatVe')->insert([
                    'MaDatVe' => $id,
                    'MaHanhKhach' => $passengerId,
                    'MaChuyenBay' => null,
                    'MaGiaVe' => null,
                    'SoGhe' => null,
                    'GiaVe' => $fareCents / 100,
                ]);
            }

            return $id;
        });

        return DB::table('DatVe')->where('MaDatVe', $bookingId)->first();
    }

    private function publicBookingData(object $booking): array
    {
        return [
            'MaDatVe' => $booking->MaDatVe,
            'MaDatCho' => $booking->MaDatCho,
            'NgayDat' => $booking->NgayDat,
            'TrangThai' => $booking->TrangThai,
            'TongTien' => (int) $booking->TongTien,
            'TienTe' => $booking->TienTe,
            'NguonDatVe' => $booking->NguonDatVe,
            'MaOfferDuffel' => $booking->MaOfferDuffel,
            'MaOrderDuffel' => $booking->MaOrderDuffel,
        ];
    }

    private function offerVerificationFailure($response, string $offerId)
    {
        $errors = $response->json('errors') ?? [];
        $providerCode = strtolower((string) data_get($errors, '0.code', ''));
        $providerMessage = (string) data_get($errors, '0.message', '');
        $requestId = $response->json('meta.request_id');

        Log::warning('Duffel offer verification failed before internal booking', [
            'status' => $response->status(),
            'offer_id' => $offerId,
            'provider_code' => $providerCode,
            'errors' => $errors,
            'request_id' => $requestId,
        ]);

        if (
            in_array($providerCode, [
                'offer_no_longer_available',
                'offer_expired',
                'offer_not_found',
            ], true) ||
            $response->status() === 404
        ) {
            return response()->json([
                'success' => false,
                'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                'message' => 'Offer không còn khả dụng trên Duffel. Vui lòng tìm chuyến mới. DVMB Air không dùng dữ liệu cũ để tạo yêu cầu thanh toán.',
                'provider_request_id' => $requestId,
            ], 409);
        }

        if ($providerCode === 'airline_internal' || $response->status() >= 500) {
            return response()->json([
                'success' => false,
                'error_code' => 'DUFFEL_PROVIDER_ERROR',
                'message' => 'Nguồn cung cấp hàng không đang gặp lỗi khi xác minh Offer. DVMB Air chưa tạo đơn và chưa thu tiền. Vui lòng thử tìm chuyến mới sau.',
                'provider_request_id' => $requestId,
            ], 502);
        }

        if ($response->status() === 429) {
            return response()->json([
                'success' => false,
                'error_code' => 'DUFFEL_RATE_LIMITED',
                'message' => 'Duffel đang giới hạn số yêu cầu. Vui lòng thử lại sau.',
                'provider_request_id' => $requestId,
            ], 503);
        }

        if (in_array($response->status(), [401, 403], true)) {
            return response()->json([
                'success' => false,
                'error_code' => 'DUFFEL_CONFIGURATION_ERROR',
                'message' => 'DVMB Air chưa thể xác thực với Duffel. Vui lòng thử lại sau.',
                'provider_request_id' => $requestId,
            ], 502);
        }

        return response()->json([
            'success' => false,
            'error_code' => 'DUFFEL_VERIFICATION_FAILED',
            'message' => 'Duffel chưa thể xác minh Offer. DVMB Air chưa tạo đơn và chưa thu tiền.',
            'provider_request_id' => $requestId,
        ], 502);
    }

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
            'snapshot_token' => 'required|string|max:12000',
            'passengers' => 'required|array|min:1|max:9',
            'passenger_count' => 'required|integer|min:1|max:9',
            'confirm_duffel_names' => 'required|accepted',
            'passengers.*.FamilyName' => 'required|string|max:20',
            'passengers.*.GivenName' => 'required|string|max:20',
            'passengers.*.CCCD' => 'required|string|max:20',
            'passengers.*.NgaySinh' => 'required|date_format:Y-m-d|before:today',
            'passengers.*.GioiTinh' => 'required|in:Nam,Nữ,male,female,m,f',
            'passengers.*.QuocTich' => 'required|string|max:50',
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

        $offerId = trim((string) $request->input('offer_id'));
        $passengers = $request->input('passengers');
        $passengerCount = count($passengers);

        if ((int) $request->input('passenger_count') !== $passengerCount) {
            return response()->json([
                'success' => false,
                'message' => 'Số lượng hành khách không khớp với danh sách.',
            ], 422);
        }

        $snapshot = $this->verifySnapshotToken(
            (string) $request->input('snapshot_token'),
            $offerId
        );

        if (!$snapshot) {
            return response()->json([
                'success' => false,
                'error_code' => 'OFFER_SNAPSHOT_INVALID',
                'message' => 'Dữ liệu giá được chọn không hợp lệ hoặc đã bị thay đổi. Vui lòng tìm chuyến mới.',
            ], 409);
        }

        if (
            (int) ($snapshot['snapshot_expires_at'] ?? 0) <= now()->timestamp ||
            (int) ($snapshot['offer_expires_at'] ?? 0) <= now()->timestamp
        ) {
            return response()->json([
                'success' => false,
                'error_code' => 'OFFER_SNAPSHOT_EXPIRED',
                'message' => 'Thời hạn Offer đã kết thúc. Vui lòng tìm chuyến mới.',
            ], 409);
        }

        $snapshotCurrency = strtoupper(trim((string) ($snapshot['TienTeGoc'] ?? '')));
        $snapshotAmount = $snapshot['GiaGoc'] ?? null;
        $snapshotVnd = $snapshot['TongGia'] ?? null;

        if (
            !in_array($snapshotCurrency, ['GBP', 'VND'], true) ||
            !is_numeric($snapshotAmount) ||
            (float) $snapshotAmount <= 0 ||
            !is_numeric($snapshotVnd) ||
            (float) $snapshotVnd <= 0 ||
            ($snapshot['TienTe'] ?? null) !== 'VND'
        ) {
            return response()->json([
                'success' => false,
                'error_code' => 'OFFER_SNAPSHOT_INVALID',
                'message' => 'Snapshot không có dữ liệu giá hợp lệ. Vui lòng tìm chuyến mới.',
            ], 409);
        }

        $contact = $request->input('contact');
        $contact['EmailLienHe'] = trim($contact['EmailLienHe']);
        $phone = $this->normalizePhone($contact['SDTLienHe']);

        if (!$phone) {
            return response()->json([
                'success' => false,
                'message' => 'Số điện thoại liên hệ không hợp lệ.',
            ], 422);
        }
        $contact['SDTLienHe'] = $phone;

        $duffelPassengers = [];

        foreach ($passengers as &$passenger) {
            $passenger['FamilyName'] = $this->normalizeName($passenger['FamilyName']);
            $passenger['GivenName'] = $this->normalizeName($passenger['GivenName']);
            $passenger['CCCD'] = trim($passenger['CCCD']);
            $passenger['QuocTich'] = trim($passenger['QuocTich']);
            $passenger['HoTen'] = $passenger['FamilyName'] . ' ' . $passenger['GivenName'];

            if (
                !$this->isValidPassengerName($passenger['FamilyName']) ||
                !$this->isValidPassengerName($passenger['GivenName'])
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Họ hoặc tên hành khách không đúng định dạng.',
                ], 422);
            }

            $familyNameDuffel = $this->toDuffelName($passenger['FamilyName']);
            $givenNameDuffel = $this->toDuffelName($passenger['GivenName']);

            if (
                !$this->isValidDuffelName($familyNameDuffel) ||
                !$this->isValidDuffelName($givenNameDuffel)
            ) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'PASSENGER_NAME_NOT_SUPPORTED',
                    'message' => 'Không thể chuyển họ tên hành khách sang định dạng Latin được Duffel hỗ trợ.',
                ], 422);
            }

            $passenger['FamilyNameDuffel'] = $familyNameDuffel;
            $passenger['GivenNameDuffel'] = $givenNameDuffel;

            if (mb_strlen($passenger['CCCD'], 'UTF-8') > 20) {
                return response()->json([
                    'success' => false,
                    'message' => 'Số CCCD/hộ chiếu không được vượt quá 20 ký tự.',
                ], 422);
            }
        }
        unset($passenger);

        $identities = array_map(
            fn ($passenger) => strtoupper($passenger['CCCD']),
            $passengers
        );

        if (count($identities) !== count(array_unique($identities))) {
            return response()->json([
                'success' => false,
                'message' => 'Số CCCD/hộ chiếu không được trùng nhau.',
            ], 422);
        }

        $nameKeys = array_map(
            fn ($passenger) => mb_strtolower(
                $passenger['FamilyName'] . '|' . $passenger['GivenName'],
                'UTF-8'
            ),
            $passengers
        );

        if (count($nameKeys) !== count(array_unique($nameKeys))) {
            return response()->json([
                'success' => false,
                'message' => 'Có hành khách trùng cả họ và tên.',
            ], 422);
        }

        $token = config('services.duffel.token');
        $baseUrl = rtrim((string) (config('services.duffel.base_url') ?? ''), '/');

        if (!$token || !$baseUrl) {
            return response()->json([
                'success' => false,
                'error_code' => 'DUFFEL_NOT_CONFIGURED',
                'message' => 'Chưa cấu hình Duffel API trên backend.',
            ], 503);
        }

        try {
            // Gọi GET Offer mới nhất. Không POST /air/orders, không tạo HOLD.
            $offerResponse = Http::withToken($token)
                ->acceptJson()
                ->withHeaders(['Duffel-Version' => 'v2'])
                ->connectTimeout(10)
                ->timeout(30)
                ->get($baseUrl . '/air/offers/' . rawurlencode($offerId));

            if (!$offerResponse->successful()) {
                return $this->offerVerificationFailure($offerResponse, $offerId);
            }

            $offer = $offerResponse->json('data');

            if (
                !is_array($offer) ||
                empty($offer['id']) ||
                (string) $offer['id'] !== $offerId
            ) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'DUFFEL_INVALID_RESPONSE',
                    'message' => 'Duffel không trả về đúng Offer đã chọn. Vui lòng tìm chuyến mới.',
                ], 502);
            }

            $currentExpiry = $offer['expires_at'] ?? null;
            if (!$currentExpiry) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_EXPIRY_MISSING',
                    'message' => 'Duffel không trả về thời hạn Offer hợp lệ. DVMB Air chưa tạo đơn.',
                ], 502);
            }

            try {
                if (Carbon::parse($currentExpiry)->isPast()) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                        'message' => 'Offer đã hết hạn. Vui lòng tìm chuyến mới.',
                    ], 409);
                }
            } catch (Throwable $e) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_EXPIRY_INVALID',
                    'message' => 'Không xác định được thời hạn Offer. DVMB Air chưa tạo đơn.',
                ], 502);
            }

            if (($offer['passenger_identity_documents_required'] ?? false) === true) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'PASSPORT_DOCUMENT_REQUIRED',
                    'message' => 'Offer yêu cầu dữ liệu giấy tờ bổ sung chưa có trong biểu mẫu hiện tại.',
                ], 422);
            }

            $currency = strtoupper(trim((string) ($offer['total_currency'] ?? '')));
            $amount = $offer['total_amount'] ?? null;

            if (
                !in_array($currency, ['GBP', 'VND'], true) ||
                !is_numeric($amount) ||
                (float) $amount <= 0
            ) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'DUFFEL_PRICE_INVALID',
                    'message' => 'Duffel không trả về tổng giá hợp lệ hoặc loại tiền chưa được hỗ trợ.',
                ], 502);
            }

            $offerPassengers = $offer['passengers'] ?? [];
            if (
                !is_array($offerPassengers) ||
                count($offerPassengers) !== $passengerCount
            ) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_PASSENGER_MISMATCH',
                    'message' => 'Số lượng hành khách không khớp với Offer. Vui lòng tìm chuyến mới đúng số khách.',
                ], 409);
            }

            $departureAt = data_get($offer, 'slices.0.segments.0.departing_at');
            if (!$departureAt) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_ITINERARY_INVALID',
                    'message' => 'Offer không có ngày khởi hành hợp lệ.',
                ], 502);
            }

            $departureDate = Carbon::parse($departureAt)->startOfDay();

            foreach ($passengers as $index => $passenger) {
                $birthDate = Carbon::createFromFormat(
                    'Y-m-d',
                    $passenger['NgaySinh']
                )->startOfDay();

                if (
                    $birthDate->greaterThanOrEqualTo($departureDate) ||
                    $birthDate->diffInYears($departureDate) < 18 ||
                    $birthDate->diffInYears($departureDate) > 120
                ) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'PASSENGER_AGE_INVALID',
                        'message' => 'Luồng đặt vé hiện chỉ hỗ trợ hành khách từ đủ 18 đến 120 tuổi tại ngày khởi hành.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }
            }

            // So sánh giá gốc mới lấy từ Duffel với snapshot có chữ ký.
            // Không dùng snapshot để tạo đơn nếu GET Offer không thành công.
            $currentOriginalAmount = round((float) $amount, 2);
            $quotedOriginalAmount = round((float) $snapshotAmount, 2);

            if (
                $currency !== $snapshotCurrency ||
                abs($currentOriginalAmount - $quotedOriginalAmount) > 0.009
            ) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_PRICE_CHANGED',
                    'message' => 'Giá Offer đã thay đổi kể từ lúc bạn chọn chuyến. DVMB Air chưa tạo đơn hoặc thu tiền. Vui lòng tìm chuyến mới để xem giá hiện tại.',
                    'data' => [
                        'previous_amount' => $quotedOriginalAmount,
                        'previous_currency' => $snapshotCurrency,
                        'current_amount' => $currentOriginalAmount,
                        'current_currency' => $currency,
                    ],
                ], 409);
            }

            $conversion = $this->convertToVnd((float) $amount, $currency);
            $totalVnd = (int) $conversion['converted_amount'];

            if ($totalVnd <= 0 || $totalVnd > 999999999999) {
                throw new RuntimeException('Tổng tiền VND vượt giới hạn lưu trữ.');
            }

            $quotedVnd = (int) round((float) $snapshotVnd);
            if ($totalVnd !== $quotedVnd) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_PRICE_CHANGED',
                    'message' => 'Tổng tiền quy đổi sang VND đã thay đổi. DVMB Air chưa tạo đơn hoặc thu tiền. Vui lòng tìm chuyến mới.',
                    'data' => [
                        'previous_amount' => $quotedVnd,
                        'previous_currency' => 'VND',
                        'current_amount' => $totalVnd,
                        'current_currency' => 'VND',
                    ],
                ], 409);
            }

            $existingBooking = DB::table('DatVe')
                ->where('MaNguoiDung', $user->MaNguoiDung)
                ->where('MaOfferDuffel', $offerId)
                ->where('TrangThai', 'ChoThanhToan')
                ->first();

            if ($existingBooking) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'BOOKING_ALREADY_EXISTS',
                    'message' => 'Bạn đã có yêu cầu đặt chỗ chưa thanh toán cho Offer này. Hãy mở lịch sử đặt vé để tiếp tục hoặc kiểm tra đơn hiện tại.',
                    'booking_id' => $existingBooking->MaDatVe,
                ], 409);
            }

            $duffelNameData = array_map(
                fn ($passenger) => [
                    'FamilyName' => $passenger['FamilyNameDuffel'],
                    'GivenName' => $passenger['GivenNameDuffel'],
                ],
                $passengers
            );

            $journeyData = [
                'LoaiDuLieu' => 'YeuCauDatChoNoiBo',
                'NguonDuLieu' => 'DuffelOffer',
                'DaXacMinhGia' => true,
                'DaXacNhanHang' => false,
                'DaGiuCho' => false,
                'OfferId' => $offerId,
                'OrderId' => null,
                'GiaGoc' => $conversion['original_amount'],
                'TienTeGoc' => $conversion['original_currency'],
                'TongTienVND' => $totalVnd,
                'TienTe' => 'VND',
                'TyGia' => $conversion['exchange_rate'],
                'NguonTyGia' => $conversion['rate_provider'],
                'ThoiGianCapNhatTyGia' => $conversion['rate_updated_at'],
                'TyGiaDuPhong' => $conversion['is_stale'],
                'SoLuongHanhKhach' => $passengerCount,
                'XacMinhGiaLuc' => now()->toIso8601String(),
                'OfferExpiresAt' => $currentExpiry,
                'HanhKhachDuffel' => $duffelNameData,
                'DuLieuOffer' => $offer,
            ];

            $savedBooking = $this->saveBooking(
                $user,
                $contact,
                $passengers,
                $offerId,
                $totalVnd,
                $journeyData
            );

            Log::info('Internal booking created after Duffel offer verification', [
                'booking_id' => $savedBooking->MaDatVe,
                'user_id' => $user->MaNguoiDung,
                'offer_id' => $offerId,
                'amount_vnd' => $totalVnd,
                'passenger_count' => $passengerCount,
                'duffel_order_created' => false,
                'hold_created' => false,
            ]);

            return response()->json([
                'success' => true,
                'internal_only' => true,
                'DaXacMinhGia' => true,
                'DaXacNhanHang' => false,
                'DaGiuCho' => false,
                'message' => 'Đã xác minh Offer và tạo yêu cầu đặt chỗ nội bộ. Chưa có Order Duffel, hãng chưa xác nhận chuyến và chưa giữ chỗ.',
                'data' => $this->publicBookingData($savedBooking),
                'currency_info' => [
                    'original_amount' => $conversion['original_amount'],
                    'original_currency' => $conversion['original_currency'],
                    'converted_amount' => $totalVnd,
                    'currency' => 'VND',
                    'exchange_rate' => $conversion['exchange_rate'],
                    'rate_provider' => $conversion['rate_provider'],
                    'rate_updated_at' => $conversion['rate_updated_at'],
                    'is_stale' => $conversion['is_stale'],
                ],
            ], 201);
        } catch (RuntimeException $e) {
            Log::warning('Internal booking validation or conversion failed', [
                'message' => $e->getMessage(),
                'offer_id' => $offerId,
                'user_id' => $user->MaNguoiDung,
            ]);

            return response()->json([
                'success' => false,
                'error_code' => 'INTERNAL_BOOKING_VALIDATION_FAILED',
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            Log::error('Internal booking creation failed', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'offer_id' => $offerId,
                'user_id' => $user->MaNguoiDung,
            ]);

            return response()->json([
                'success' => false,
                'error_code' => 'INTERNAL_BOOKING_ERROR',
                'message' => 'Không thể tạo yêu cầu đặt chỗ nội bộ. DVMB Air chưa thu tiền.',
            ], 500);
        }
    }

    public function bookings(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền truy cập chức năng này.',
            ], 403);
        }

        $latestPayments = DB::table('ThanhToan')
            ->select('MaDatVe')
            ->selectRaw(
                'MAX(' .
                DB::connection()->getQueryGrammar()->wrap('MaThanhToan') .
                ') as latest_ma_thanh_toan'
            )
            ->groupBy('MaDatVe');

        $bookings = DB::table('DatVe as dv')
            ->leftJoinSub(
                $latestPayments,
                'latest_tt',
                fn ($join) => $join->on('latest_tt.MaDatVe', '=', 'dv.MaDatVe')
            )
            ->leftJoin(
                'ThanhToan as tt',
                'tt.MaThanhToan',
                '=',
                'latest_tt.latest_ma_thanh_toan'
            )
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->select([
                'dv.MaDatVe', 'dv.MaDatCho', 'dv.MaNguoiDung', 'dv.NgayDat',
                'dv.EmailLienHe', 'dv.SDTLienHe', 'dv.TrangThai', 'dv.TongTien',
                'dv.TienTe', 'dv.NguonDatVe', 'dv.MaOfferDuffel', 'dv.MaOrderDuffel',
                'dv.DuLieuHanhTrinh',
                'tt.MaThanhToan', 'tt.PhuongThuc as PhuongThucThanhToan',
                'tt.SoTien as SoTienThanhToan', 'tt.TrangThai as TrangThaiThanhToan',
                'tt.MaGiaoDich as MaGiaoDichThanhToan', 'tt.NgayThanhToan',
            ])
            ->selectSub(
                DB::table('booking_cancellations')
                    ->select('id')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'CancellationId'
            )
            ->selectSub(
                DB::table('booking_cancellations')
                    ->select('status')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'CancellationStatus'
            )
            ->selectSub(
                DB::table('booking_cancellations')
                    ->select('refund_amount')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'CancellationRefundAmount'
            )
            ->selectSub(
                DB::table('booking_cancellations')
                    ->select('refund_currency')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'CancellationRefundCurrency'
            )
            ->selectSub(
                DB::table('booking_cancellations')
                    ->select('refund_to')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'CancellationRefundTo'
            )
            ->selectSub(
                DB::table('booking_cancellations')
                    ->select('expires_at')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'CancellationExpiresAt'
            )
            ->selectSub(
                DB::table('booking_refund_requests')
                    ->select('status')
                    ->whereColumn('booking_id', 'dv.MaDatVe')
                    ->orderByDesc('id')
                    ->limit(1),
                'RefundStatus'
            )
            ->selectSub(
                DB::table('VeDienTu as vdt')
                    ->join('ChiTietDatVe as ct', 'vdt.MaChiTiet', '=', 'ct.MaChiTiet')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('ct.MaDatVe', 'dv.MaDatVe'),
                'SoLuongVeDienTu'
            )
            ->orderByDesc('dv.NgayDat')
            ->orderByDesc('dv.MaDatVe')
            ->get();

        $bookingIds = $bookings->pluck('MaDatVe');

        $passengersByBooking = DB::table('ChiTietDatVe as ct')
            ->join('HanhKhach as hk', 'ct.MaHanhKhach', '=', 'hk.MaHanhKhach')
            ->whereIn('ct.MaDatVe', $bookingIds)
            ->select([
                'ct.MaDatVe',
                'hk.MaHanhKhach',
                'hk.HoTen',
                'hk.NgaySinh',
                'hk.GioiTinh',
                'hk.QuocTich',
            ])
            ->get()
            ->groupBy('MaDatVe');

        $data = $bookings->map(function ($booking) use ($passengersByBooking) {
            $item = (array) $booking;
            $journey = json_decode((string) ($item['DuLieuHanhTrinh'] ?? ''), true);
            unset($item['DuLieuHanhTrinh']);

            $journey = is_array($journey) ? $journey : [];
            $isInternal = ($journey['LoaiDuLieu'] ?? '') === 'YeuCauDatChoNoiBo';

            $slices = data_get($journey, 'DuLieuOrder.slices', []);
            if (!$slices) {
                $slices = data_get($journey, 'DuLieuOffer.slices', []);
            }

            $item['HanhTrinh'] = array_map(function ($slice) {
                $segments = array_values(array_filter(
                    $slice['segments'] ?? [],
                    'is_array'
                ));
                $first = $segments[0] ?? [];
                $last = $segments ? $segments[count($segments) - 1] : [];

                $safeSegments = array_map(function ($segment) {
                    return [
                        'GioKhoiHanh' => $segment['departing_at'] ?? null,
                        'GioDen' => $segment['arriving_at'] ?? null,
                        'IATADi' => $segment['origin']['iata_code'] ?? null,
                        'TenSanBayDi' => $segment['origin']['name'] ?? null,
                        'IATADen' => $segment['destination']['iata_code'] ?? null,
                        'TenSanBayDen' => $segment['destination']['name'] ?? null,
                        'TenHang' => $segment['marketing_carrier']['name']
                            ?? $segment['operating_carrier']['name']
                            ?? null,
                        'SoHieuChuyenBay' => $segment['marketing_carrier_flight_number']
                            ?? $segment['operating_carrier_flight_number']
                            ?? null,
                    ];
                }, $segments);

                return [
                    'ThoiLuong' => $slice['duration'] ?? null,
                    'GioKhoiHanh' => $first['departing_at'] ?? null,
                    'GioDen' => $last['arriving_at'] ?? null,
                    'IATADi' => $first['origin']['iata_code'] ?? null,
                    'TenSanBayDi' => $first['origin']['name'] ?? null,
                    'IATADen' => $last['destination']['iata_code'] ?? null,
                    'TenSanBayDen' => $last['destination']['name'] ?? null,
                    'CacChangBay' => $safeSegments,
                ];
            }, array_values(array_filter($slices, 'is_array')));

            $item['ThongTinGia'] = [
                'GiaGoc' => $journey['GiaGoc'] ?? null,
                'TienTeGoc' => $journey['TienTeGoc'] ?? null,
                'TyGia' => $journey['TyGia'] ?? null,
            ];

            $item['CanXacNhanThuCong'] = $isInternal;
            $item['DaXacMinhGia'] = ($journey['DaXacMinhGia'] ?? false) === true;
            $item['TrangThaiXacMinh'] = $isInternal
                ? 'DaXacMinhGia_ChoHangXacNhan'
                : 'DaXacMinh';
            $item['DaXacNhanHang'] = ($journey['DaXacNhanHang'] ?? false) === true;
            $item['DaGiuCho'] = ($journey['DaGiuCho'] ?? false) === true;
            $item['CoTheThanhToan'] =
                $isInternal &&
                $item['DaXacMinhGia'] &&
                $item['TrangThai'] === 'ChoThanhToan';

            $item['HanhKhach'] = $passengersByBooking
                ->get($booking->MaDatVe, collect())
                ->values();

            return $item;
        });

        return response()->json([
            'success' => true,
            'message' => 'Lấy lịch sử đặt vé thành công.',
            'total' => $data->count(),
            'data' => $data,
        ]);
    }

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
            ->join('ChiTietDatVe as ct', 'vdt.MaChiTiet', '=', 'ct.MaChiTiet')
            ->join('DatVe as dv', 'ct.MaDatVe', '=', 'dv.MaDatVe')
            ->leftJoin('HanhKhach as hk', 'ct.MaHanhKhach', '=', 'hk.MaHanhKhach')
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->select([
                'vdt.MaVe', 'vdt.MaChiTiet', 'vdt.SoVe', 'vdt.MaQR',
                'vdt.NgayPhatHanh', 'vdt.TrangThai', 'dv.MaDatCho', 'hk.HoTen',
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
