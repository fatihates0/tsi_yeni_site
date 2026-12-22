<?php

namespace App\Services;

use App\Models\GatewayActiveDownload;
use App\Models\GatewayAlert;
use App\Models\GatewayServer;
use App\Models\GatewayTrafficStat;
use App\Models\User;
use App\Notifications\System\GatewayAlertNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class GatewayTelemetryService
{
    /**
     * Record a Gateway heartbeat, update metrics snapshot, and evaluate alert thresholds.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordHeartbeat(GatewayServer $gateway, array $payload): void
    {
        $metrics = is_array($payload['metrics'] ?? null) ? $payload['metrics'] : [];
        $uptime = isset($payload['uptime_seconds']) ? max(0, (int) $payload['uptime_seconds']) : $gateway->uptime_seconds;
        $version = isset($payload['version']) && is_string($payload['version']) ? $payload['version'] : $gateway->version;

        $topLevelCounts = [];
        foreach (['active_downloads', 'active_connections', 'zip_active', 'analysis_active'] as $key) {
            if (array_key_exists($key, $payload)) {
                $topLevelCounts[$key] = (int) $payload[$key];
            }
        }

        $mergedMetrics = array_merge(
            is_array($gateway->metrics_snapshot) ? $gateway->metrics_snapshot : [],
            $metrics,
            $topLevelCounts,
            ['reported_at' => now()->toIso8601String()],
        );

        $updates = [
            'uptime_seconds' => $uptime,
            'version' => $version,
            'last_heartbeat_at' => now(),
            'metrics_snapshot' => $mergedMetrics,
        ];

        if ($gateway->status === GatewayServer::STATUS_OFFLINE) {
            $updates['status'] = GatewayServer::STATUS_ACTIVE;
        }

        $gateway->update($updates);

        $this->evaluateThresholds($gateway, $mergedMetrics);
    }

    /**
     * Ingest batched telemetry: active downloads snapshot + traffic delta counters.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordTelemetry(GatewayServer $gateway, array $payload): void
    {
        $now = now();
        $statDate = $now->toDateString();
        $statHour = (int) $now->format('G');

        DB::transaction(function () use ($gateway, $payload, $now, $statDate, $statHour): void {
            if (array_key_exists('active_downloads', $payload) && is_array($payload['active_downloads'])) {
                $seenIds = [];
                foreach ($payload['active_downloads'] as $row) {
                    if (! is_array($row) || empty($row['download_id'])) {
                        continue;
                    }
                    $downloadId = (string) $row['download_id'];
                    $seenIds[] = $downloadId;
                    $currentBps = max(0, (int) ($row['current_bps'] ?? 0));
                    $rowStatus = isset($row['status']) ? (string) $row['status'] : 'active';
                    if ($rowStatus === 'active' && $currentBps === 0 && ! empty($row['last_active_at'])) {
                        try {
                            if (Carbon::parse((string) $row['last_active_at'])->lt($now->copy()->subSeconds(60))) {
                                $rowStatus = 'stalled';
                            }
                        } catch (\Throwable) {
                            // Ignore malformed timestamps from external payloads.
                        }
                    }

                    GatewayActiveDownload::updateOrCreate(
                        [
                            'gateway_server_id' => $gateway->id,
                            'download_id' => $downloadId,
                        ],
                        [
                            'user_id' => ! empty($row['uid']) ? (int) $row['uid'] : null,
                            'jti' => isset($row['jti']) ? (string) $row['jti'] : null,
                            'kind' => isset($row['kind']) ? (string) $row['kind'] : 'track',
                            'file_name' => isset($row['file_name']) ? mb_substr((string) $row['file_name'], 0, 500) : null,
                            'vip_plan_name' => isset($row['vip_plan_name']) ? (string) $row['vip_plan_name'] : null,
                            'client_ip' => isset($row['client_ip']) ? (string) $row['client_ip'] : null,
                            'bytes_sent' => max(0, (int) ($row['bytes_sent'] ?? 0)),
                            'total_bytes' => isset($row['total_bytes']) ? max(0, (int) $row['total_bytes']) : null,
                            'current_bps' => $currentBps,
                            'max_bps' => max(0, (int) ($row['max_bps'] ?? 0)),
                            'connections' => max(1, (int) ($row['connections'] ?? 1)),
                            'duration_seconds' => max(0, (int) ($row['duration_seconds'] ?? 0)),
                            'status' => $rowStatus,
                            'started_at' => ! empty($row['started_at']) ? Carbon::parse((string) $row['started_at']) : $now,
                            'last_seen_at' => $now,
                        ],
                    );
                }

                // Mark downloads not present in this snapshot as completed.
                $cleanup = GatewayActiveDownload::where('gateway_server_id', $gateway->id)
                    ->whereIn('status', ['active', 'throttled', 'stalled']);
                if (count($seenIds) > 0) {
                    $cleanup->whereNotIn('download_id', $seenIds);
                }
                $cleanup->update(['status' => 'completed', 'last_seen_at' => $now]);
            }

            if (is_array($payload['events'] ?? null)) {
                foreach ($payload['events'] as $event) {
                    if (! is_array($event)) {
                        continue;
                    }
                    $uid = ! empty($event['uid']) ? (int) $event['uid'] : null;
                    $bytesSent = max(0, (int) ($event['bytes_sent'] ?? 0));
                    $durationMs = max(0, (int) ($event['duration_ms'] ?? 0));
                    $approxBps = $durationMs > 0 ? (int) round(($bytesSent * 1000) / $durationMs) : 0;
                    $kind = (string) ($event['kind'] ?? 'track');
                    $status = (string) ($event['status'] ?? 'completed');
                    $isZip = str_starts_with($kind, 'zip');
                    $isError = in_array($status, ['error', 'failed'], true);

                    $targets = $uid !== null ? [null, $uid] : [null];
                    foreach ($targets as $targetUid) {
                        $stat = GatewayTrafficStat::firstOrCreate(
                            [
                                'gateway_server_id' => $gateway->id,
                                'user_id' => $targetUid,
                                'stat_date' => $statDate,
                                'stat_hour' => $statHour,
                            ],
                            [
                                'bytes_sent' => 0,
                                'bytes_received' => 0,
                                'downloads_count' => 0,
                                'zip_streams_count' => 0,
                                'errors_count' => 0,
                                'peak_connections' => 0,
                                'peak_bps' => 0,
                            ],
                        );

                        $stat->bytes_sent += $bytesSent;
                        if ($isZip) {
                            $stat->zip_streams_count += 1;
                        } else {
                            $stat->downloads_count += 1;
                        }
                        if ($isError) {
                            $stat->errors_count += 1;
                        }
                        $stat->peak_bps = max($stat->peak_bps, $approxBps);
                        $stat->save();
                    }
                }
            }

            $traffic = is_array($payload['traffic'] ?? null) ? $payload['traffic'] : null;
            if ($traffic !== null) {
                $stat = GatewayTrafficStat::firstOrCreate(
                    [
                        'gateway_server_id' => $gateway->id,
                        'user_id' => ! empty($traffic['user_id']) ? (int) $traffic['user_id'] : null,
                        'stat_date' => $statDate,
                        'stat_hour' => $statHour,
                    ],
                    [
                        'bytes_sent' => 0,
                        'bytes_received' => 0,
                        'downloads_count' => 0,
                        'zip_streams_count' => 0,
                        'errors_count' => 0,
                        'peak_connections' => 0,
                        'peak_bps' => 0,
                    ],
                );

                $stat->bytes_sent += max(0, (int) ($traffic['bytes_sent'] ?? 0));
                $stat->bytes_received += max(0, (int) ($traffic['bytes_received'] ?? 0));
                $stat->downloads_count += max(0, (int) ($traffic['downloads_count'] ?? 0));
                $stat->zip_streams_count += max(0, (int) ($traffic['zip_streams_count'] ?? 0));
                $stat->errors_count += max(0, (int) ($traffic['errors_count'] ?? 0));
                $stat->peak_connections = max($stat->peak_connections, (int) ($traffic['peak_connections'] ?? 0));
                $stat->peak_bps = max($stat->peak_bps, (int) ($traffic['peak_bps'] ?? 0));
                $stat->save();
            }

            if (is_array($payload['user_traffic'] ?? null)) {
                foreach ($payload['user_traffic'] as $entry) {
                    if (! is_array($entry) || empty($entry['uid'])) {
                        continue;
                    }
                    $stat = GatewayTrafficStat::firstOrCreate(
                        [
                            'gateway_server_id' => $gateway->id,
                            'user_id' => (int) $entry['uid'],
                            'stat_date' => $statDate,
                            'stat_hour' => $statHour,
                        ],
                        [
                            'bytes_sent' => 0,
                            'bytes_received' => 0,
                            'downloads_count' => 0,
                            'zip_streams_count' => 0,
                            'errors_count' => 0,
                            'peak_connections' => 0,
                            'peak_bps' => 0,
                        ],
                    );
                    $stat->bytes_sent += max(0, (int) ($entry['bytes_sent'] ?? 0));
                    $stat->downloads_count += max(0, (int) ($entry['downloads_count'] ?? 0));
                    $stat->zip_streams_count += max(0, (int) ($entry['zip_streams_count'] ?? 0));
                    $stat->save();
                }
            }
        });
    }

    /**
     * Evaluate CPU, RAM, and Disk alert thresholds from the heartbeat metrics snapshot.
     *
     * @param  array<string, mixed>  $metrics
     */
    private function evaluateThresholds(GatewayServer $gateway, array $metrics): void
    {
        $defaults = (array) config('gateway.default_alert_thresholds', []);
        $thresholds = array_merge($defaults, is_array($gateway->alert_thresholds) ? $gateway->alert_thresholds : []);

        $checks = [
            'cpu_high' => [
                'value' => isset($metrics['cpu_percent']) ? (float) $metrics['cpu_percent'] : null,
                'limit' => (float) ($thresholds['cpu_percent'] ?? 90),
                'title' => 'Yüksek CPU kullanımı',
            ],
            'ram_high' => [
                'value' => isset($metrics['memory_percent'])
                    ? (float) $metrics['memory_percent']
                    : (isset($metrics['ram_percent']) ? (float) $metrics['ram_percent'] : null),
                'limit' => (float) ($thresholds['ram_percent'] ?? 90),
                'title' => 'Yüksek RAM kullanımı',
            ],
            'disk_high' => [
                'value' => isset($metrics['disk_percent']) ? (float) $metrics['disk_percent'] : null,
                'limit' => (float) ($thresholds['disk_percent'] ?? 90),
                'title' => 'Kritik disk doluluk oranı',
            ],
        ];

        foreach ($checks as $type => $check) {
            if ($check['value'] === null) {
                continue;
            }

            $existing = GatewayAlert::where('gateway_server_id', $gateway->id)
                ->where('type', $type)
                ->whereNull('resolved_at')
                ->first();

            if ($check['value'] >= $check['limit']) {
                if (! $existing) {
                    $alert = GatewayAlert::create([
                        'gateway_server_id' => $gateway->id,
                        'type' => $type,
                        'severity' => $check['value'] >= 95 ? 'critical' : 'warning',
                        'title' => "{$gateway->name}: {$check['title']}",
                        'message' => sprintf('Mevcut değer: %%%.1f (Eşik: %%%.1f)', $check['value'], $check['limit']),
                        'context' => [
                            'value' => $check['value'],
                            'threshold' => $check['limit'],
                        ],
                    ]);

                    if ($alert->severity === 'critical') {
                        try {
                            $admins = User::where('role', 'admin')
                                ->whereNull('banned_at')
                                ->whereNotNull('email')
                                ->get();
                            if ($admins->isNotEmpty()) {
                                Notification::send($admins, new GatewayAlertNotification(
                                    alertTitle: $alert->title,
                                    alertMessage: $alert->message,
                                    severity: $alert->severity,
                                    gatewayName: $gateway->name,
                                    alertType: $type,
                                ));
                            }
                        } catch (\Throwable) {
                            // Do not fail telemetry ingestion if alert mail queue dispatch fails.
                        }
                    }
                }
            } elseif ($existing) {
                $existing->update(['resolved_at' => now()]);
            }
        }
    }
}
