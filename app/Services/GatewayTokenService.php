<?php

namespace App\Services;

use App\Models\GatewayServer;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class GatewayTokenService
{
    public const TOKEN_VERSION = 'v1';

    /**
     * Sign a Gateway v1 token.
     *
     * Format: v1.<b64url_nopad(json)>.<b64url_nopad(raw_hmac_sha256(signing_secret, "v1." + b64_payload))>
     *
     * @param  array<string, mixed>  $payload
     */
    public function sign(GatewayServer $gateway, array $payload): string
    {
        $signingSecret = (string) $gateway->signing_secret;
        if ($signingSecret === '') {
            throw new RuntimeException("Gateway [{$gateway->name}] has no signing secret configured.");
        }

        $normalized = array_merge([
            'jti' => (string) Str::uuid(),
            'uid' => 0,
            'gid' => (string) $gateway->uuid,
            'exp' => now()->addSeconds((int) config('gateway.download_token_ttl_seconds', 900))->timestamp,
        ], $payload);

        // Omit null keys so the JSON payload stays compact and matches Go omitempty structs.
        $filtered = array_filter($normalized, static fn (mixed $value): bool => $value !== null);

        $json = json_encode($filtered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $b64Payload = $this->base64UrlEncode($json);
        $signingInput = self::TOKEN_VERSION.'.'.$b64Payload;
        $rawSig = hash_hmac('sha256', $signingInput, $signingSecret, true);
        $b64Sig = $this->base64UrlEncode($rawSig);

        return $signingInput.'.'.$b64Sig;
    }

    /**
     * Build a full public download URL on the target Gateway.
     *
     * @param  array<string, mixed>  $payload
     * @return array{url: string, token: string, expires_at: string, jti: string}
     */
    public function issueDownloadUrl(GatewayServer $gateway, array $payload): array
    {
        $publicUrl = $gateway->effectivePublicUrl();
        if (! $publicUrl) {
            throw new RuntimeException("Gateway [{$gateway->name}] has no public URL configured.");
        }

        $jti = (string) ($payload['jti'] ?? Str::uuid());
        $exp = (int) ($payload['exp'] ?? now()->addSeconds((int) config('gateway.download_token_ttl_seconds', 900))->timestamp);
        $payload['jti'] = $jti;
        $payload['exp'] = $exp;

        $token = $this->sign($gateway, $payload);

        return [
            'url' => "{$publicUrl}/dl/{$token}",
            'token' => $token,
            'jti' => $jti,
            'expires_at' => now()->setTimestamp($exp)->toIso8601String(),
        ];
    }

    /**
     * Build a full public upload URL on the target Gateway.
     *
     * @param  array<string, mixed>  $payload
     * @return array{url: string, chunk_url: string, complete_url: string, token: string, upload_id: string, expires_at: string, jti: string}
     */
    public function issueUploadToken(GatewayServer $gateway, array $payload): array
    {
        $publicUrl = $gateway->effectivePublicUrl();
        if (! $publicUrl) {
            throw new RuntimeException("Gateway [{$gateway->name}] has no public URL configured.");
        }

        $uploadId = (string) ($payload['upload_id'] ?? Str::uuid());
        $jti = (string) ($payload['jti'] ?? Str::uuid());
        $exp = (int) ($payload['exp'] ?? now()->addSeconds((int) config('gateway.upload_token_ttl_seconds', 3600))->timestamp);

        $token = $this->sign($gateway, array_merge($payload, [
            'jti' => $jti,
            'kind' => 'upload',
            'upload_id' => $uploadId,
            'exp' => $exp,
        ]));

        return [
            'url' => "{$publicUrl}/up/{$token}",
            'chunk_url' => "{$publicUrl}/up/{$token}/chunk",
            'complete_url' => "{$publicUrl}/up/{$token}/complete",
            'token' => $token,
            'upload_id' => $uploadId,
            'jti' => $jti,
            'expires_at' => now()->setTimestamp($exp)->toIso8601String(),
        ];
    }

    /**
     * Verify and decode a Gateway v1 token (primarily for tests & diagnostics).
     *
     * @return array<string, mixed>
     */
    public function verify(GatewayServer $gateway, string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== self::TOKEN_VERSION) {
            throw new InvalidArgumentException('Malformed gateway token.');
        }

        $signingSecret = (string) $gateway->signing_secret;
        if ($signingSecret === '') {
            throw new RuntimeException('Gateway signing secret is missing.');
        }

        $signingInput = $parts[0].'.'.$parts[1];
        $expectedSig = $this->base64UrlEncode(hash_hmac('sha256', $signingInput, $signingSecret, true));

        if (! hash_equals($expectedSig, $parts[2])) {
            throw new InvalidArgumentException('Invalid gateway token signature.');
        }

        $json = $this->base64UrlDecode($parts[1]);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Invalid gateway token payload.');
        }

        if (isset($decoded['exp']) && (int) $decoded['exp'] < now()->timestamp) {
            throw new InvalidArgumentException('Gateway token has expired.');
        }

        return $decoded;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url token segment.');
        }

        return $decoded;
    }
}
