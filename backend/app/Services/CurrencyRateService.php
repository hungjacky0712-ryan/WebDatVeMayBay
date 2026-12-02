<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use Carbon\Carbon;

class CurrencyRateService
{
    private const CACHE_KEY = 'currency_rate_gbp_vnd';

    /**
     * Lấy tỷ giá GBP/VND.
     * Cache 20 giờ để tránh gọi API liên tục.
     */
    public function getGbpVndRate(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if ($cached && !empty($cached['fetched_at'])) {
            try {
                $fetchedAt = Carbon::parse($cached['fetched_at']);

                if ($fetchedAt->greaterThan(now()->subHours(20))) {
                    return $cached;
                }
            } catch (Throwable $e) {
                $cached = null;
            }
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(5)
                ->timeout(10)
                ->get('https://open.er-api.com/v6/latest/GBP');

            if (!$response->successful()) {
                throw new RuntimeException(
                    'Không thể kết nối dịch vụ tỷ giá.'
                );
            }

            $data = $response->json();

            if (
                ($data['result'] ?? null) !== 'success' ||
                ($data['base_code'] ?? null) !== 'GBP'
            ) {
                throw new RuntimeException(
                    'Dữ liệu tỷ giá GBP không hợp lệ.'
                );
            }

            $rate = $data['rates']['VND'] ?? null;

            if (!is_numeric($rate) || (float) $rate <= 0) {
                throw new RuntimeException(
                    'Không tìm thấy tỷ giá GBP/VND hợp lệ.'
                );
            }

            $result = [
                'rate' => (float) $rate,
                'base_currency' => 'GBP',
                'target_currency' => 'VND',
                'provider' => 'ExchangeRate-API',
                'last_update_utc' => $data['time_last_update_utc'] ?? null,
                'next_update_utc' => $data['time_next_update_utc'] ?? null,
                'fetched_at' => now()->toIso8601String(),
                'is_stale' => false,
            ];

            Cache::put(
                self::CACHE_KEY,
                $result,
                now()->addDays(7)
            );

            return $result;

        } catch (Throwable $e) {
            if ($cached && !empty($cached['fetched_at'])) {
                try {
                    $fetchedAt = Carbon::parse($cached['fetched_at']);

                    if ($fetchedAt->greaterThan(now()->subHours(48))) {
                        $cached['is_stale'] = true;

                        return $cached;
                    }
                } catch (Throwable $ignored) {
                    // Cache không hợp lệ, không sử dụng.
                }
            }

            throw new RuntimeException(
                'Không lấy được tỷ giá GBP/VND. Vui lòng thử lại sau.',
                0,
                $e
            );
        }
    }

    /**
     * Quy đổi GBP sang VND.
     * Không cộng phụ thu hoặc markup.
     */
    public function convertGbpToVnd(float $amount): array
    {
        if (!is_finite($amount) || $amount < 0) {
            throw new RuntimeException(
                'Số tiền GBP không hợp lệ.'
            );
        }

        $exchange = $this->getGbpVndRate();

        $rate = (float) $exchange['rate'];

        return [
            'original_amount' => round($amount, 2),
            'original_currency' => 'GBP',

            'converted_amount' => (int) round(
                $amount * $rate,
                0,
                PHP_ROUND_HALF_UP
            ),

            'currency' => 'VND',
            'exchange_rate' => $rate,
            'rate_provider' => $exchange['provider'],
            'rate_updated_at' => $exchange['last_update_utc'],
            'is_stale' => $exchange['is_stale'] ?? false,
        ];
    }
}
