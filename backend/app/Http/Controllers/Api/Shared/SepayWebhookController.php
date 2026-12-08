<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SepayWebhookController extends Controller
{
    /**
     * Nhận giao dịch SePay và chỉ đánh dấu đã phát hiện.
     * Không tự xác nhận thanh toán hoặc phát hành vé.
     */
    public function handle(Request $request)
    {
        $secret = (string) config('services.sepay.webhook_secret', '');
        $expectedAccount = trim((string) config('services.sepay.account_number', ''));

        if ($secret === '' || $expectedAccount === '') {
            Log::error('SePay webhook is not configured: missing secret/account');

            return response()->json([
                'success' => false,
                'message' => 'SePay webhook is not configured.',
            ], 503);
        }

        $rawBody = $request->getContent();
        $signature = (string) $request->header('X-SePay-Signature', '');
        $timestampHeader = (string) $request->header('X-SePay-Timestamp', '');

        if ($timestampHeader === '' || !ctype_digit($timestampHeader) || $signature === '') {
            return response()->json([
                'success' => false,
                'message' => 'Missing SePay signature headers.',
            ], 401);
        }

        $timestamp = (int) $timestampHeader;
        $tolerance = max(60, (int) config('services.sepay.timestamp_tolerance', 300));

        if (abs(now()->timestamp - $timestamp) > $tolerance) {
            return response()->json([
                'success' => false,
                'message' => 'SePay webhook timestamp expired.',
            ], 401);
        }

        $expectedSignature = 'sha256=' . hash_hmac(
            'sha256',
            $timestampHeader . '.' . $rawBody,
            $secret
        );

        if (!hash_equals($expectedSignature, $signature)) {
            Log::warning('SePay webhook signature mismatch');

            return response()->json([
                'success' => false,
                'message' => 'Invalid SePay signature.',
            ], 401);
        }

        $payload = json_decode($rawBody, true);

        if (!is_array($payload) || !isset($payload['id'])) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid SePay payload.',
            ], 400);
        }

        $transactionId = trim((string) $payload['id']);
        if ($transactionId === '' || strlen($transactionId) > 64) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid SePay transaction ID.',
            ], 400);
        }

        try {
            $result = DB::transaction(function () use (
                $payload,
                $transactionId,
                $expectedAccount
            ) {
                $existing = DB::table('sepay_webhook_events')
                    ->where('sepay_transaction_id', $transactionId)
                    ->first();

                if ($existing) {
                    return 'duplicate';
                }

                $prefix = strtoupper((string) config('services.sepay.payment_prefix', 'DVMB'));
                $prefixPattern = preg_quote($prefix, '/');
                $candidateCode = strtoupper(trim((string) ($payload['code'] ?? '')));

                if (!preg_match('/^' . $prefixPattern . '[A-Z0-9]{6,10}$/', $candidateCode)) {
                    $contentForCode = (string) ($payload['content'] ?? '');
                    if (preg_match('/(?:^|[^A-Z0-9])(' . $prefixPattern . '[A-Z0-9]{6,10})(?:$|[^A-Z0-9])/i', $contentForCode, $matches)) {
                        $candidateCode = strtoupper($matches[1]);
                    } else {
                        $candidateCode = '';
                    }
                }

                $paymentRequest = $candidateCode !== ''
                    ? DB::table('sepay_payment_requests')
                        ->where('payment_code', $candidateCode)
                        ->lockForUpdate()
                        ->first()
                    : null;

                $transferType = strtolower(trim((string) ($payload['transferType'] ?? '')));
                $accountNumber = trim((string) ($payload['accountNumber'] ?? ''));
                $transferAmount = is_numeric($payload['transferAmount'] ?? null)
                    ? (float) $payload['transferAmount']
                    : 0.0;
                $matchStatus = 'unmatched';

                if ($transferType !== 'in') {
                    $matchStatus = 'ignored_outgoing';
                } elseif ($candidateCode === '' || !$paymentRequest) {
                    $matchStatus = 'unmatched';
                } elseif (!hash_equals($expectedAccount, $accountNumber)) {
                    $matchStatus = 'account_mismatch';
                } elseif (DB::table('booking_cancellations')
                    ->where('booking_id', $paymentRequest->booking_id)
                    ->whereIn('status', ['quoting', 'quoted', 'confirming', 'confirmed'])
                    ->exists()) {
                    $matchStatus = 'cancellation_in_progress';
                } elseif (abs($transferAmount - (float) $paymentRequest->expected_amount) > 0.009) {
                    $matchStatus = 'amount_mismatch';
                } elseif (in_array($paymentRequest->status, ['confirmed', 'expired', 'rejected', 'cancelled'], true)) {
                    $matchStatus = 'request_already_closed';
                } elseif (strtotime((string) $paymentRequest->expires_at) < time()) {
                    $matchStatus = 'request_expired';
                    DB::table('sepay_payment_requests')
                        ->where('id', $paymentRequest->id)
                        ->whereIn('status', ['pending', 'detected'])
                        ->update(['status' => 'expired', 'updated_at' => now()]);
                } else {
                    $matchStatus = 'matched';
                    DB::table('sepay_payment_requests')
                        ->where('id', $paymentRequest->id)
                        ->whereIn('status', ['pending', 'detected'])
                        ->update([
                            'status' => 'detected',
                            'updated_at' => now(),
                        ]);
                }

                DB::table('sepay_webhook_events')->insert([
                    'sepay_transaction_id' => $transactionId,
                    'payment_request_id' => $paymentRequest->id ?? null,
                    'payment_code' => $candidateCode !== '' ? $candidateCode : null,
                    'gateway' => substr((string) ($payload['gateway'] ?? ''), 0, 100) ?: null,
                    'account_number' => substr($accountNumber, 0, 50) ?: null,
                    'transaction_date' => substr((string) ($payload['transactionDate'] ?? ''), 0, 30) ?: null,
                    'content' => substr((string) ($payload['content'] ?? ''), 0, 255) ?: null,
                    'transfer_type' => substr($transferType, 0, 10) ?: null,
                    'transfer_amount' => max(0, $transferAmount),
                    'reference_code' => substr((string) ($payload['referenceCode'] ?? ''), 0, 100) ?: null,
                    'match_status' => $matchStatus,
                    'raw_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $matchStatus;
            });

            // SePay chỉ cần xác nhận đã tiếp nhận; Admin sẽ xác nhận đơn riêng.
            return response()->json(['success' => true], 200);
        } catch (QueryException $e) {
            // UNIQUE sepay_transaction_id ngăn xử lý lặp khi SePay retry đồng thời.
            if (DB::table('sepay_webhook_events')->where('sepay_transaction_id', $transactionId)->exists()) {
                return response()->json([
                    'success' => true,
                    'duplicate' => true,
                ], 200);
            }

            Log::error('SePay webhook database error', [
                'transaction_id' => $transactionId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to store SePay transaction.',
            ], 500);
        } catch (Throwable $e) {
            Log::error('SePay webhook processing error', [
                'transaction_id' => $transactionId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to process SePay transaction.',
            ], 500);
        }
    }
}
