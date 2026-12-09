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
    /**
     * Kiểm tra tên theo bộ ký tự Duffel chấp nhận.
     *
     * Không tự động xóa dấu hoặc chuyển đổi tên.
     * Mỗi phần FamilyName/GivenName tối đa 20 ký tự.
     */
    private function isValidDuffelName(string $name): bool
    {
        $name = trim(
            preg_replace('/\s+/u', ' ', $name) ?? ''
        );

        if (
            $name === '' ||
            mb_strlen($name, 'UTF-8') > 20
        ) {
            return false;
        }

        $excludedCharacters = [
            'Æ', 'æ',
            'Ĳ', 'ĳ',
            'Œ', 'œ',
            'Þ', 'ð',
        ];

        $characters = preg_split(
            '//u',
            $name,
            -1,
            PREG_SPLIT_NO_EMPTY
        );

        if ($characters === false) {
            return false;
        }

        foreach ($characters as $character) {
            if (in_array(
                $character,
                [' ', '-', "'"],
                true
            )) {
                continue;
            }

            if (in_array(
                $character,
                $excludedCharacters,
                true
            )) {
                return false;
            }

            $codePoint = mb_ord($character, 'UTF-8');

            $isAllowedLetter =
                ($codePoint >= 0x0041 && $codePoint <= 0x005A) ||
                ($codePoint >= 0x0061 && $codePoint <= 0x007A) ||
                ($codePoint >= 0x00C0 && $codePoint <= 0x00D6) ||
                ($codePoint >= 0x00D8 && $codePoint <= 0x00F6) ||
                ($codePoint >= 0x00F8 && $codePoint <= 0x00FF) ||
                ($codePoint >= 0x0100 && $codePoint <= 0x017F) ||
                ($codePoint >= 0x1E00 && $codePoint <= 0x1EFF);

            if (!$isAllowedLetter) {
                return false;
            }
        }

        return true;
    }

    /**
     * Kiểm tra tên gốc của hành khách, hỗ trợ Unicode tiếng Việt.
     */
    private function isValidPassengerName(string $name): bool
    {
        $name = $this->normalizeName($name);

        if ($name === '' || mb_strlen($name, 'UTF-8') > 20) {
            return false;
        }

        return preg_match(
            "/^[\p{L}\p{M}]+(?:[ '\\-][\p{L}\p{M}]+)*$/u",
            $name
        ) === 1;
    }

    /**
     * Chuẩn hóa khoảng trắng trong tên.
     */
    private function normalizeName(string $name): string
    {
        return trim(
            preg_replace('/\s+/u', ' ', $name) ?? ''
        );
    }

    /**
     * Quy đổi tiền tệ về VND.
     */
    private function convertToVnd(
        float $amount,
        string $currency
    ): array {
        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException(
                'Tổng tiền Duffel không hợp lệ.'
            );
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
        $reference = trim(
            (string) ($order['booking_reference'] ?? '')
        );

        if (
            $reference !== '' &&
            strlen($reference) <= 10
        ) {
            return $reference;
        }

        return strtoupper(Str::random(10));
    }

    /**
     * Chuẩn hóa số điện thoại về định dạng quốc tế.
     */
    private function normalizePhone(string $phone): ?string
    {
        $phone = preg_replace(
            '/[\s().-]/',
            '',
            trim($phone)
        ) ?? '';

        if (str_starts_with($phone, '0')) {
            $phone = '+84' . substr($phone, 1);
        } elseif (str_starts_with($phone, '84')) {
            $phone = '+' . $phone;
        } elseif (!str_starts_with($phone, '+')) {
            $phone = '+' . $phone;
        }

        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
            return null;
        }

        return $phone;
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

        // 1. Kiểm tra dữ liệu frontend gửi lên.
        $validator = Validator::make($request->all(), [
            'offer_id' => 'required|string|max:255',

            'passengers' => 'required|array|min:1|max:9',

            'passenger_count' => 'sometimes|integer|min:1|max:9',

            'confirm_duffel_names' => 'required|accepted',

            'passengers.*.FamilyName' => 'required|string|max:20',

            'passengers.*.GivenName' => 'required|string|max:20',

            'passengers.*.CCCD' => 'required|string|max:20',

            'passengers.*.NgaySinh' =>
                'required|date_format:Y-m-d|before:today',

            'passengers.*.GioiTinh' =>
                'required|in:Nam,Nữ,male,female,m,f',

            'passengers.*.QuocTich' =>
                'required|string|max:50',

            'contact.EmailLienHe' =>
                'required|email|max:100',

            'contact.SDTLienHe' =>
                'required|string|max:30',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Thông tin đặt vé chưa hợp lệ.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $offerId = trim(
            $request->input('offer_id')
        );

        $contact = $request->input('contact');

        $passengers = $request->input('passengers');

        // 2. Kiểm tra số lượng hành khách.
        $passengerCount = count($passengers);

        if (
            $request->filled('passenger_count') &&
            (int) $request->input('passenger_count') !== $passengerCount
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Số lượng hành khách gửi lên không khớp với danh sách thông tin.',
            ], 422);
        }

        // 3. Chuẩn hóa thông tin liên hệ.
        $contact['EmailLienHe'] = trim(
            $contact['EmailLienHe']
        );

        $contact['SDTLienHe'] = trim(
            $contact['SDTLienHe']
        );

        $phone = $this->normalizePhone(
            $contact['SDTLienHe']
        );

        if (!$phone) {
            return response()->json([
                'success' => false,
                'message' => 'Số điện thoại liên hệ không hợp lệ. Vui lòng kiểm tra lại mã quốc gia và số điện thoại.',
            ], 422);
        }

        $contact['SDTLienHe'] = $phone;

        // 4. Chuẩn hóa tên và thông tin hành khách.
        foreach ($passengers as &$passenger) {
            $passenger['FamilyName'] = $this->normalizeName(
                $passenger['FamilyName']
            );

            $passenger['GivenName'] = $this->normalizeName(
                $passenger['GivenName']
            );

            $passenger['CCCD'] = trim(
                $passenger['CCCD']
            );

            $passenger['QuocTich'] = trim(
                $passenger['QuocTich']
            );

            // Giữ nguyên cột HoTen hiện có trong database.
            // Không dùng chuỗi này để phân tách tên gửi Duffel.
            $passenger['HoTen'] = trim(
                $passenger['FamilyName'] . ' ' .
                $passenger['GivenName']
            );
        }

        unset($passenger);

        // 5. Kiểm tra định dạng họ và tên từng hành khách.
        foreach ($passengers as $index => $passenger) {
            if (
                !$this->isValidPassengerName(
                    $passenger['FamilyName']
                ) ||
                !$this->isValidPassengerName(
                    $passenger['GivenName']
                )
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Họ hoặc tên không đúng định dạng Duffel. Vui lòng kiểm tra giấy tờ đi lại và nhập lại.',
                    'invalid_passenger' => $index + 1,
                ], 422);
            }
        }

        // 6. Kiểm tra CCCD/hộ chiếu không trùng trong cùng đơn.
        $identities = array_map(
            fn ($passenger) => strtoupper(
                $passenger['CCCD']
            ),
            $passengers
        );

        if (
            count($identities) !==
            count(array_unique($identities))
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Số CCCD hoặc hộ chiếu của các hành khách không được trùng nhau.',
            ], 422);
        }

        // 7. Duffel không hỗ trợ hai hành khách trùng cả họ và tên.
        $fullNameKeys = [];

        foreach ($passengers as $passenger) {
            $fullNameKeys[] = mb_strtolower(
                $passenger['FamilyName'] . '|' .
                $passenger['GivenName'],
                'UTF-8'
            );
        }

        if (
            count($fullNameKeys) !==
            count(array_unique($fullNameKeys))
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Có hành khách trùng cả họ và tên. Vui lòng kiểm tra và nhập đầy đủ tên đệm nếu cần.',
            ], 422);
        }

        // 8. Kiểm tra đơn trùng đang chờ thanh toán.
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

        // 9. Kiểm tra cấu hình Duffel.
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

        $createdOrderId = null;

        try {
            // 10. Khởi tạo HTTP Client Duffel.
            $client = Http::withToken($token)
                ->acceptJson()
                ->withHeaders([
                    'Duffel-Version' => 'v2',
                ])
                ->connectTimeout(10)
                ->timeout(30);

            // 11. Lấy Offer mới nhất từ Duffel.
            $offerResponse = $client->get(
                $baseUrl . '/air/offers/' . rawurlencode($offerId)
            );

            if (!$offerResponse->successful()) {
                $duffelError = $offerResponse->json(
                    'errors.0.code'
                );

                Log::warning('Duffel get offer failed', [
    'status' => $offerResponse->status(),
    'offer_id' => $offerId,
    'errors' => $offerResponse->json('errors'),
    'request_id' => $offerResponse->json('meta.request_id'),
    'checked_at' => now()->toIso8601String(),
]);

                if (
                    $duffelError ===
                    'offer_no_longer_available'
                ) {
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

            $offer = $offerResponse->json('data');

            if (
                !is_array($offer) ||
                empty($offer['id']) ||
                $offer['id'] !== $offerId
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không trả về thông tin chuyến bay hợp lệ.',
                ], 502);
            }

            // 12. Kiểm tra thời hạn Offer.
            if (!empty($offer['expires_at'])) {
                try {
                    $expiresAt = Carbon::parse(
                        $offer['expires_at']
                    );
                } catch (Throwable $e) {
                    Log::warning('Duffel offer expiry invalid', [
                        'offer_id' => $offerId,
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => 'Không xác định được thời hạn Offer. Vui lòng tìm kiếm lại chuyến bay.',
                    ], 502);
                }

                if ($expiresAt->isPast()) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                        'message' => 'Offer đã hết thời hạn giữ giá. Vui lòng tìm kiếm chuyến bay mới.',
                        'retry_search' => true,
                    ], 409);
                }
            }

            // 13. Kiểm tra yêu cầu thanh toán của Offer.
            $paymentRequirements =
                $offer['payment_requirements'] ?? [];

            $requiresInstantPayment =
                $paymentRequirements['requires_instant_payment']
                ?? true;

            if ($requiresInstantPayment) {
                return response()->json([
                    'success' => false,
                    'message' => 'Chuyến bay yêu cầu thanh toán ngay, không hỗ trợ tạo đơn HOLD. Vui lòng chọn Offer khác.',
                ], 422);
            }

            if (!empty($paymentRequirements['payment_required_by'])) {
                try {
                    $paymentRequiredBy = Carbon::parse(
                        $paymentRequirements['payment_required_by']
                    );
                } catch (Throwable $e) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Không xác định được thời hạn thanh toán của Offer.',
                    ], 502);
                }

                if ($paymentRequiredBy->isPast()) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                        'message' => 'Thời hạn thanh toán của Offer đã hết. Vui lòng tìm kiếm chuyến bay mới.',
                        'retry_search' => true,
                    ], 409);
                }
            }

            // 14. Kiểm tra yêu cầu giấy tờ.
            // Form hiện tại chỉ nhận CCCD/hộ chiếu dạng số,
            // chưa có đủ thông tin passport để gửi identity_documents.
            if (
                ($offer['passenger_identity_documents_required'] ?? false)
                === true
            ) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'PASSPORT_DOCUMENT_REQUIRED',
                    'message' => 'Offer này yêu cầu thông tin hộ chiếu của từng hành khách. Biểu mẫu hiện tại chưa thu thập đủ thông tin hộ chiếu nên chưa thể tạo đơn. Vui lòng chọn chuyến bay khác.',
                ], 422);
            }

            // 15. Kiểm tra loại tiền tệ.
            $offerCurrency = strtoupper(
                trim((string) ($offer['total_currency'] ?? ''))
            );

            if ($offerCurrency === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không trả về loại tiền tệ hợp lệ.',
                ], 502);
            }

            // Đảm bảo tỷ giá đã sẵn sàng trước khi tạo Order.
            $this->prepareExchangeRate($offerCurrency);

            // 16. Kiểm tra danh sách hành khách trong Offer.
            $offerPassengers = $offer['passengers'] ?? [];

            if (
                !is_array($offerPassengers) ||
                count($offerPassengers) !== $passengerCount
            ) {
                Log::warning(
                    'Duffel offer passenger count mismatch',
                    [
                        'offer_id' => $offerId,
                        'offer_passenger_count' =>
                            is_array($offerPassengers)
                                ? count($offerPassengers)
                                : null,
                        'booking_passenger_count' =>
                            $passengerCount,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Số lượng hành khách của Offer không khớp. Vui lòng tìm kiếm chuyến bay lại với đúng số lượng hành khách.',
                ], 409);
            }

            $offerPassengers = array_values(
                $offerPassengers
            );

            $duffelPassengerIds = [];

            foreach ($offerPassengers as $offerPassenger) {
                $passengerId = trim(
                    (string) ($offerPassenger['id'] ?? '')
                );

                if (
                    $passengerId === '' ||
                    !str_starts_with($passengerId, 'pas_')
                ) {
                    Log::warning(
                        'Duffel passenger ID missing or invalid',
                        [
                            'offer_id' => $offerId,
                        ]
                    );

                    return response()->json([
                        'success' => false,
                        'message' => 'Không xác định được ID hành khách hợp lệ từ Duffel. Vui lòng tìm kiếm chuyến bay lại.',
                    ], 409);
                }

                $passengerType = $offerPassenger['type'] ?? null;

                // Flight search hiện tạo tất cả hành khách là adult.
                if ($passengerType !== 'adult') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Luồng tìm kiếm hiện tại chỉ hỗ trợ hành khách người lớn. Chưa thể đặt Offer có hành khách thuộc nhóm tuổi khác.',
                    ], 422);
                }

                $duffelPassengerIds[] = $passengerId;
            }

            if (
                count($duffelPassengerIds) !==
                count(array_unique($duffelPassengerIds))
            ) {
                Log::warning(
                    'Duffel passenger IDs are duplicated',
                    [
                        'offer_id' => $offerId,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'ID hành khách từ Duffel bị trùng. Vui lòng tìm kiếm chuyến bay lại.',
                ], 409);
            }

            // 17. Kiểm tra ngày khởi hành để đối chiếu ngày sinh.
            $departureAt = data_get(
                $offer,
                'slices.0.segments.0.departing_at'
            );

            if (!$departureAt) {
                return response()->json([
                    'success' => false,
                    'message' => 'Offer không có thông tin ngày khởi hành hợp lệ.',
                ], 502);
            }

            try {
                $departureDate = Carbon::parse(
                    $departureAt
                )->startOfDay();
            } catch (Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Không xác định được ngày khởi hành của Offer.',
                ], 502);
            }

            // 18. Kiểm tra tuổi và định dạng tên từng hành khách.
            $duffelPassengers = [];

            foreach ($passengers as $index => $passenger) {
                $familyName = $this->normalizeName(
                    \Illuminate\Support\Str::ascii($passenger['FamilyName'], 'vi')
                );
                $givenName = $this->normalizeName(
                    \Illuminate\Support\Str::ascii($passenger['GivenName'], 'vi')
                );

                if (
                    !$this->isValidDuffelName($familyName) ||
                    !$this->isValidDuffelName($givenName)
                ) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Họ hoặc tên hành khách không đúng định dạng Duffel. Vui lòng kiểm tra giấy tờ đi lại; không tự ý xóa dấu hoặc thay đổi tên.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }

                $birthDate = Carbon::createFromFormat(
                    'Y-m-d',
                    $passenger['NgaySinh']
                )->startOfDay();

                if ($birthDate->greaterThanOrEqualTo($departureDate)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Ngày sinh của hành khách không hợp lệ so với ngày khởi hành.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }

                $ageAtDeparture = (int) $birthDate->diffInYears(
                    $departureDate
                );

                // Search hiện sử dụng type=adult cho tất cả hành khách.
                if ($ageAtDeparture < 18) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Luồng tìm kiếm hiện tại chỉ hỗ trợ hành khách từ đủ 18 tuổi tại ngày khởi hành. Chưa hỗ trợ đặt vé trẻ em.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }

                $gender = mb_strtolower(
                    trim($passenger['GioiTinh']),
                    'UTF-8'
                );

                $isMale = in_array(
                    $gender,
                    ['nam', 'male', 'm'],
                    true
                );

                // ID hành khách lấy trực tiếp từ Offer Duffel.
                // Không nhận ID do frontend tự gửi.
                $duffelPassengers[] = [
                    'id' => $duffelPassengerIds[$index],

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

            // 19. Tạo đơn HOLD trên Duffel.
            // Không gửi payments khi type = hold.
            $orderResponse = $client->post(
                $baseUrl . '/air/orders',
                [
                    'data' => [
                        'type' => 'hold',

                        'selected_offers' => [
                            $offerId,
                        ],

                        'passengers' => $duffelPassengers,
                    ],
                ]
            );

            if (!$orderResponse->successful()) {
                $duffelErrors = $orderResponse->json(
                    'errors'
                ) ?? [];

                Log::warning('Duffel create order failed', [
                    'status' => $orderResponse->status(),
                    'offer_id' => $offerId,
                    'errors' => $duffelErrors,
                    'request_id' => $orderResponse->json(
                        'meta.request_id'
                    ),
                ]);

               if ($orderResponse->status() === 422) {
    $offerNoLongerAvailable = collect($duffelErrors)->contains(
        function ($error) {
            return is_array($error) &&
                (
                    ($error['code'] ?? null) ===
                        'offer_no_longer_available' ||
                    ($error['title'] ?? null) ===
                        'Requested offer is no longer available'
                );
        }
    );

    // Offer hết hạn hoặc không còn khả dụng.
    if ($offerNoLongerAvailable) {
        return response()->json([
            'success' => false,
            'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
            'message' =>
                'Chuyến bay bạn chọn không còn khả dụng. Vui lòng tìm kiếm và chọn chuyến bay khác.',
            'retry_search' => true,
        ], 409);
    }

    // Chuyển lỗi Duffel thành chuỗi để frontend không hiện [object Object].
    $duffelErrorMessages = collect($duffelErrors)
        ->map(function ($error) {
            if (is_string($error)) {
                return $error;
            }

            if (!is_array($error)) {
                return null;
            }

            $messages = array_filter([
                $error['title'] ?? null,
                $error['message'] ?? null,
            ], function ($value) {
                return is_string($value) && trim($value) !== '';
            });

            return $messages
                ? implode(': ', $messages)
                : null;
        })
        ->filter()
        ->values()
        ->all();

    return response()->json([
        'success' => false,
        'message' =>
            'Duffel từ chối yêu cầu tạo đơn. Vui lòng kiểm tra thông tin và thử lại.',
        'errors' => $duffelErrorMessages,
    ], 422);
}

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel không thể tạo đơn giữ chỗ.',
                    'duffel_status' => $orderResponse->status(),
                    'errors' => $duffelErrors,
                ], 502);
            }

            $order = $orderResponse->json('data');

            if (
                !is_array($order) ||
                empty($order['id'])
            ) {
                Log::error('Duffel order response missing ID', [
                    'offer_id' => $offerId,
                    'request_id' => $orderResponse->json(
                        'meta.request_id'
                    ),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel chưa trả về mã đơn hàng hợp lệ. Cần kiểm tra lại trạng thái Order trước khi thử đặt lại.',
                ], 502);
            }

            $createdOrderId = $order['id'];

            // 20. Xác nhận trạng thái chờ thanh toán của Order.
            $awaitingPayment =
                $order['payment_status']['awaiting_payment']
                ?? false;

            if ($awaitingPayment !== true) {
                Log::warning(
                    'Duffel order is not awaiting payment',
                    [
                        'order_id' => $createdOrderId,
                        'offer_id' => $offerId,
                        'payment_status' =>
                            $order['payment_status'] ?? null,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel đã trả về Order nhưng trạng thái chưa xác nhận chờ thanh toán. Vui lòng liên hệ hỗ trợ để kiểm tra, không gửi lại yêu cầu đặt vé ngay.',
                    'order_created' => true,
                ], 502);
            }

            // 21. Lấy tổng tiền thực tế từ Order.
            // Không sử dụng giá frontend gửi lên.
            $originalAmount = (float) (
                $order['total_amount'] ?? 0
            );

            $originalCurrency = strtoupper(
                trim((string) (
                    $order['total_currency'] ?? ''
                ))
            );

            $conversion = $this->convertToVnd(
                $originalAmount,
                $originalCurrency
            );

            $totalVnd = (int) (
                $conversion['converted_amount']
            );

            if (
                $totalVnd <= 0 ||
                $totalVnd > 999999999999
            ) {
                throw new RuntimeException(
                    'Tổng tiền VND vượt giới hạn lưu trữ.'
                );
            }

            // 22. Lưu dữ liệu hành trình và tỷ giá.
            $journeyData = [
                'NguonDuLieu' => 'Duffel',

                'OfferId' => $offerId,

                'OrderId' => $createdOrderId,

                'BookingReferenceDuffel' =>
                    $order['booking_reference'] ?? null,

                'GiaGoc' =>
                    $conversion['original_amount'],

                'TienTeGoc' => $originalCurrency,

                'TongTienVND' => $totalVnd,

                'TienTe' => 'VND',

                'TyGia' =>
                    $conversion['exchange_rate'],

                'NguonTyGia' =>
                    $conversion['rate_provider'],

                'ThoiGianCapNhatTyGia' =>
                    $conversion['rate_updated_at'],

                'TyGiaDuPhong' =>
                    $conversion['is_stale'],

                'SoLuongHanhKhach' => $passengerCount,

                'DuLieuOffer' => $offer,

                'DuLieuOrder' => $order,
            ];

            // 23. Tạo mã đặt chỗ nội bộ.
            $bookingReference = $this->makeBookingReference(
                $order
            );

            $bookingData = [
                'MaNguoiDung' => $user->MaNguoiDung,

                'MaDatCho' => $bookingReference,

                'NgayDat' => now(),

                'EmailLienHe' =>
                    $contact['EmailLienHe'],

                'SDTLienHe' => $phone,

                'TrangThai' => 'ChoThanhToan',

                'TongTien' => $totalVnd,

                'TienTe' => 'VND',

                'NguonDatVe' => 'Duffel',

                'MaOfferDuffel' => $offerId,

                'MaOrderDuffel' => $createdOrderId,

                'DuLieuHanhTrinh' => json_encode(
                    $journeyData,
                    JSON_UNESCAPED_UNICODE |
                    JSON_UNESCAPED_SLASHES |
                    JSON_THROW_ON_ERROR
                ),
            ];

            // 24. Chia tổng tiền đến 2 chữ số thập phân.
            $totalCents = (int) round(
                $totalVnd * 100
            );

            $baseFareCents = intdiv(
                $totalCents,
                $passengerCount
            );

            $remainingCents = $totalCents % $passengerCount;

            // 25. Lưu DatVe và ChiTietDatVe trong transaction.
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
                    // Giữ cách tìm hồ sơ hành khách hiện tại.
                    $passengerId = DB::table('HanhKhach')
                        ->where('CCCD', $passenger['CCCD'])
                        ->value('MaHanhKhach');

                    if (!$passengerId) {
                        $passengerId = DB::table('HanhKhach')
                            ->insertGetId([
                                'MaNguoiDung' =>
                                    $user->MaNguoiDung,

                                // Ghép hai phần vào cột HoTen hiện có.
                                'HoTen' =>
                                    $passenger['HoTen'],

                                'CCCD' =>
                                    $passenger['CCCD'],

                                'NgaySinh' =>
                                    $passenger['NgaySinh'],

                                'GioiTinh' =>
                                    $passenger['GioiTinh'],

                                'QuocTich' =>
                                    $passenger['QuocTich'],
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

            // 26. Đọc lại đơn sau khi lưu thành công.
            $booking = DB::table('DatVe')
                ->where('MaDatVe', $bookingId)
                ->first();

            return response()->json([
                'success' => true,

                'message' =>
                    'Tạo đơn giữ chỗ thành công. Vui lòng tiếp tục thanh toán.',

                'data' => $booking,

                'currency_info' => [
                    'original_amount' =>
                        $conversion['original_amount'],

                    'original_currency' =>
                        $originalCurrency,

                    'converted_amount' =>
                        $totalVnd,

                    'currency' => 'VND',

                    'exchange_rate' =>
                        $conversion['exchange_rate'],

                    'rate_provider' =>
                        $conversion['rate_provider'],

                    'rate_updated_at' =>
                        $conversion['rate_updated_at'],

                    'is_stale' =>
                        $conversion['is_stale'],
                ],
            ], 201);

        } catch (Throwable $e) {
            Log::error('User booking creation failed', [
                'message' => $e->getMessage(),
                'offer_id' => $offerId,
                'order_id' => $createdOrderId,
                'user_id' => $user->MaNguoiDung,
            ]);

            if ($createdOrderId) {
                return response()->json([
                    'success' => false,
                    'order_created' => true,
                    'message' => 'Duffel đã tạo Order nhưng hệ thống chưa hoàn tất lưu dữ liệu nội bộ. Vui lòng liên hệ hỗ trợ và không gửi lại yêu cầu đặt vé ngay.',
                ], 500);
            }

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

    // 1. Lấy các đơn đặt vé thuộc tài khoản hiện tại.
    $latestPayments = DB::table('ThanhToan')
        ->select('MaDatVe')
        ->selectRaw('MAX(' . DB::connection()->getQueryGrammar()->wrap('MaThanhToan') . ') as latest_ma_thanh_toan')
        ->groupBy('MaDatVe');

    $bookings = DB::table('DatVe as dv')
        ->leftJoinSub($latestPayments, 'latest_tt', function ($join) {
            $join->on('latest_tt.MaDatVe', '=', 'dv.MaDatVe');
        })
        ->leftJoin(
            'ThanhToan as tt',
            'tt.MaThanhToan',
            '=',
            'latest_tt.latest_ma_thanh_toan'
        )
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
            'dv.DuLieuHanhTrinh',

            'tt.MaThanhToan',
            'tt.PhuongThuc as PhuongThucThanhToan',
            'tt.SoTien as SoTienThanhToan',
            'tt.TrangThai as TrangThaiThanhToan',
            'tt.MaGiaoDich as MaGiaoDichThanhToan',
            'tt.NgayThanhToan',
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
                ->join(
                    'ChiTietDatVe as ct',
                    'vdt.MaChiTiet',
                    '=',
                    'ct.MaChiTiet'
                )
                ->selectRaw('COUNT(*)')
                ->whereColumn('ct.MaDatVe', 'dv.MaDatVe'),
            'SoLuongVeDienTu'
        )
        ->orderByDesc('dv.NgayDat')
        ->orderByDesc('dv.MaDatVe')
        ->get();

    // 2. Lấy danh sách hành khách của các đơn.
    $bookingIds = $bookings->pluck('MaDatVe');

    $passengersByBooking = DB::table('ChiTietDatVe as ct')
        ->join(
            'HanhKhach as hk',
            'ct.MaHanhKhach',
            '=',
            'hk.MaHanhKhach'
        )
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

    // 3. Chuẩn hóa dữ liệu trả về frontend.
    $data = $bookings->map(function ($booking) use (
        $passengersByBooking
    ) {
        $bookingData = (array) $booking;

        $journeyJson = $bookingData['DuLieuHanhTrinh'] ?? null;

        unset($bookingData['DuLieuHanhTrinh']);

        $journeyData = json_decode(
    $journeyJson ?? '',
    true
);

$journeyData = is_array($journeyData)
    ? $journeyData
    : [];

$slices = data_get(
    $journeyData,
    'DuLieuOrder.slices',
    []
);

if (empty($slices)) {
    $slices = data_get(
        $journeyData,
        'DuLieuOffer.slices',
        []
    );
}

$bookingData['HanhTrinh'] = array_map(
    function ($slice) {
        $segments = array_values(
            array_filter($slice['segments'] ?? [], 'is_array')
        );

        $first = $segments[0] ?? [];
        $last = $segments
            ? $segments[count($segments) - 1]
            : [];

        $safeSegments = array_map(
            function ($segment) {
                return [
                    'GioKhoiHanh' =>
                        $segment['departing_at'] ?? null,

                    'GioDen' =>
                        $segment['arriving_at'] ?? null,

                    'IATADi' =>
                        $segment['origin']['iata_code'] ?? null,

                    'TenSanBayDi' =>
                        $segment['origin']['name'] ?? null,

                    'IATADen' =>
                        $segment['destination']['iata_code'] ?? null,

                    'TenSanBayDen' =>
                        $segment['destination']['name'] ?? null,

                    'TenHang' =>
                        $segment['marketing_carrier']['name']
                        ?? $segment['operating_carrier']['name']
                        ?? null,

                    'SoHieuChuyenBay' =>
                        $segment['marketing_carrier_flight_number']
                        ?? $segment['operating_carrier_flight_number']
                        ?? null,
                ];
            },
            $segments
        );

        return [
            'ThoiLuong' => $slice['duration'] ?? null,

            'GioKhoiHanh' =>
                $first['departing_at'] ?? null,

            'GioDen' =>
                $last['arriving_at'] ?? null,

            'IATADi' =>
                $first['origin']['iata_code'] ?? null,

            'TenSanBayDi' =>
                $first['origin']['name'] ?? null,

            'IATADen' =>
                $last['destination']['iata_code'] ?? null,

            'TenSanBayDen' =>
                $last['destination']['name'] ?? null,

            'CacChangBay' => $safeSegments,
        ];
    },
    array_values(array_filter($slices, 'is_array'))
);

$bookingData['ThongTinGia'] = [
    'GiaGoc' => $journeyData['GiaGoc'] ?? null,
    'TienTeGoc' => $journeyData['TienTeGoc'] ?? null,
    'TyGia' => $journeyData['TyGia'] ?? null,
];

unset($bookingData['DuLieuHanhTrinh']);

        $bookingData['HanhKhach'] =
            $passengersByBooking
                ->get($booking->MaDatVe, collect())
                ->values();

        return $bookingData;
    });

    return response()->json([
        'success' => true,
        'message' => 'Lấy lịch sử đặt vé thành công.',
        'total' => $data->count(),
        'data' => $data,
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
        ->join('ChiTietDatVe as ct', 'vdt.MaChiTiet', '=', 'ct.MaChiTiet')
        ->join('DatVe as dv', 'ct.MaDatVe', '=', 'dv.MaDatVe')
        ->leftJoin('HanhKhach as hk', 'ct.MaHanhKhach', '=', 'hk.MaHanhKhach')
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
