<?php

namespace App\Services;

use App\Models\GatewayServer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class GatewayClientService
{
    public function __construct(
        private readonly GatewaySignatureService $signature,
    ) {}

    /**
     * Send an HMAC-signed GET request to a Gateway /internal/v1/* endpoint.
     *
     * @return array<string, mixed>
     */
    public function get(GatewayServer $gateway, string $path, array $query = []): array
    {
        return $this->request($gateway, 'GET', $path, [], $query);
    }

    /**
     * Send an HMAC-signed POST request to a Gateway /internal/v1/* endpoint.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(GatewayServer $gateway, string $path, array $payload = []): array
    {
        return $this->request($gateway, 'POST', $path, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(GatewayServer $gateway): array
    {
        return $this->get($gateway, '/internal/v1/status');
    }

    /**
     * @return array<string, mixed>
     */
    public function activeDownloads(GatewayServer $gateway): array
    {
        return $this->get($gateway, '/internal/v1/downloads');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function revoke(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/revoke', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function terminateDownload(GatewayServer $gateway, string $downloadId): array
    {
        return $this->post($gateway, "/internal/v1/downloads/{$downloadId}/terminate");
    }

    /**
     * @return array<string, mixed>
     */
    public function setUserSpeed(
        GatewayServer $gateway,
        int $userId,
        ?int $maxBps,
        bool $unlimited = false,
        bool $clear = false,
    ): array {
        return $this->post($gateway, "/internal/v1/users/{$userId}/speed", [
            'max_bps' => $clear || $unlimited ? 0 : max(0, (int) ($maxBps ?? 0)),
            'unlimited' => $unlimited,
            'clear' => $clear,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rotateSecrets(
        GatewayServer $gateway,
        string $apiSecret,
        string $signingSecret,
        int $graceSeconds = 300,
    ): array {
        return $this->post($gateway, '/internal/v1/secrets/rotate', [
            'api_secret' => $apiSecret,
            'signing_secret' => $signingSecret,
            'grace_seconds' => $graceSeconds,
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function pushConfig(GatewayServer $gateway, array $config): array
    {
        return $this->post($gateway, '/internal/v1/config', $config);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function statFile(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/files/stat', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function deleteFile(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/files/delete', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteDirectory(GatewayServer $gateway, string $path): array
    {
        return $this->post($gateway, '/internal/v1/files/delete-dir', ['path' => $path]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function renameFile(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/files/rename', $payload);
    }

    /**
     * @param  array<int, string>  $paths
     * @return array<string, mixed>
     */
    public function existsBatch(GatewayServer $gateway, array $paths): array
    {
        return $this->post($gateway, '/internal/v1/files/exists-batch', ['paths' => array_values($paths)]);
    }

    /**
     * @return array{files?: array<int, array<string, mixed>>, truncated?: bool}
     */
    public function listFiles(GatewayServer $gateway, string $prefix, int $limit = 5000): array
    {
        return $this->post($gateway, '/internal/v1/files/list', [
            'prefix' => $prefix,
            'limit' => $limit,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitAnalysis(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/analysis/submit', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelAnalysis(GatewayServer $gateway, int $trackId): array
    {
        return $this->post($gateway, "/internal/v1/analysis/{$trackId}/cancel");
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitConvert(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/convert/submit', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelConvert(GatewayServer $gateway, int $jobId): array
    {
        return $this->post($gateway, "/internal/v1/convert/{$jobId}/cancel");
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitZipBuild(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/zip/build', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelZipBuild(GatewayServer $gateway, string $archiveUuid): array
    {
        return $this->post($gateway, "/internal/v1/zip/{$archiveUuid}/cancel");
    }

    /**
     * Synchronously ensure a physical Store-mode ZIP exists on the Gateway cache for fast Range/IDM downloads.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ok?: bool, file_path: string, size_bytes: int}|null
     */
    public function ensureZip(GatewayServer $gateway, array $payload): ?array
    {
        try {
            $res = $this->post($gateway, '/internal/v1/zip/ensure', $payload);
            if (! empty($res['file_path'])) {
                return $res;
            }
        } catch (Throwable) {
            // Fall back silently to on-the-fly zip_stream if the gateway is older or busy.
        }

        return null;
    }

    /**
     * Register a short-lived zip_stream item manifest on a Gateway server so the
     * resulting download URL stays compact regardless of item count.
     *
     * @param  array<int, array{path: string, name: string, size?: int}>  $items
     */
    public function createZipStreamSession(GatewayServer $gateway, array $items, int $ttlSeconds = 1800): ?string
    {
        if ($items === []) {
            return null;
        }

        try {
            $res = $this->post($gateway, '/internal/v1/zip/stream-session', [
                'items' => array_values($items),
                'ttl_seconds' => $ttlSeconds,
            ]);

            $sessionId = trim((string) ($res['session_id'] ?? ''));

            return $sessionId !== '' ? $sessionId : null;
        } catch (Throwable) {
            // Fall back silently to inline zip_items when talking to an older Gateway.
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initiateTransferPull(GatewayServer $targetGateway, array $payload): array
    {
        return $this->post($targetGateway, '/internal/v1/transfer/pull', $payload);
    }

    /**
     * Stream a local file directly to a Gateway node via a signed upload token.
     *
     * @return array<string, mixed>
     */
    public function uploadFile(
        GatewayServer $gateway,
        string $localFilePath,
        string $remotePath,
        string $fileName,
        ?int $trackId = null,
    ): array {
        $baseUrl = $gateway->effectiveBaseUrl();
        if (! $baseUrl) {
            throw new RuntimeException("Gateway [{$gateway->name}] has no base URL configured.");
        }

        if (! is_file($localFilePath)) {
            throw new RuntimeException("Yüklenecek yerel dosya bulunamadı: {$localFilePath}");
        }

        $issued = app(GatewayTokenService::class)->issueUploadToken($gateway, array_filter([
            'path' => $remotePath,
            'name' => $fileName,
            'track_id' => $trackId,
        ], static fn (mixed $v): bool => $v !== null));

        $stream = fopen($localFilePath, 'rb');
        if ($stream === false) {
            throw new RuntimeException("Yerel dosya okunmak üzere açılamadı: {$localFilePath}");
        }

        try {
            $request = Http::acceptJson()
                ->connectTimeout(15)
                ->timeout(0);

            if (! $gateway->ssl_enabled) {
                $request->withoutVerifying();
            }

            $response = $request
                ->withBody($stream, 'application/octet-stream')
                ->put("{$baseUrl}/up/{$issued['token']}");
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                "Gateway [{$gateway->name}] upload failed (HTTP {$response->status()}): ".mb_substr($response->body(), 0, 200)
            );
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function request(
        GatewayServer $gateway,
        string $method,
        string $path,
        array $payload = [],
        array $query = [],
    ): array {
        $baseUrl = $gateway->effectiveBaseUrl();
        $apiSecret = (string) $gateway->api_secret;

        if (! $baseUrl || $apiSecret === '') {
            throw new RuntimeException("Gateway [{$gateway->name}] is not configured for S2S communication.");
        }

        $normalizedPath = '/'.ltrim($path, '/');
        $rawBody = strtoupper($method) === 'GET'
            ? ''
            : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $headers = $this->signature->buildHeaders(
            (string) $gateway->uuid,
            $apiSecret,
            $method,
            $normalizedPath,
            $rawBody,
        );

        $client = $this->httpClient($gateway)->withHeaders($headers);
        $url = $baseUrl.$normalizedPath;

        $response = match (strtoupper($method)) {
            'GET' => $client->get($url, $query),
            'POST' => $client->withBody($rawBody, 'application/json')->post($url),
            default => throw new RuntimeException("Unsupported Gateway HTTP method: {$method}"),
        };

        return $this->decodeResponse($gateway, $response);
    }

    private function httpClient(GatewayServer $gateway): PendingRequest
    {
        $request = Http::acceptJson()
            ->connectTimeout((int) config('gateway.connect_timeout_seconds', 5))
            ->timeout((int) config('gateway.request_timeout_seconds', 20));

        if (! $gateway->ssl_enabled) {
            $request->withoutVerifying();
        }

        return $request;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitTorrent(GatewayServer $gateway, array $payload): array
    {
        return $this->post($gateway, '/internal/v1/torrents/submit', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelTorrent(GatewayServer $gateway, string $infoHash): array
    {
        return $this->post($gateway, "/internal/v1/torrents/{$infoHash}/cancel");
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteTorrent(GatewayServer $gateway, string $infoHash): array
    {
        return $this->post($gateway, "/internal/v1/torrents/{$infoHash}/delete");
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeResponse(GatewayServer $gateway, Response $response): array
    {
        if ($response->failed()) {
            $message = (string) ($response->json('error') ?? $response->json('message') ?? $response->body());
            throw new RuntimeException("Gateway [{$gateway->name}] returned HTTP {$response->status()}: ".mb_substr($message, 0, 240));
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }
}
