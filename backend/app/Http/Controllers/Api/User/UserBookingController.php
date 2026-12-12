<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            && preg_match(
                "/^[\\p{L}\\p{M}]+(?:[ '\\-][\\p{L}\\p{M}]+)*$/u",
                $name
            ) === 1;
    }

    private function toDuffelName(string $name): string
    {
        $ascii = Str::ascii($this->normalizeName($name));
        $ascii = strtoupper($ascii);
        $ascii = preg_replace("/[^A-Z0-9\\s'-]/", ' ', $ascii) ?? '';

        return trim(preg_replace('/\\s+/', ' ', $ascii) ?? '');
    }

    private function isValidDuffelName(string $name): bool
    {
        return $name !== ''
            && mb_strlen($name, 'UTF-8') <= 20
            && preg_match(
                "/^[A-Z0-9]+(?:[ '\\-][A-Z0-9]+)*$/",
                $name
            ) === 1;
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

        return preg_match('/^\\+[1-9][0-9]{7,14}$/', $phone)
            ? $phone
            : null;
    }

    private function getSnapshotSigningKey(): ?string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            return null;
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return ($decoded === false || $decoded === '')
                ? null
                : $decoded;
        }

        return $key;
    }

    /**
     * Xác minh snapshot được DuffelFlightController ký HMAC-SHA256.
     * Snapshot chỉ xác minh báo giá DVMB đã hiển thị.
     * Không chứng minh hãng còn chỗ và không tạo giữ chỗ.
     */
    private function verifySnapshotToken(
        string $token,
        string $offerId
    ): ?array {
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
            $payload = json_decode(
                $json,
                true,
                512,
                JSON_THROW_ON_ERROR
            );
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

        if ($passengerCount < 1) {
            throw new RuntimeException('Đơn đặt vé phải có ít nhất một hành khách.');
        }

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
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES |
                JSON_THROW_ON_ERROR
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
            $id = DB::table('DatVe')->insertGetId(
                $bookingData,
                'MaDatVe'
            );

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

                $fareCents = $baseFareCents
                    + ($index < $remainingCents ? 1 : 0);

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

        $booking = DB::table('DatVe')
            ->where('MaDatVe', $bookingId)
            ->first();

        if (!$booking) {
            throw new RuntimeException('Không thể đọc lại đơn đặt vé vừa tạo.');
        }

        return $booking;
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
            'snapshot_token' => 'required|string|max:20000',
            'passengers' => 'required|array|min:1|max:9',
            'passenger_count' => 'required|integer|min:1|max:9',
            'confirm_duffel_names' => 'required|accepted',
            'passengers.*.FamilyName' => 'required|string|max:20',
            'passengers.*.GivenName' => 'required|string|max:20',
            'passengers.*.CCCD' => 'required|string|max:20',
            'passengers.*.NgaySinh' => 'required|date_format:Y-m-d|before:today',
            'passengers.*.GioiTinh' => 'required|in:Nam,Nữ,male,female,m,f',
            'passengers.*.QuocTich' => 'required|string|max:50',
            'contact' => 'required|array',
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
                'error_code' => 'OFFER_PASSENGER_MISMATCH',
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
                'message' => 'Dữ liệu báo giá không hợp lệ hoặc chữ ký không chính xác. Vui lòng tìm chuyến mới.',
            ], 409);
        }

        if ((int) ($snapshot['passenger_count'] ?? 0) !== $passengerCount) {
            return response()->json([
                'success' => false,
                'error_code' => 'OFFER_PASSENGER_MISMATCH',
                'message' => 'Số lượng hành khách không khớp với báo giá chuyến bay.',
            ], 409);
        }

        if (
            (int) ($snapshot['snapshot_expires_at'] ?? 0)
            <= now()->timestamp
        ) {
            return response()->json([
                'success' => false,
                'error_code' => 'OFFER_SNAPSHOT_EXPIRED',
                'message' => 'Báo giá đã hết thời hạn. Vui lòng tìm chuyến mới.',
            ], 409);
        }

        $snapshotCurrency = strtoupper(trim(
            (string) ($snapshot['TienTeGoc'] ?? '')
        ));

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
                'message' => 'Snapshot không có dữ liệu giá hợp lệ.',
            ], 409);
        }

        $totalVnd = (int) round((float) $snapshotVnd);

        if ($totalVnd <= 0 || $totalVnd > 999999999999) {
            return response()->json([
                'success' => false,
                'error_code' => 'OFFER_PRICE_INVALID',
                'message' => 'Tổng tiền VND không hợp lệ.',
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

        foreach ($passengers as &$passenger) {
            $passenger['FamilyName'] = $this->normalizeName(
                $passenger['FamilyName']
            );

            $passenger['GivenName'] = $this->normalizeName(
                $passenger['GivenName']
            );

            $passenger['CCCD'] = trim($passenger['CCCD']);
            $passenger['QuocTich'] = trim($passenger['QuocTich']);

            $passenger['HoTen'] = trim(
                $passenger['FamilyName'] . ' ' . $passenger['GivenName']
            );

            if (
                !$this->isValidPassengerName($passenger['FamilyName']) ||
                !$this->isValidPassengerName($passenger['GivenName'])
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Họ hoặc tên hành khách không đúng định dạng.',
                ], 422);
            }

            $familyNameDuffel = $this->toDuffelName(
                $passenger['FamilyName']
            );

            $givenNameDuffel = $this->toDuffelName(
                $passenger['GivenName']
            );

            if (
                !$this->isValidDuffelName($familyNameDuffel) ||
                !$this->isValidDuffelName($givenNameDuffel)
            ) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'PASSENGER_NAME_NOT_SUPPORTED',
                    'message' => 'Không thể chuyển họ tên sang định dạng Latin hợp lệ.',
                ], 422);
            }

            $passenger['FamilyNameDuffel'] = $familyNameDuffel;
            $passenger['GivenNameDuffel'] = $givenNameDuffel;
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

        try {
            $slices = $snapshot['HanhTrinh'] ?? [];

            if (!is_array($slices) || count($slices) === 0) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_ITINERARY_INVALID',
                    'message' => 'Snapshot không có thông tin hành trình hợp lệ.',
                ], 409);
            }

            $departureAt = data_get(
                $slices,
                '0.segments.0.departing_at'
            );

            if (!$departureAt) {
                return response()->json([
                    'success' => false,
                    'error_code' => 'OFFER_ITINERARY_INVALID',
                    'message' => 'Không xác định được ngày khởi hành.',
                ], 409);
            }

            $departureDate = Carbon::parse($departureAt)->startOfDay();

            foreach ($passengers as $index => $passenger) {
                $birthDate = Carbon::createFromFormat(
                    'Y-m-d',
                    $passenger['NgaySinh']
                )->startOfDay();

                if (
                    $birthDate->greaterThanOrEqualTo($departureDate)
                ) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'PASSENGER_AGE_INVALID',
                        'message' => 'Ngày sinh hành khách không hợp lệ tại ngày khởi hành.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }

                $age = $birthDate->diffInYears($departureDate);

                if ($age < 18 || $age > 120) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'PASSENGER_AGE_INVALID',
                        'message' => 'Luồng đặt vé hiện chỉ hỗ trợ hành khách từ đủ 18 đến 120 tuổi tại ngày khởi hành.',
                        'invalid_passenger' => $index + 1,
                    ], 422);
                }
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
                    'message' => 'Bạn đã có yêu cầu đặt chỗ chưa thanh toán cho chuyến này.',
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
                'NguonDuLieu' => 'DuffelOfferSnapshot',
                'DaXacMinhGia' => true,
                'DaXacNhanHang' => false,
                'DaGiuCho' => false,
                'OfferId' => $offerId,
                'OrderId' => null,
                'GiaGoc' => round((float) $snapshotAmount, 2),
                'TienTeGoc' => $snapshotCurrency,
                'TongTienVND' => $totalVnd,
                'TienTe' => 'VND',
                'TyGia' => $snapshot['TyGia'] ?? null,
                'NguonTyGia' => $snapshot['NguonTyGia'] ?? null,
                'ThoiGianCapNhatTyGia' => $snapshot['ThoiGianCapNhatTyGia'] ?? null,
                'TyGiaDuPhong' => (bool) ($snapshot['TyGiaDuPhong'] ?? false),
                'SoLuongHanhKhach' => $passengerCount,
                'XacMinhGiaLuc' => now()->toIso8601String(),
                'SnapshotExpiresAt' => (int) $snapshot['snapshot_expires_at'],
                'HanhKhachDuffel' => $duffelNameData,
                'DuLieuOffer' => [
                    'id' => $offerId,
                    'total_amount' => (string) $snapshotAmount,
                    'total_currency' => $snapshotCurrency,
                    'slices' => $slices,
                ],
            ];

            $savedBooking = $this->saveBooking(
                $user,
                $contact,
                $passengers,
                $offerId,
                $totalVnd,
                $journeyData
            );

            Log::info('Internal booking created from signed snapshot', [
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
                'message' => 'Đã tạo yêu cầu đặt chỗ nội bộ theo báo giá đã ký. Hãng chưa xác nhận chuyến và DVMB chưa giữ chỗ.',
                'data' => $this->publicBookingData($savedBooking),
                'currency_info' => [
                    'original_amount' => round((float) $snapshotAmount, 2),
                    'original_currency' => $snapshotCurrency,
                    'converted_amount' => $totalVnd,
                    'currency' => 'VND',
                    'exchange_rate' => $snapshot['TyGia'] ?? null,
                    'rate_provider' => $snapshot['NguonTyGia'] ?? null,
                    'rate_updated_at' => $snapshot['ThoiGianCapNhatTyGia'] ?? null,
                    'is_stale' => (bool) ($snapshot['TyGiaDuPhong'] ?? false),
                ],
            ], 201);

        } catch (RuntimeException $e) {
            Log::warning('Internal booking validation failed', [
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
                'message' => 'Không thể tạo yêu cầu đặt chỗ nội bộ.',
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
                fn ($join) => $join->on(
                    'latest_tt.MaDatVe',
                    '=',
                    'dv.MaDatVe'
                )
            )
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

        $data = $bookings->map(function ($booking) use (
            $passengersByBooking
        ) {
            $item = (array) $booking;

            $journey = json_decode(
                (string) ($item['DuLieuHanhTrinh'] ?? ''),
                true
            );

            unset($item['DuLieuHanhTrinh']);

            $journey = is_array($journey) ? $journey : [];

            $isInternal = (
                $journey['LoaiDuLieu'] ?? ''
            ) === 'YeuCauDatChoNoiBo';

            $slices = data_get(
                $journey,
                'DuLieuOrder.slices',
                []
            );

            if (!$slices) {
                $slices = data_get(
                    $journey,
                    'DuLieuOffer.slices',
                    []
                );
            }

            $item['HanhTrinh'] = array_map(function ($slice) {
                $segments = array_values(array_filter(
                    $slice['segments'] ?? [],
                    'is_array'
                ));

                $first = $segments[0] ?? [];
                $last = $segments
                    ? $segments[count($segments) - 1]
                    : [];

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
            $item['DaXacMinhGia'] = (
                $journey['DaXacMinhGia'] ?? false
            ) === true;

            $item['TrangThaiXacMinh'] = $isInternal
                ? 'DaXacMinhGia_ChoHangXacNhan'
                : 'DaXacMinh';

            $item['DaXacNhanHang'] = (
                $journey['DaXacNhanHang'] ?? false
            ) === true;

            $item['DaGiuCho'] = (
                $journey['DaGiuCho'] ?? false
            ) === true;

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
                'dv.MaDatVe',
                'dv.MaDatCho',
                'dv.TongTien',
                'dv.TienTe',
                'dv.TrangThai as TrangThaiDatVe',
                'dv.DuLieuHanhTrinh',
                'hk.HoTen',
            ])
            ->orderByDesc('vdt.NgayPhatHanh')
            ->orderByDesc('vdt.MaVe')
            ->get()
            ->map(function ($ticket) {
                $journey = json_decode(
                    (string) $ticket->DuLieuHanhTrinh,
                    true
                );

                $journey = is_array($journey) ? $journey : [];

                $slices = data_get(
                    $journey,
                    'DuLieuOrder.slices',
                    []
                );

                if (!$slices) {
                    $slices = data_get(
                        $journey,
                        'DuLieuOffer.slices',
                        []
                    );
                }

                $ticket->HanhTrinh = array_map(
                    function ($slice) {
                        $segments = array_values(array_filter(
                            $slice['segments'] ?? [],
                            'is_array'
                        ));

                        $first = $segments[0] ?? [];
                        $last = $segments
                            ? $segments[count($segments) - 1]
                            : [];

                        return [
                            'GioKhoiHanh' => $first['departing_at'] ?? null,
                            'GioDen' => $last['arriving_at'] ?? null,
                            'IATADi' => $first['origin']['iata_code'] ?? null,
                            'TenSanBayDi' => $first['origin']['name'] ?? null,
                            'IATADen' => $last['destination']['iata_code'] ?? null,
                            'TenSanBayDen' => $last['destination']['name'] ?? null,
                            'CacChangBay' => array_map(
                                function ($segment) {
                                    return [
                                        'GioKhoiHanh' => $segment['departing_at'] ?? null,
                                        'GioDen' => $segment['arriving_at'] ?? null,
                                        'IATADi' => $segment['origin']['iata_code'] ?? null,
                                        'IATADen' => $segment['destination']['iata_code'] ?? null,
                                        'TenHang' => $segment['marketing_carrier']['name']
                                            ?? $segment['operating_carrier']['name']
                                            ?? null,
                                        'SoHieuChuyenBay' => $segment['marketing_carrier_flight_number']
                                            ?? $segment['operating_carrier_flight_number']
                                            ?? null,
                                    ];
                                },
                                $segments
                            ),
                        ];
                    },
                    array_values(array_filter($slices, 'is_array'))
                );

                unset($ticket->DuLieuHanhTrinh);

                $ticket->LoaiVe = (
                    $journey['LoaiDuLieu'] ?? ''
                ) === 'YeuCauDatChoNoiBo'
                    ? 'XacNhanDatChoNoiBoDVMB'
                    : 'VeDienTu';

                return $ticket;
            });

        // QR xác nhận nội bộ là một bản ghi trên toàn đơn, không phải một vé hãng theo từng khách.
        $qrConfirmations = DB::table('QRXacNhanDatVe as qr')
            ->join('DatVe as dv', 'dv.MaDatVe', '=', 'qr.MaDatVe')
            ->where('dv.MaNguoiDung', $user->MaNguoiDung)
            ->where('dv.NguonDatVe', 'DVMB_NOI_BO')
            ->select([
                'qr.MaQR',
                'qr.MaDatVe',
                'qr.MaXacNhan',
                'qr.DuLieuQR',
                'qr.NgayPhatHanh',
                'dv.MaDatCho',
                'dv.TongTien',
                'dv.TienTe',
                'dv.TrangThai as TrangThaiDatVe',
            ])
            ->orderByDesc('qr.NgayPhatHanh')
            ->get()
            ->map(function ($confirmation) {
                $envelope = json_decode((string) $confirmation->DuLieuQR, true);
                $data = is_array($envelope) && is_array($envelope['data'] ?? null)
                    ? $envelope['data']
                    : [];

                $confirmation->DuLieuXacNhan = $data;
                $confirmation->LoaiVe = 'XacNhanDatChoNoiBoDVMB';
                $confirmation->SoVe = $confirmation->MaXacNhan;
                $confirmation->TrangThai = $confirmation->TrangThaiDatVe;
                $confirmation->HoTen = $data['booker_name'] ?? null;

                return $confirmation;
            });

        $allTickets = collect($tickets)
            ->merge($qrConfirmations)
            ->sortByDesc('NgayPhatHanh')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Lấy danh sách vé và QR xác nhận đặt chỗ thành công.',
            'total' => $allTickets->count(),
            'data' => $allTickets,
        ]);
    }
}
