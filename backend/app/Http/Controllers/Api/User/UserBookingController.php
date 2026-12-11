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

    private function isValidDuffelName(string $name): bool
    {
        $name = $this->normalizeName($name);

        if ($name === '' || mb_strlen($name, 'UTF-8') > 20) {
            return false;
        }

        $excluded = ['Æ', 'æ', 'Ĳ', 'ĳ', 'Œ', 'œ', 'Þ', 'ð'];
        $characters = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);

        if ($characters === false) {
            return false;
        }

        foreach ($characters as $character) {
            if (in_array($character, [' ', '-', "'"], true)) {
                continue;
            }

            if (in_array($character, $excluded, true)) {
                return false;
            }

            $code = mb_ord($character, 'UTF-8');
            $allowed =
                ($code >= 0x0041 && $code <= 0x005A) ||
                ($code >= 0x0061 && $code <= 0x007A) ||
                ($code >= 0x00C0 && $code <= 0x00D6) ||
                ($code >= 0x00D8 && $code <= 0x00F6) ||
                ($code >= 0x00F8 && $code <= 0x00FF) ||
                ($code >= 0x0100 && $code <= 0x017F) ||
                ($code >= 0x1E00 && $code <= 0x1EFF);

            if (!$allowed) {
                return false;
            }
        }

        return true;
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

    private function prepareExchangeRate(string $currency): void
    {
        $currency = strtoupper(trim($currency));

        if ($currency === 'GBP') {
            app(CurrencyRateService::class)->getGbpVndRate();
            return;
        }

        if ($currency !== 'VND') {
            throw new RuntimeException('Đồng tiền ' . $currency . ' chưa được hỗ trợ.');
        }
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
        $user,
        array $contact,
        array $passengers,
        string $offerId,
        int $totalVnd,
        array $journeyData,
        ?string $orderId,
        string $source
    ): array {
        $passengerCount = count($passengers);
        $bookingReference = $this->makeBookingReference();

        $bookingData = [
            'MaNguoiDung' => $user->MaNguoiDung,
            'MaDatCho' => $bookingReference,
            'NgayDat' => now(),
            'EmailLienHe' => $contact['EmailLienHe'],
            'SDTLienHe' => $contact['SDTLienHe'],
            // Đơn nội bộ ở trạng thái chờ thanh toán nội bộ; không phải Order HOLD.
            'TrangThai' => 'ChoThanhToan',
            'TongTien' => $totalVnd,
            'TienTe' => 'VND',
            'NguonDatVe' => $source,
            'MaOfferDuffel' => $offerId,
            'MaOrderDuffel' => $orderId,
            'DuLieuHanhTrinh' => json_encode(
                $journeyData,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
        ];

        $totalCents = (int) round($totalVnd * 100);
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

        $booking = DB::table('DatVe')->where('MaDatVe', $bookingId)->first();

        return [
            'booking' => $booking,
            'booking_id' => $bookingId,
            'booking_reference' => $bookingReference,
        ];
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json(['success' => false, 'message' => 'Bạn không có quyền đặt vé.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'offer_id' => 'required|string|max:255',
            'passengers' => 'required|array|min:1|max:9',
            'passenger_count' => 'sometimes|integer|min:1|max:9',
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

        $offerId = trim($request->input('offer_id'));
        $passengers = $request->input('passengers');
        $passengerCount = count($passengers);

        if ($request->filled('passenger_count') && (int) $request->input('passenger_count') !== $passengerCount) {
            return response()->json(['success' => false, 'message' => 'Số lượng hành khách không khớp với danh sách.'], 422);
        }

        $contact = $request->input('contact');
        $contact['EmailLienHe'] = trim($contact['EmailLienHe']);
        $phone = $this->normalizePhone($contact['SDTLienHe']);

        if (!$phone) {
            return response()->json(['success' => false, 'message' => 'Số điện thoại liên hệ không hợp lệ.'], 422);
        }
        $contact['SDTLienHe'] = $phone;

        foreach ($passengers as &$passenger) {
            $passenger['FamilyName'] = $this->normalizeName($passenger['FamilyName']);
            $passenger['GivenName'] = $this->normalizeName($passenger['GivenName']);
            $passenger['CCCD'] = trim($passenger['CCCD']);
            $passenger['QuocTich'] = trim($passenger['QuocTich']);
            $passenger['HoTen'] = trim($passenger['FamilyName'] . ' ' . $passenger['GivenName']);
        }
        unset($passenger);

        foreach ($passengers as $index => $passenger) {
            if (!$this->isValidPassengerName($passenger['FamilyName']) || !$this->isValidPassengerName($passenger['GivenName'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Họ hoặc tên hành khách không đúng định dạng.',
                    'invalid_passenger' => $index + 1,
                ], 422);
            }
        }

        $identities = array_map(fn ($p) => strtoupper($p['CCCD']), $passengers);
        if (count($identities) !== count(array_unique($identities))) {
            return response()->json(['success' => false, 'message' => 'Số CCCD/hộ chiếu không được trùng nhau.'], 422);
        }

        $nameKeys = array_map(
            fn ($p) => mb_strtolower($p['FamilyName'] . '|' . $p['GivenName'], 'UTF-8'),
            $passengers
        );
        if (count($nameKeys) !== count(array_unique($nameKeys))) {
            return response()->json(['success' => false, 'message' => 'Có hành khách trùng cả họ và tên.'], 422);
        }

        $existingBooking = DB::table('DatVe')
            ->where('MaNguoiDung', $user->MaNguoiDung)
            ->where('MaOfferDuffel', $offerId)
            ->where('TrangThai', 'ChoThanhToan')
            ->exists();

        if ($existingBooking) {
            return response()->json(['success' => false, 'message' => 'Bạn đã có yêu cầu đặt chỗ cho Offer này.'], 409);
        }

        $token = config('services.duffel.token');
        $baseUrl = rtrim(config('services.duffel.base_url') ?? '', '/');

        if (!$token || !$baseUrl) {
            return response()->json(['success' => false, 'message' => 'Chưa cấu hình Duffel API.'], 500);
        }

        $orderRequestStarted = false;

        try {
            $client = Http::withToken($token)
                ->acceptJson()
                ->withHeaders(['Duffel-Version' => 'v2'])
                ->connectTimeout(10)
                ->timeout(30);

            // Đọc Offer mới nhất ngay trước khi tạo HOLD.
            $offerResponse = $client->get($baseUrl . '/air/offers/' . rawurlencode($offerId));

            if (!$offerResponse->successful()) {
                $duffelErrors = $offerResponse->json('errors') ?? [];
                $noLongerAvailable = collect($duffelErrors)->contains(function ($error) {
                    if (!is_array($error)) {
                        return false;
                    }

                    $code = strtolower((string) ($error['code'] ?? ''));
                    $title = strtolower((string) ($error['title'] ?? ''));
                    $message = strtolower((string) ($error['message'] ?? ''));

                    return $code === 'offer_no_longer_available'
                        || str_contains($title, 'offer is no longer available')
                        || str_contains($message, 'offer is no longer available');
                });

                if ($noLongerAvailable) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                        'message' => 'Offer không còn khả dụng. Vui lòng tìm chuyến mới; DVMB Air không dùng bản sao chuyến bay để tạo đơn thanh toán.',
                    ], 409);
                }

                Log::warning('Duffel get offer failed', [
                    'status' => $offerResponse->status(),
                    'offer_id' => $offerId,
                    'errors' => $offerResponse->json('errors'),
                    'request_id' => $offerResponse->json('meta.request_id'),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Không thể xác minh chuyến bay với Duffel. Vui lòng thử lại.',
                    'duffel_status' => $offerResponse->status(),
                ], 502);
            }

            $offer = $offerResponse->json('data');

            if (!is_array($offer) || empty($offer['id']) || $offer['id'] !== $offerId) {
                return response()->json(['success' => false, 'message' => 'Duffel không trả về thông tin chuyến bay hợp lệ.'], 502);
            }

            if (!empty($offer['expires_at'])) {
                try {
                    $expiresAt = Carbon::parse($offer['expires_at']);
                } catch (Throwable $e) {
                    return response()->json(['success' => false, 'message' => 'Không xác định được thời hạn Offer.'], 502);
                }

                if ($expiresAt->isPast()) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                        'message' => 'Offer đã hết hạn. Vui lòng tìm chuyến mới.',
                    ], 409);
                }
            }

            $latestCurrency = strtoupper(trim((string) ($offer['total_currency'] ?? '')));
            if ($latestCurrency === '') {
                return response()->json(['success' => false, 'message' => 'Duffel không trả về loại tiền tệ hợp lệ.'], 502);
            }
            $this->prepareExchangeRate($latestCurrency);

            if (!empty($offer['expires_at'])) {
                try {
                    // Tránh gửi HOLD khi Offer chỉ còn vài giây hiệu lực.
                    if (Carbon::parse($offer['expires_at'])->lessThanOrEqualTo(now()->addSeconds(15))) {
                        return response()->json([
                            'success' => false,
                            'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                            'message' => 'Offer sắp hết hạn. Vui lòng tìm chuyến mới để tránh tạo đơn lỗi.',
                        ], 409);
                    }
                } catch (Throwable $e) {
                    return response()->json(['success' => false, 'message' => 'Không xác định được thời hạn Offer.'], 502);
                }
            }

            $paymentRequirements = $offer['payment_requirements'] ?? [];
            if (($paymentRequirements['requires_instant_payment'] ?? true) === true) {
                return response()->json([
                    'success' => false,
                    'message' => 'Chuyến bay yêu cầu thanh toán ngay, không hỗ trợ tạo đơn HOLD.',
                ], 422);
            }

            if (!empty($paymentRequirements['payment_required_by'])) {
                try {
                    if (Carbon::parse($paymentRequirements['payment_required_by'])->isPast()) {
                        return response()->json([
                            'success' => false,
                            'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                            'message' => 'Thời hạn sử dụng Offer đã hết. Vui lòng tìm chuyến mới.',
                        ], 409);
                    }
                } catch (Throwable $e) {
                    return response()->json(['success' => false, 'message' => 'Không xác định được thời hạn thanh toán của Offer.'], 502);
                }
            }

            if (($offer['passenger_identity_documents_required'] ?? false) === true) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'PASSPORT_DOCUMENT_REQUIRED',
                    'message' => 'Offer yêu cầu thông tin hộ chiếu chưa có trong biểu mẫu hiện tại.',
                ], 422);
            }

            $currency = strtoupper(trim((string) ($offer['total_currency'] ?? '')));
            if ($currency === '') {
                return response()->json(['success' => false, 'message' => 'Duffel không trả về loại tiền tệ hợp lệ.'], 502);
            }
            if (!in_array($currency, ['GBP', 'VND'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Đồng tiền ' . $currency . ' chưa được hỗ trợ để tạo HOLD.',
                ], 422);
            }

            $offerPassengers = $offer['passengers'] ?? [];
            if (!is_array($offerPassengers) || count($offerPassengers) !== $passengerCount) {
                return response()->json(['success' => false, 'message' => 'Số lượng hành khách của Offer không khớp.'], 409);
            }

            $duffelPassengerIds = [];
            foreach (array_values($offerPassengers) as $offerPassenger) {
                $id = trim((string) ($offerPassenger['id'] ?? ''));
                if ($id === '' || !str_starts_with($id, 'pas_') || ($offerPassenger['type'] ?? null) !== 'adult') {
                    return response()->json(['success' => false, 'message' => 'ID hoặc loại hành khách từ Duffel không hợp lệ.'], 409);
                }
                $duffelPassengerIds[] = $id;
            }

            if (count($duffelPassengerIds) !== count(array_unique($duffelPassengerIds))) {
                return response()->json(['success' => false, 'message' => 'ID hành khách từ Duffel bị trùng.'], 409);
            }

            $departureAt = data_get($offer, 'slices.0.segments.0.departing_at');
            if (!$departureAt) {
                return response()->json(['success' => false, 'message' => 'Offer không có ngày khởi hành hợp lệ.'], 502);
            }
            $departureDate = Carbon::parse($departureAt)->startOfDay();

            $duffelPassengers = [];
            foreach ($passengers as $index => $passenger) {
                $familyName = $this->normalizeName(Str::ascii($passenger['FamilyName'], 'vi'));
                $givenName = $this->normalizeName(Str::ascii($passenger['GivenName'], 'vi'));

                if (!$this->isValidDuffelName($familyName) || !$this->isValidDuffelName($givenName)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Họ hoặc tên chưa đúng định dạng Duffel. Hãy đối chiếu giấy tờ đi lại.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }

                $birthDate = Carbon::createFromFormat('Y-m-d', $passenger['NgaySinh'])->startOfDay();
                if ($birthDate->greaterThanOrEqualTo($departureDate) || $birthDate->diffInYears($departureDate) < 18) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Luồng đặt vé hiện chỉ hỗ trợ hành khách từ đủ 18 tuổi tại ngày khởi hành.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }

                $gender = mb_strtolower(trim($passenger['GioiTinh']), 'UTF-8');
                $isMale = in_array($gender, ['nam', 'male', 'm'], true);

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

            // POST /air/orders không tự retry: tránh tạo hai Order khi request timeout.
            $orderRequestStarted = true;
            $orderResponse = $client->post($baseUrl . '/air/orders', [
                'data' => [
                    'type' => 'hold',
                    'selected_offers' => [$offerId],
                    'passengers' => $duffelPassengers,
                ],
            ]);
            // Đã nhận HTTP response: từ đây phân loại được kết quả, không còn là timeout mơ hồ.
            $orderRequestStarted = false;

            if (!$orderResponse->successful()) {
                $errors = $orderResponse->json('errors') ?? [];
                $noLongerAvailable = collect($errors)->contains(function ($error) {
                    if (!is_array($error)) {
                        return false;
                    }

                    $code = strtolower((string) ($error['code'] ?? ''));
                    $title = strtolower((string) ($error['title'] ?? ''));
                    $message = strtolower((string) ($error['message'] ?? ''));

                    return $code === 'offer_no_longer_available'
                        || str_contains($title, 'offer is no longer available')
                        || str_contains($message, 'offer is no longer available');
                });

                Log::warning('Duffel create order failed', [
                    'status' => $orderResponse->status(),
                    'offer_id' => $offerId,
                    'errors' => $errors,
                    'request_id' => $orderResponse->json('meta.request_id'),
                ]);

                if ($orderResponse->status() >= 500) {
                    return response()->json([
                        'success' => false,
                        'order_created' => true,
                        'message' => 'Duffel trả lỗi máy chủ sau khi nhận yêu cầu HOLD. Chưa thể xác định Order có được tạo hay không; không gửi lại yêu cầu trước khi đối soát.',
                    ], 502);
                }

                if ($noLongerAvailable) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'OFFER_NO_LONGER_AVAILABLE',
                        'message' => 'Offer không còn khả dụng. DVMB Air chưa tạo HOLD cho Offer này.',
                    ], 409);
                }

                $messages = collect($errors)->map(function ($error) {
                    if (is_string($error)) {
                        return $error;
                    }
                    if (!is_array($error)) {
                        return null;
                    }
                    return implode(': ', array_filter([
                        $error['title'] ?? null,
                        $error['message'] ?? null,
                    ], fn ($value) => is_string($value) && trim($value) !== ''));
                })->filter()->values()->all();

                return response()->json([
                    'success' => false,
                    'message' => 'Duffel từ chối yêu cầu tạo đơn. Vui lòng kiểm tra thông tin và thử lại.',
                    'errors' => $messages,
                ], $orderResponse->status() === 422 ? 422 : 502);
            }

            $order = $orderResponse->json('data');
            if (!is_array($order) || empty($order['id'])) {
                return response()->json([
                    'success' => false,
                    'order_created' => true,
                    'message' => 'Duffel đã nhận yêu cầu nhưng chưa trả về mã Order hợp lệ. Không gửi lại yêu cầu; cần đối soát trạng thái với Duffel.',
                ], 502);
            }

            $createdOrderId = $order['id'];
            if (($order['payment_status']['awaiting_payment'] ?? false) !== true) {
                return response()->json([
                    'success' => false,
                    'order_created' => true,
                    'message' => 'Duffel đã tạo Order nhưng chưa xác nhận trạng thái chờ thanh toán. Không gửi lại yêu cầu đặt vé.',
                ], 502);
            }

            $conversion = $this->convertToVnd(
                (float) ($order['total_amount'] ?? 0),
                strtoupper(trim((string) ($order['total_currency'] ?? '')))
            );
            $totalVnd = (int) $conversion['converted_amount'];

            if ($totalVnd <= 0 || $totalVnd > 999999999999) {
                throw new RuntimeException('Tổng tiền VND vượt giới hạn lưu trữ.');
            }

            $journeyData = [
                'LoaiDuLieu' => 'DuffelOrder',
                'NguonDuLieu' => 'Duffel',
                'DaXacMinhGia' => true,
                'OfferId' => $offerId,
                'OrderId' => $createdOrderId,
                'BookingReferenceDuffel' => $order['booking_reference'] ?? null,
                'GiaGoc' => $conversion['original_amount'],
                'TienTeGoc' => $conversion['original_currency'],
                'TongTienVND' => $totalVnd,
                'TienTe' => 'VND',
                'TyGia' => $conversion['exchange_rate'],
                'NguonTyGia' => $conversion['rate_provider'],
                'ThoiGianCapNhatTyGia' => $conversion['rate_updated_at'],
                'TyGiaDuPhong' => $conversion['is_stale'],
                'SoLuongHanhKhach' => $passengerCount,
                'DuLieuOffer' => $offer,
                'DuLieuOrder' => $order,
            ];

            $saved = $this->saveBooking(
                $user,
                $contact,
                $passengers,
                $offerId,
                $totalVnd,
                $journeyData,
                $createdOrderId,
                'Duffel'
            );

            return response()->json([
                'success' => true,
                'internal_only' => false,
                'message' => 'Tạo đơn giữ chỗ thành công. Duffel đã xác nhận Order đang chờ thanh toán.',
                'data' => $saved['booking'],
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
        } catch (Throwable $e) {
            Log::error('User booking creation failed', [
                'message' => $e->getMessage(),
                'offer_id' => $offerId,
                'user_id' => $user->MaNguoiDung,
            ]);

            return response()->json([
                'success' => false,
                'order_created' => $orderRequestStarted,
                'message' => $orderRequestStarted
                    ? 'Không xác định được kết quả gửi yêu cầu HOLD tới Duffel. Không bấm đặt lại để tránh tạo Order trùng; cần đối soát Order với Duffel trước.'
                    : ($e instanceof RuntimeException
                        ? $e->getMessage()
                        : 'Không thể hoàn tất xác minh Offer với Duffel.'),
            ], $orderRequestStarted ? 502 : 422);
        }
    }

    public function bookings(Request $request)
    {
        $user = $request->user();

        if (!$user || $user->VaiTro !== 'KhachHang') {
            return response()->json(['success' => false, 'message' => 'Bạn không có quyền truy cập chức năng này.'], 403);
        }

        $latestPayments = DB::table('ThanhToan')
            ->select('MaDatVe')
            ->selectRaw('MAX(' . DB::connection()->getQueryGrammar()->wrap('MaThanhToan') . ') as latest_ma_thanh_toan')
            ->groupBy('MaDatVe');

        $bookings = DB::table('DatVe as dv')
            ->leftJoinSub($latestPayments, 'latest_tt', fn ($join) => $join->on('latest_tt.MaDatVe', '=', 'dv.MaDatVe'))
            ->leftJoin('ThanhToan as tt', 'tt.MaThanhToan', '=', 'latest_tt.latest_ma_thanh_toan')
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
            ->selectSub(DB::table('booking_cancellations')->select('id')->whereColumn('booking_id', 'dv.MaDatVe')->orderByDesc('id')->limit(1), 'CancellationId')
            ->selectSub(DB::table('booking_cancellations')->select('status')->whereColumn('booking_id', 'dv.MaDatVe')->orderByDesc('id')->limit(1), 'CancellationStatus')
            ->selectSub(DB::table('booking_cancellations')->select('refund_amount')->whereColumn('booking_id', 'dv.MaDatVe')->orderByDesc('id')->limit(1), 'CancellationRefundAmount')
            ->selectSub(DB::table('booking_cancellations')->select('refund_currency')->whereColumn('booking_id', 'dv.MaDatVe')->orderByDesc('id')->limit(1), 'CancellationRefundCurrency')
            ->selectSub(DB::table('booking_cancellations')->select('refund_to')->whereColumn('booking_id', 'dv.MaDatVe')->orderByDesc('id')->limit(1), 'CancellationRefundTo')
            ->selectSub(DB::table('booking_cancellations')->select('expires_at')->whereColumn('booking_id', 'dv.MaDatVe')->orderByDesc('id')->limit(1), 'CancellationExpiresAt')
            ->selectSub(DB::table('booking_refund_requests')->select('status')->whereColumn('booking_id', 'dv.MaDatVe')->orderByDesc('id')->limit(1), 'RefundStatus')
            ->selectSub(DB::table('VeDienTu as vdt')->join('ChiTietDatVe as ct', 'vdt.MaChiTiet', '=', 'ct.MaChiTiet')->selectRaw('COUNT(*)')->whereColumn('ct.MaDatVe', 'dv.MaDatVe'), 'SoLuongVeDienTu')
            ->orderByDesc('dv.NgayDat')
            ->orderByDesc('dv.MaDatVe')
            ->get();

        $bookingIds = $bookings->pluck('MaDatVe');

        $passengersByBooking = DB::table('ChiTietDatVe as ct')
            ->join('HanhKhach as hk', 'ct.MaHanhKhach', '=', 'hk.MaHanhKhach')
            ->whereIn('ct.MaDatVe', $bookingIds)
            ->select(['ct.MaDatVe', 'hk.MaHanhKhach', 'hk.HoTen', 'hk.NgaySinh', 'hk.GioiTinh', 'hk.QuocTich'])
            ->get()
            ->groupBy('MaDatVe');

        $data = $bookings->map(function ($booking) use ($passengersByBooking) {
            $item = (array) $booking;
            $journey = json_decode((string) ($item['DuLieuHanhTrinh'] ?? ''), true);
            unset($item['DuLieuHanhTrinh']);
            $journey = is_array($journey) ? $journey : [];

            $slices = data_get($journey, 'DuLieuOrder.slices', []);
            if (!$slices) {
                $slices = data_get($journey, 'DuLieuOffer.slices', []);
            }

            $item['HanhTrinh'] = array_map(function ($slice) {
                $segments = array_values(array_filter($slice['segments'] ?? [], 'is_array'));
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
                        'TenHang' => $segment['marketing_carrier']['name'] ?? $segment['operating_carrier']['name'] ?? null,
                        'SoHieuChuyenBay' => $segment['marketing_carrier_flight_number'] ?? $segment['operating_carrier_flight_number'] ?? null,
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
            $item['DaXacMinhGia'] = !$isInternal && (($journey['DaXacMinhGia'] ?? false) === true);
            $item['TrangThaiXacMinh'] = $isInternal ? 'ChoXacNhan' : 'DaXacMinh';
            $item['CoTheThanhToan'] = !$isInternal && !empty($item['MaOrderDuffel']);

            $item['HanhKhach'] = $passengersByBooking->get($booking->MaDatVe, collect())->values();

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
            return response()->json(['success' => false, 'message' => 'Bạn không có quyền truy cập chức năng này.'], 403);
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
