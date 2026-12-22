<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AudioTrack;
use App\Models\GatewayActiveDownload;
use App\Models\GatewayAlert;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\GatewayTrafficStat;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\GatewayClientService;
use App\Services\GatewaySelectorService;
use App\Services\GatewayTelemetryService;
use App\Services\GatewayTokenService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class GatewayAdminController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLog,
    ) {}

    public function index(Request $request, GatewayClientService $client): JsonResponse
    {
        $gateways = GatewayServer::query()
            ->withCount([
                'activeDownloads as active_downloads_count' => fn ($q) => $q->where('status', 'active'),
                'alerts as open_alerts_count' => fn ($q) => $q->whereNull('acknowledged_at')->whereNull('resolved_at'),
                'replicas as replicas_count' => fn ($q) => $q->where('status', GatewayFileReplica::STATUS_READY),
            ])
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        if ($request->boolean('live')) {
            foreach ($gateways as $gateway) {
                if (! $gateway->effectiveBaseUrl() || ! $gateway->api_secret) {
                    continue;
                }
                if ($gateway->status === GatewayServer::STATUS_PASSIVE) {
                    continue;
                }
                try {
                    $status = $client->status($gateway);
                    $metrics = is_array($status['metrics'] ?? null) ? $status['metrics'] : [];
                    $topLevel = array_filter([
                        'uptime_seconds' => isset($status['uptime_seconds']) ? (int) $status['uptime_seconds'] : null,
                        'active_downloads' => isset($status['active_downloads']) ? (int) $status['active_downloads'] : null,
                        'active_connections' => isset($status['active_connections']) ? (int) $status['active_connections'] : null,
                        'zip_active' => isset($status['zip_active']) ? (int) $status['zip_active'] : null,
                        'analysis_active' => isset($status['analysis_active']) ? (int) $status['analysis_active'] : null,
                    ], static fn ($v): bool => $v !== null);

                    $mergedMetrics = array_merge(
                        is_array($gateway->metrics_snapshot) ? $gateway->metrics_snapshot : [],
                        $metrics,
                        $topLevel,
                        ['reported_at' => now()->toIso8601String()],
                    );

                    $gateway->update([
                        'last_heartbeat_at' => now(),
                        'version' => isset($status['version']) ? (string) $status['version'] : $gateway->version,
                        'uptime_seconds' => isset($status['uptime_seconds']) ? (int) $status['uptime_seconds'] : $gateway->uptime_seconds,
                        'metrics_snapshot' => $mergedMetrics,
                    ]);
                } catch (Throwable) {
                    // Keep last known snapshot when gateway is unreachable.
                }
            }
        }

        $summary = [
            'total' => $gateways->count(),
            'active' => $gateways->where('status', GatewayServer::STATUS_ACTIVE)->count(),
            'online' => $gateways->filter(fn (GatewayServer $g) => $g->is_online)->count(),
            'maintenance' => $gateways->where('status', GatewayServer::STATUS_MAINTENANCE)->count(),
            'open_alerts' => (int) $gateways->sum('open_alerts_count'),
            'active_downloads' => (int) $gateways->sum('active_downloads_count'),
        ];

        return response()->json([
            'data' => $gateways,
            'summary' => $summary,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pairing_token' => ['nullable', 'string', 'max:4096'],
            'name' => ['required_without:pairing_token', 'nullable', 'string', 'max:120'],
            'base_url' => ['nullable', 'url', 'max:500'],
            'public_url' => ['nullable', 'url', 'max:500'],
            'status' => ['nullable', Rule::in(GatewayServer::STATUSES)],
            'priority' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'ssl_enabled' => ['sometimes', 'boolean'],
            'mtls_enabled' => ['sometimes', 'boolean'],
            'storage_config' => ['nullable', 'array'],
            'limits_config' => ['nullable', 'array'],
            'trusted_proxies' => ['nullable', 'array'],
            'alert_thresholds' => ['nullable', 'array'],
        ]);

        if (! empty($validated['pairing_token'])) {
            $parsed = $this->decodePairingToken((string) $validated['pairing_token']);
            if ($parsed === null) {
                return response()->json([
                    'message' => 'Geçersiz veya bozuk Gateway eşleştirme tokenı (tsi_gw1.... bekleniyor).',
                ], 422);
            }

            if (GatewayServer::where('uuid', $parsed['gid'])->exists()) {
                return response()->json([
                    'message' => 'Bu Gateway ID zaten sistemde kayıtlı.',
                ], 422);
            }

            $gateway = GatewayServer::create([
                'uuid' => $parsed['gid'],
                'name' => trim((string) ($validated['name'] ?? '')) ?: ($parsed['name'] ?: 'Gateway-'.substr($parsed['gid'], 0, 8)),
                'base_url' => rtrim((string) ($validated['base_url'] ?? $parsed['base_url']), '/'),
                'public_url' => rtrim((string) ($validated['public_url'] ?? $parsed['public_url']), '/'),
                'api_secret' => $parsed['api_secret'],
                'signing_secret' => $parsed['signing_secret'],
                'status' => $validated['status'] ?? GatewayServer::STATUS_ACTIVE,
                'priority' => $validated['priority'] ?? 100,
                'ssl_enabled' => array_key_exists('ssl_enabled', $validated) ? (bool) $validated['ssl_enabled'] : $parsed['ssl'],
                'mtls_enabled' => (bool) ($validated['mtls_enabled'] ?? false),
                'storage_config' => $validated['storage_config'] ?? null,
                'limits_config' => $validated['limits_config'] ?? null,
                'trusted_proxies' => $validated['trusted_proxies'] ?? null,
                'alert_thresholds' => $validated['alert_thresholds'] ?? config('gateway.default_alert_thresholds'),
            ]);

            $this->auditLog->log(
                actor: $request->user(),
                action: 'admin.gateway.paired',
                module: 'gateways',
                targetType: GatewayServer::class,
                targetId: $gateway->id,
                newValues: ['name' => $gateway->name, 'uuid' => $gateway->uuid, 'status' => $gateway->status],
                request: $request,
            );

            $connectionTest = ['ok' => false, 'message' => 'Doğrulanamadı'];
            $startedAt = microtime(true);
            try {
                $statusData = app(GatewayClientService::class)->status($gateway);
                $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
                $gateway->update([
                    'version' => $statusData['version'] ?? $gateway->version,
                    'metrics_snapshot' => array_merge($gateway->metrics_snapshot ?? [], $statusData['metrics'] ?? [], [
                        'uptime_seconds' => $statusData['uptime_seconds'] ?? null,
                        'active_downloads' => $statusData['active_downloads'] ?? 0,
                        'active_connections' => $statusData['active_connections'] ?? 0,
                    ]),
                    'last_heartbeat_at' => now(),
                ]);
                $connectionTest = [
                    'ok' => true,
                    'latency_ms' => $latencyMs,
                    'message' => "Bağlantı doğrulandı ({$latencyMs} ms)",
                ];
            } catch (Throwable $e) {
                $connectionTest = [
                    'ok' => false,
                    'message' => $e->getMessage(),
                ];
            }

            return response()->json([
                'message' => $connectionTest['ok']
                    ? 'Gateway sunucusu eşleştirildi ve bağlantısı doğrulandı.'
                    : 'Gateway sunucusu kaydedildi ancak bağlantı testi başarısız oldu.',
                'data' => $gateway->fresh(),
                'connection_test' => $connectionTest,
            ], 201);
        }

        $plainToken = 'tsi_reg_'.bin2hex(random_bytes(24));
        $ttlMinutes = (int) config('gateway.registration_token_ttl_minutes', 60);

        $gateway = GatewayServer::create([
            'uuid' => (string) Str::uuid(),
            'name' => $validated['name'],
            'base_url' => isset($validated['base_url']) ? rtrim($validated['base_url'], '/') : null,
            'public_url' => isset($validated['public_url']) ? rtrim($validated['public_url'], '/') : null,
            'status' => $validated['status'] ?? GatewayServer::STATUS_PASSIVE,
            'priority' => $validated['priority'] ?? 100,
            'ssl_enabled' => (bool) ($validated['ssl_enabled'] ?? true),
            'mtls_enabled' => (bool) ($validated['mtls_enabled'] ?? false),
            'storage_config' => $validated['storage_config'] ?? null,
            'limits_config' => $validated['limits_config'] ?? null,
            'trusted_proxies' => $validated['trusted_proxies'] ?? null,
            'alert_thresholds' => $validated['alert_thresholds'] ?? config('gateway.default_alert_thresholds'),
            'registration_token_hash' => hash('sha256', $plainToken),
            'registration_token_expires_at' => now()->addMinutes($ttlMinutes),
        ]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.created',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $gateway->id,
            newValues: ['name' => $gateway->name, 'uuid' => $gateway->uuid, 'status' => $gateway->status],
            request: $request,
        );

        return response()->json([
            'message' => 'Gateway sunucusu oluşturuldu.',
            'data' => $gateway->fresh(),
            'registration_token' => $plainToken,
            'registration_token_expires_at' => $gateway->registration_token_expires_at?->toIso8601String(),
        ], 201);
    }

    /**
     * Decode a Gateway-generated pairing token (`tsi_gw1.<b64url>`).
     *
     * @return array{gid: string, name: string, base_url: string, public_url: string, api_secret: string, signing_secret: string, ssl: bool}|null
     */
    private function decodePairingToken(string $rawToken): ?array
    {
        $trimmed = trim($rawToken);
        if (! str_starts_with($trimmed, 'tsi_gw1.')) {
            return null;
        }

        $b64 = substr($trimmed, strlen('tsi_gw1.'));
        $remainder = strlen($b64) % 4;
        if ($remainder > 0) {
            $b64 .= str_repeat('=', 4 - $remainder);
        }

        $json = base64_decode(strtr($b64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }

        $data = json_decode($json, true);
        if (! is_array($data)) {
            return null;
        }

        $gid = trim((string) ($data['gid'] ?? ''));
        $apiSecret = trim((string) ($data['api_secret'] ?? ''));
        $signingSecret = trim((string) ($data['signing_secret'] ?? ''));
        $baseUrl = trim((string) ($data['base_url'] ?? $data['public_url'] ?? ''));
        $publicUrl = trim((string) ($data['public_url'] ?? $baseUrl));

        if (! Str::isUuid($gid) || strlen($apiSecret) < 32 || strlen($signingSecret) < 32 || $baseUrl === '' || $publicUrl === '') {
            return null;
        }

        return [
            'gid' => $gid,
            'name' => trim((string) ($data['name'] ?? '')),
            'base_url' => rtrim($baseUrl, '/'),
            'public_url' => rtrim($publicUrl, '/'),
            'api_secret' => $apiSecret,
            'signing_secret' => $signingSecret,
            'ssl' => (bool) ($data['ssl'] ?? str_starts_with(strtolower($publicUrl), 'https://')),
        ];
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $gateway = GatewayServer::findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'base_url' => ['nullable', 'url', 'max:500'],
            'public_url' => ['nullable', 'url', 'max:500'],
            'status' => ['sometimes', Rule::in(GatewayServer::STATUSES)],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'ssl_enabled' => ['sometimes', 'boolean'],
            'mtls_enabled' => ['sometimes', 'boolean'],
            'storage_config' => ['nullable', 'array'],
            'limits_config' => ['nullable', 'array'],
            'trusted_proxies' => ['nullable', 'array'],
            'alert_thresholds' => ['nullable', 'array'],
        ]);

        if (array_key_exists('base_url', $validated) && $validated['base_url']) {
            $validated['base_url'] = rtrim($validated['base_url'], '/');
        }
        if (array_key_exists('public_url', $validated) && $validated['public_url']) {
            $validated['public_url'] = rtrim($validated['public_url'], '/');
        }

        $gateway->update($validated);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.updated',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $gateway->id,
            newValues: $validated,
            request: $request,
        );

        return response()->json([
            'message' => 'Gateway sunucusu güncellendi.',
            'data' => $gateway->fresh(),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $gateway = GatewayServer::findOrFail($id);
        $name = $gateway->name;
        $uuid = $gateway->uuid;
        $gateway->delete();

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.deleted',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $id,
            oldValues: ['name' => $name, 'uuid' => $uuid],
            request: $request,
        );

        return response()->json([
            'message' => 'Gateway sunucusu silindi.',
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $gateway = GatewayServer::findOrFail($id);
        $validated = $request->validate([
            'status' => ['required', Rule::in([
                GatewayServer::STATUS_ACTIVE,
                GatewayServer::STATUS_PASSIVE,
                GatewayServer::STATUS_MAINTENANCE,
            ])],
        ]);

        $gateway->update(['status' => $validated['status']]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.status_changed',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $gateway->id,
            newValues: ['status' => $validated['status']],
            request: $request,
        );

        return response()->json([
            'message' => 'Gateway durumu güncellendi.',
            'data' => $gateway->fresh(),
        ]);
    }

    public function generateRegistrationToken(Request $request, int $id): JsonResponse
    {
        $gateway = GatewayServer::findOrFail($id);
        $plainToken = 'tsi_reg_'.bin2hex(random_bytes(24));
        $ttlMinutes = (int) config('gateway.registration_token_ttl_minutes', 60);
        $expiresAt = now()->addMinutes($ttlMinutes);

        $gateway->update([
            'registration_token_hash' => hash('sha256', $plainToken),
            'registration_token_expires_at' => $expiresAt,
        ]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.registration_token_generated',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $gateway->id,
            request: $request,
        );

        return response()->json([
            'message' => 'Yeni kayıt tokeni üretildi (tek kullanımlık).',
            'registration_token' => $plainToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    public function rotateKeys(Request $request, int $id, GatewayClientService $client): JsonResponse
    {
        $gateway = GatewayServer::findOrFail($id);
        $newApiSecret = bin2hex(random_bytes(32));
        $newSigningSecret = bin2hex(random_bytes(32));

        $pushed = false;
        if ($gateway->effectiveBaseUrl() && $gateway->api_secret) {
            try {
                $client->rotateSecrets($gateway, $newApiSecret, $newSigningSecret);
                $pushed = true;
            } catch (Throwable $error) {
                report($error);
            }
        }

        $gateway->update([
            'api_secret' => $newApiSecret,
            'signing_secret' => $newSigningSecret,
        ]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.keys_rotated',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $gateway->id,
            metadata: ['pushed_to_gateway' => $pushed],
            request: $request,
        );

        return response()->json([
            'message' => $pushed
                ? 'Gateway anahtarları yenilendi ve sunucuya iletildi.'
                : 'Gateway anahtarları yenilendi. Sunucuyu yeniden kaydetmeniz gerekebilir.',
            'pushed' => $pushed,
            'data' => $gateway->fresh(),
        ]);
    }

    public function revokeKeys(Request $request, int $id): JsonResponse
    {
        $gateway = GatewayServer::findOrFail($id);
        $gateway->update([
            'api_secret' => null,
            'signing_secret' => null,
            'status' => GatewayServer::STATUS_PASSIVE,
        ]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.keys_revoked',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $gateway->id,
            request: $request,
        );

        return response()->json([
            'message' => 'Gateway anahtarları iptal edildi ve sunucu pasife alındı.',
            'data' => $gateway->fresh(),
        ]);
    }

    public function testConnection(int $id, GatewayClientService $client): JsonResponse
    {
        $gateway = GatewayServer::findOrFail($id);

        if (! $gateway->effectiveBaseUrl() || ! $gateway->api_secret) {
            return response()->json([
                'ok' => false,
                'message' => 'Gateway henüz kayıt edilmedi veya temel URL eksik.',
            ], 422);
        }

        $startedAt = microtime(true);
        try {
            $status = $client->status($gateway);
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            $metrics = is_array($status['metrics'] ?? null) ? $status['metrics'] : [];
            $topLevel = array_filter([
                'uptime_seconds' => isset($status['uptime_seconds']) ? (int) $status['uptime_seconds'] : null,
                'active_downloads' => isset($status['active_downloads']) ? (int) $status['active_downloads'] : null,
                'active_connections' => isset($status['active_connections']) ? (int) $status['active_connections'] : null,
                'zip_active' => isset($status['zip_active']) ? (int) $status['zip_active'] : null,
                'analysis_active' => isset($status['analysis_active']) ? (int) $status['analysis_active'] : null,
            ], static fn ($v): bool => $v !== null);

            $gateway->update([
                'last_heartbeat_at' => now(),
                'version' => isset($status['version']) ? (string) $status['version'] : $gateway->version,
                'uptime_seconds' => isset($status['uptime_seconds']) ? (int) $status['uptime_seconds'] : $gateway->uptime_seconds,
                'metrics_snapshot' => array_merge(
                    is_array($gateway->metrics_snapshot) ? $gateway->metrics_snapshot : [],
                    $metrics,
                    $topLevel,
                    ['reported_at' => now()->toIso8601String()],
                ),
            ]);

            return response()->json([
                'ok' => true,
                'latency_ms' => $latencyMs,
                'message' => "Bağlantı başarılı ({$latencyMs} ms).",
                'status' => $status,
            ]);
        } catch (Throwable $error) {
            $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

            // Return HTTP 200 so Plesk/Cloudflare does not replace the JSON error body with an HTML 502 page.
            return response()->json([
                'ok' => false,
                'latency_ms' => $latencyMs,
                'message' => $error->getMessage(),
            ]);
        }
    }

    public function issueUploadToken(
        Request $request,
        GatewaySelectorService $selector,
        GatewayTokenService $tokens,
    ): JsonResponse {
        $validated = $request->validate([
            'gateway_server_id' => ['nullable', 'integer', 'exists:gateway_servers,id'],
            'path' => ['required', 'string', 'max:500'],
            'name' => ['required', 'string', 'max:255'],
            'max_size_bytes' => ['nullable', 'integer', 'min:1'],
            'track_id' => ['nullable', 'integer', 'exists:audio_tracks,id'],
        ]);

        $gateway = ! empty($validated['gateway_server_id'])
            ? GatewayServer::findOrFail((int) $validated['gateway_server_id'])
            : $selector->selectBestHealthy();

        if (! $gateway || ! $gateway->isHealthyForServing()) {
            return response()->json([
                'message' => 'Yükleme için aktif ve sağlıklı bir Gateway sunucusu bulunamadı.',
            ], 503);
        }

        $issued = $tokens->issueUploadToken($gateway, [
            'uid' => (int) ($request->user()?->id ?? 0),
            'path' => $validated['path'],
            'name' => $validated['name'],
            'max_size_bytes' => $validated['max_size_bytes'] ?? null,
            'track_id' => $validated['track_id'] ?? null,
        ]);

        return response()->json([
            'gateway_server_id' => $gateway->id,
            'gateway_name' => $gateway->name,
            ...$issued,
        ]);
    }

    public function transfer(
        Request $request,
        GatewayClientService $client,
        GatewayTokenService $tokens,
    ): JsonResponse {
        $validated = $request->validate([
            'source_gateway_id' => ['required', 'integer', 'exists:gateway_servers,id'],
            'target_gateway_id' => ['required', 'integer', 'different:source_gateway_id', 'exists:gateway_servers,id'],
            'file_path' => ['required', 'string', 'max:500'],
            'mode' => ['nullable', 'in:replicate,move'],
            'track_id' => ['nullable', 'integer', 'exists:audio_tracks,id'],
        ]);

        $source = GatewayServer::findOrFail((int) $validated['source_gateway_id']);
        $target = GatewayServer::findOrFail((int) $validated['target_gateway_id']);

        if (! $source->isHealthyForServing() || ! $target->isHealthyForServing()) {
            return response()->json([
                'message' => 'Kaynak ve hedef Gateway sunucuları aktif ve çevrimiçi olmalıdır.',
            ], 422);
        }

        $download = $tokens->issueDownloadUrl($source, [
            'uid' => (int) ($request->user()?->id ?? 0),
            'kind' => 'track',
            'path' => $validated['file_path'],
            'name' => basename($validated['file_path']),
            'max_bps' => 0,
            'max_conns' => 0,
            'prio' => 100,
            'exp' => now()->addHours(2)->timestamp,
            'track_id' => $validated['track_id'] ?? null,
        ]);

        $transferId = (string) Str::uuid();
        $payload = [
            'transfer_id' => $transferId,
            'source_url' => $download['url'],
            'source_path' => $validated['file_path'],
            'dest_path' => $validated['file_path'],
            'source_gateway_id' => (string) $source->uuid,
            'overwrite' => true,
            'callback_url' => url('/api/gateway/v1/callbacks/transfer'),
        ];

        Cache::put("gw_transfer:{$transferId}", [
            'source_gateway_id' => $source->id,
            'target_gateway_id' => $target->id,
            'dest_path' => $validated['file_path'],
            'mode' => $validated['mode'] ?? 'replicate',
            'fileable_type' => ! empty($validated['track_id']) ? AudioTrack::class : null,
            'fileable_id' => ! empty($validated['track_id']) ? (int) $validated['track_id'] : null,
        ], now()->addHours(24));

        try {
            $result = $client->initiateTransferPull($target, $payload);
        } catch (Throwable $error) {
            Cache::forget("gw_transfer:{$transferId}");

            return response()->json([
                'message' => 'Gateway transferi başlatılamadı: '.$error->getMessage(),
            ], 502);
        }

        if (! empty($validated['track_id'])) {
            GatewayFileReplica::updateOrCreate(
                [
                    'gateway_server_id' => $target->id,
                    'fileable_type' => AudioTrack::class,
                    'fileable_id' => (int) $validated['track_id'],
                ],
                [
                    'file_path' => $validated['file_path'],
                    'status' => GatewayFileReplica::STATUS_SYNCING,
                ],
            );
        }

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.transfer_started',
            module: 'gateways',
            targetType: GatewayServer::class,
            targetId: $target->id,
            newValues: [
                'source_gateway_id' => $source->id,
                'target_gateway_id' => $target->id,
                'file_path' => $validated['file_path'],
                'mode' => $validated['mode'] ?? 'replicate',
            ],
            request: $request,
        );

        return response()->json([
            'message' => 'Gateway-arası transfer başlatıldı.',
            'data' => $result,
        ], 202);
    }

    public function alerts(Request $request): JsonResponse
    {
        $query = GatewayAlert::with('gatewayServer:id,name,uuid,status')
            ->latest();

        if ($request->filled('gateway_server_id')) {
            $query->where('gateway_server_id', (int) $request->integer('gateway_server_id'));
        }
        if ($request->boolean('open_only')) {
            $query->whereNull('acknowledged_at')->whereNull('resolved_at');
        }

        return response()->json([
            'data' => $query->limit(100)->get(),
        ]);
    }

    public function acknowledgeAlert(Request $request, int $alertId): JsonResponse
    {
        $alert = GatewayAlert::findOrFail($alertId);
        $alert->update([
            'acknowledged_at' => now(),
            'acknowledged_by' => $request->user()?->id,
        ]);

        return response()->json([
            'message' => 'Uyarı onaylandı.',
            'data' => $alert->fresh('gatewayServer:id,name,uuid,status'),
        ]);
    }

    public function trafficSummary(Request $request, GatewayClientService $client, GatewayTelemetryService $telemetry): JsonResponse
    {
        if ($request->boolean('live')) {
            $this->syncLiveDownloads($client, $telemetry);
        }

        $aggregate = static function (CarbonInterface $since): array {
            $row = GatewayTrafficStat::whereNull('user_id')
                ->where('stat_date', '>=', $since->toDateString())
                ->selectRaw('COALESCE(SUM(bytes_sent), 0) as bytes_sent, COALESCE(SUM(bytes_received), 0) as bytes_received, COALESCE(SUM(downloads_count), 0) as downloads_count, COALESCE(SUM(zip_streams_count), 0) as zip_streams_count, COALESCE(SUM(errors_count), 0) as errors_count, COALESCE(MAX(peak_bps), 0) as peak_bps')
                ->first();

            $bytesSent = (int) ($row->bytes_sent ?? 0);
            $downloadsCount = (int) ($row->downloads_count ?? 0);
            $zipStreamsCount = (int) ($row->zip_streams_count ?? 0);
            $peakBps = (int) ($row->peak_bps ?? 0);

            if ($bytesSent === 0 && $downloadsCount === 0 && $zipStreamsCount === 0) {
                $dlAgg = GatewayActiveDownload::where('last_seen_at', '>=', $since)
                    ->selectRaw("COALESCE(SUM(bytes_sent), 0) as bytes_sent, COUNT(*) as total_count, COALESCE(SUM(CASE WHEN kind LIKE 'zip%' THEN 1 ELSE 0 END), 0) as zip_count, COALESCE(MAX(current_bps), 0) as peak_bps")
                    ->first();

                $bytesSent = (int) ($dlAgg->bytes_sent ?? 0);
                $downloadsCount = (int) ($dlAgg->total_count ?? 0);
                $zipStreamsCount = (int) ($dlAgg->zip_count ?? 0);
                $peakBps = (int) ($dlAgg->peak_bps ?? 0);
            }

            return [
                'bytes_sent' => $bytesSent,
                'bytes_received' => (int) ($row->bytes_received ?? 0),
                'downloads_count' => $downloadsCount,
                'zip_streams_count' => $zipStreamsCount,
                'errors_count' => (int) ($row->errors_count ?? 0),
                'peak_bps' => $peakBps,
            ];
        };

        $live = GatewayActiveDownload::where('status', 'active')
            ->selectRaw('COUNT(*) as active_downloads, COALESCE(SUM(connections), 0) as active_connections, COALESCE(SUM(current_bps), 0) as current_bps')
            ->first();

        return response()->json([
            'daily' => $aggregate(now()->startOfDay()),
            'weekly' => $aggregate(now()->subDays(6)->startOfDay()),
            'monthly' => $aggregate(now()->subDays(29)->startOfDay()),
            'live' => [
                'active_downloads' => (int) ($live->active_downloads ?? 0),
                'active_connections' => (int) ($live->active_connections ?? 0),
                'current_bps' => (int) ($live->current_bps ?? 0),
            ],
        ]);
    }

    public function trafficStats(Request $request): JsonResponse
    {
        $period = $request->string('period', 'daily')->toString();
        $days = match ($period) {
            'weekly' => 7,
            'monthly' => 30,
            default => 1,
        };

        $rows = GatewayTrafficStat::query()
            ->whereNull('user_id')
            ->where('stat_date', '>=', now()->subDays($days - 1)->toDateString())
            ->when($request->filled('gateway_server_id'), fn ($q) => $q->where('gateway_server_id', (int) $request->integer('gateway_server_id')))
            ->selectRaw('stat_date, COALESCE(SUM(bytes_sent), 0) as bytes_sent, COALESCE(SUM(bytes_received), 0) as bytes_received, COALESCE(SUM(downloads_count), 0) as downloads_count, COALESCE(SUM(zip_streams_count), 0) as zip_streams_count, COALESCE(SUM(errors_count), 0) as errors_count, COALESCE(MAX(peak_bps), 0) as peak_bps')
            ->groupBy('stat_date')
            ->orderBy('stat_date')
            ->get();

        return response()->json([
            'period' => $period,
            'data' => $rows,
        ]);
    }

    public function activeDownloads(Request $request, GatewayClientService $client, GatewayTelemetryService $telemetry): JsonResponse
    {
        if ($request->boolean('live')) {
            $this->syncLiveDownloads($client, $telemetry);
        }

        $query = GatewayActiveDownload::with([
            'gatewayServer:id,name,uuid,status',
            'user:id,name,email,vip_plan',
        ])->latest('last_seen_at');

        $status = trim($request->string('status', '')->toString());
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($request->filled('gateway_id')) {
            $query->where('gateway_server_id', (int) $request->integer('gateway_id'));
        }
        if ($request->filled('kind') && $request->string('kind')->toString() !== 'all') {
            $query->where('kind', $request->string('kind')->toString());
        }
        if ($request->filled('search')) {
            $search = trim($request->string('search')->toString());
            $query->where(function ($q) use ($search): void {
                $q->where('file_name', 'like', "%{$search}%")
                    ->orWhere('client_ip', 'like', "%{$search}%")
                    ->orWhere('download_id', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            });
        }

        return response()->json([
            'data' => $query->limit(200)->get(),
        ]);
    }

    private function syncLiveDownloads(GatewayClientService $client, GatewayTelemetryService $telemetry): void
    {
        if (! Cache::add('gateway_live_downloads_sync', true, now()->addSeconds(2))) {
            return;
        }

        $gateways = GatewayServer::query()
            ->where('status', '!=', GatewayServer::STATUS_PASSIVE)
            ->get();

        foreach ($gateways as $gateway) {
            if (! $gateway->effectiveBaseUrl() || ! $gateway->api_secret) {
                continue;
            }
            try {
                $res = $client->activeDownloads($gateway);
                $rows = is_array($res['data'] ?? null) ? $res['data'] : [];
                $telemetry->recordTelemetry($gateway, ['active_downloads' => $rows]);
            } catch (Throwable) {
                // Keep last known rows when gateway is unreachable.
            }
        }

        // Sweep stale rows if a gateway was offline/restarted for more than 2 minutes.
        GatewayActiveDownload::whereIn('status', ['active', 'throttled', 'stalled'])
            ->where('last_seen_at', '<', now()->subMinutes(2))
            ->update(['status' => 'completed']);
    }

    public function terminateDownload(Request $request, string $id, GatewayClientService $client): JsonResponse
    {
        $download = GatewayActiveDownload::with('gatewayServer')
            ->where(function ($q) use ($id): void {
                if (ctype_digit($id)) {
                    $q->where('id', (int) $id)->orWhere('download_id', $id);
                } else {
                    $q->where('download_id', $id);
                }
            })
            ->firstOrFail();

        $gateway = $download->gatewayServer;
        $sent = false;
        if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
            try {
                $client->terminateDownload($gateway, $download->download_id);
                $sent = true;
            } catch (Throwable $error) {
                report($error);
            }
        }

        $download->update(['status' => 'terminated', 'last_seen_at' => now()]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.download_terminated',
            module: 'gateways',
            targetType: GatewayActiveDownload::class,
            targetId: $download->id,
            metadata: ['download_id' => $download->download_id, 'sent_to_gateway' => $sent],
            request: $request,
        );

        return response()->json([
            'message' => 'İndirme oturumu sonlandırıldı.',
            'sent' => $sent,
        ]);
    }

    public function revokeUserDownloads(Request $request, int $userId, GatewayClientService $client): JsonResponse
    {
        $user = User::findOrFail($userId);
        $gateways = GatewayServer::healthy()->get();
        $revokedCount = 0;

        foreach ($gateways as $gateway) {
            try {
                $client->revoke($gateway, ['uid' => (int) $user->id]);
                $revokedCount++;
            } catch (Throwable $error) {
                report($error);
            }
        }

        GatewayActiveDownload::where('user_id', $user->id)
            ->where('status', 'active')
            ->update(['status' => 'revoked', 'last_seen_at' => now()]);

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.user_downloads_revoked',
            module: 'gateways',
            targetType: User::class,
            targetId: $user->id,
            metadata: ['gateways_notified' => $revokedCount],
            request: $request,
        );

        return response()->json([
            'message' => "{$user->name} kullanıcısının aktif indirmeleri iptal edildi.",
            'gateways_notified' => $revokedCount,
        ]);
    }

    public function setUserSpeedOverride(Request $request, int $userId, GatewayClientService $client): JsonResponse
    {
        $user = User::findOrFail($userId);
        $validated = $request->validate([
            'max_speed_kbps' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'gateway_id' => ['nullable', 'integer', 'exists:gateway_servers,id'],
        ]);

        $rawSpeed = $validated['max_speed_kbps'] ?? null;
        $clear = $rawSpeed === null;
        $unlimited = ! $clear && (int) $rawSpeed === 0;
        $speedKbps = (! $clear && ! $unlimited) ? (int) $rawSpeed : null;
        $maxBps = $speedKbps !== null ? $speedKbps * 1000 : 0;

        // Persist override on user's vip_custom_limits so future tokens inherit it:
        // null/clear removes the override key; 0/unlimited sets explicit null (unlimited).
        $customLimits = is_array($user->vip_custom_limits) ? $user->vip_custom_limits : [];
        if ($clear) {
            unset($customLimits['max_download_speed_kbps']);
        } elseif ($unlimited) {
            $customLimits['max_download_speed_kbps'] = null;
        } else {
            $customLimits['max_download_speed_kbps'] = $speedKbps;
        }
        $user->update(['vip_custom_limits' => empty($customLimits) ? null : $customLimits]);

        $gateways = ! empty($validated['gateway_id'])
            ? GatewayServer::whereKey((int) $validated['gateway_id'])->get()
            : GatewayServer::healthy()->get();

        $notified = 0;
        foreach ($gateways as $gateway) {
            try {
                $client->setUserSpeed($gateway, (int) $user->id, $maxBps, $unlimited, $clear);
                $notified++;
            } catch (Throwable $error) {
                report($error);
            }
        }

        $this->auditLog->log(
            actor: $request->user(),
            action: 'admin.gateway.user_speed_override',
            module: 'gateways',
            targetType: User::class,
            targetId: $user->id,
            newValues: [
                'max_download_speed_kbps' => $speedKbps,
                'unlimited' => $unlimited,
                'cleared' => $clear,
            ],
            metadata: ['gateways_notified' => $notified],
            request: $request,
        );

        return response()->json([
            'message' => $clear
                ? 'Kullanıcı özel hız limiti temizlendi (VIP plan varsayılanına dönüldü).'
                : ($unlimited
                    ? 'Kullanıcı hız limiti sınırsız olarak ayarlandı.'
                    : "Kullanıcı hız limiti {$speedKbps} KB/s olarak güncellendi."),
            'gateways_notified' => $notified,
        ]);
    }
}
