<?php

namespace App\Services;

use App\Models\GatewayServer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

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
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initiateTransferPull(GatewayServer $targetGateway, array $payload): array
    {
        return $this->post($targetGateway, '/internal/v1/transfer/pull', $payload);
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
     * @return array<string, mixed>
     */
    private function decodeResponse(GatewayServer $gateway, Response $response): array
    {
        if ($response->failed()) {
            $message = (string) ($response->json('error') ?? $response->json('message') ?? $response->body());
            throw new RuntimeException("Gateway [{$gateway->name}] returned HTTP {$response->status()}: ".mb_substr($message, 0, 240));
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }
}
