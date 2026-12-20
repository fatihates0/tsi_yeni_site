<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class GatewaySignatureService
{
    /**
     * Build the canonical HMAC-SHA256 signature string for S2S requests.
     */
    public function canonicalString(
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $rawBody,
    ): string {
        $normalizedMethod = strtoupper(trim($method));
        $parsedPath = (string) (parse_url($path, PHP_URL_PATH) ?: '/');
        $normalizedPath = '/'.ltrim($parsedPath, '/');
        $bodyHash = hash('sha256', $rawBody);

        return implode("\n", [
            $normalizedMethod,
            $normalizedPath,
            $timestamp,
            $nonce,
            $bodyHash,
        ]);
    }

    /**
     * Compute lowercase hex HMAC-SHA256 signature for the given request parts.
     */
    public function sign(
        string $apiSecret,
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $rawBody,
    ): string {
        $canonical = $this->canonicalString($method, $path, $timestamp, $nonce, $rawBody);

        return hash_hmac('sha256', $canonical, $apiSecret);
    }

    /**
     * Generate signed headers for outbound requests to a Go Gateway server.
     *
     * @return array<string, string>
     */
    public function buildHeaders(
        string $gatewayUuid,
        string $apiSecret,
        string $method,
        string $path,
        string $rawBody = '',
    ): array {
        $timestamp = (string) now()->timestamp;
        $nonce = Str::lower(bin2hex(random_bytes(16)));
        $signature = $this->sign($apiSecret, $method, $path, $timestamp, $nonce, $rawBody);

        return [
            'X-Gateway-Id' => $gatewayUuid,
            'X-Timestamp' => $timestamp,
            'X-Nonce' => $nonce,
            'X-Signature' => $signature,
        ];
    }

    /**
     * Verify timestamp skew, nonce format/replay protection, and HMAC signature.
     *
     * @return array{valid: bool, error: ?string}
     */
    public function verify(
        string $gatewayUuid,
        string $apiSecret,
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $signature,
        string $rawBody,
    ): array {
        if ($timestamp === '' || ! ctype_digit($timestamp)) {
            return ['valid' => false, 'error' => 'Invalid timestamp header.'];
        }

        $skewSeconds = max(1, (int) config('gateway.signature_skew_seconds', 60));
        $diff = abs(now()->timestamp - (int) $timestamp);
        if ($diff > $skewSeconds) {
            return ['valid' => false, 'error' => 'Timestamp outside allowed skew window.'];
        }

        if (preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $nonce) !== 1) {
            return ['valid' => false, 'error' => 'Invalid nonce format or length.'];
        }

        $expected = $this->sign($apiSecret, $method, $path, $timestamp, $nonce, $rawBody);
        if (! hash_equals($expected, strtolower(trim($signature)))) {
            return ['valid' => false, 'error' => 'Invalid HMAC signature.'];
        }

        $nonceTtl = max($skewSeconds, (int) config('gateway.nonce_ttl_seconds', 180));
        $cacheKey = 'gw_nonce:'.hash('sha256', "{$gatewayUuid}:{$nonce}");
        if (! Cache::add($cacheKey, 1, now()->addSeconds($nonceTtl))) {
            return ['valid' => false, 'error' => 'Nonce replay detected.'];
        }

        return ['valid' => true, 'error' => null];
    }
}
