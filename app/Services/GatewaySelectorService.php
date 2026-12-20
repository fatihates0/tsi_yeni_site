<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\SeasonArchive;
use App\Models\TrackSubtitle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class GatewaySelectorService
{
    /**
     * Pick the best healthy Gateway server for a given media model.
     * Considers the model's primary gateway_server_id and any verified replicas.
     *
     * @return array{gateway: GatewayServer, file_path: string}|null
     */
    public function selectForModel(Model $model): ?array
    {
        $primaryId = $model->getAttribute('gateway_server_id');
        $primaryPath = (string) ($model->getAttribute('file_path') ?? $model->getAttribute('output_path') ?? '');

        if ($primaryId === null && ! method_exists($model, 'replicas')) {
            return null;
        }

        /** @var Collection<int, array{gateway: GatewayServer, file_path: string}> $candidates */
        $candidates = collect();
        /** @var Collection<int, array{gateway: GatewayServer, file_path: string}> $fallbackCandidates */
        $fallbackCandidates = collect();

        $canServeFallback = static fn (GatewayServer $gw): bool => $gw->status === GatewayServer::STATUS_ACTIVE
            && ! empty($gw->public_url)
            && ! empty($gw->signing_secret);

        if ($primaryId !== null && $primaryPath !== '') {
            $primary = $model->relationLoaded('gatewayServer')
                ? $model->getRelation('gatewayServer')
                : GatewayServer::find($primaryId);

            if ($primary instanceof GatewayServer) {
                if ($primary->isHealthyForServing()) {
                    $candidates->push([
                        'gateway' => $primary,
                        'file_path' => $primaryPath,
                    ]);
                } elseif ($canServeFallback($primary)) {
                    $fallbackCandidates->push([
                        'gateway' => $primary,
                        'file_path' => $primaryPath,
                    ]);
                }
            }
        }

        if ($model instanceof AudioTrack || $model instanceof TrackSubtitle || $model instanceof SeasonArchive || $model instanceof ConversionJob) {
            if ($model instanceof AudioTrack) {
                $replicas = GatewayFileReplica::with('gatewayServer')
                    ->where('fileable_type', $model->getMorphClass())
                    ->where('fileable_id', $model->getKey())
                    ->where('status', GatewayFileReplica::STATUS_READY)
                    ->get();

                foreach ($replicas as $replica) {
                    if ($replica->gatewayServer instanceof GatewayServer) {
                        if ($replica->gatewayServer->isHealthyForServing()) {
                            $candidates->push([
                                'gateway' => $replica->gatewayServer,
                                'file_path' => $replica->file_path,
                            ]);
                        } elseif ($canServeFallback($replica->gatewayServer)) {
                            $fallbackCandidates->push([
                                'gateway' => $replica->gatewayServer,
                                'file_path' => $replica->file_path,
                            ]);
                        }
                    }
                }
            }
        }

        $pool = $candidates->isNotEmpty() ? $candidates : $fallbackCandidates;
        if ($pool->isEmpty()) {
            return null;
        }

        return $pool
            ->unique(fn (array $item): int => (int) $item['gateway']->id)
            ->sortBy(function (array $item): array {
                $gw = $item['gateway'];
                $metrics = is_array($gw->metrics_snapshot) ? $gw->metrics_snapshot : [];
                $activeDownloads = (int) ($metrics['active_downloads'] ?? 0);

                return [
                    (int) $gw->priority,
                    $activeDownloads,
                    (int) ($metrics['net_tx_bps'] ?? $metrics['net_out_bps'] ?? 0),
                    (int) $gw->id,
                ];
            })
            ->first();
    }

    /**
     * Pick the best healthy Gateway server globally (e.g., for new uploads).
     * Prefers heartbeat-online gateways, and falls back to active configured gateways
     * when inbound heartbeats are delayed or blocked (e.g., WAF).
     */
    public function selectBestHealthy(): ?GatewayServer
    {
        $sort = static function (GatewayServer $gw): array {
            $metrics = is_array($gw->metrics_snapshot) ? $gw->metrics_snapshot : [];

            return [
                (int) $gw->priority,
                (int) ($metrics['active_downloads'] ?? 0),
                (int) ($metrics['net_tx_bps'] ?? $metrics['net_out_bps'] ?? 0),
                (int) $gw->id,
            ];
        };

        $online = GatewayServer::healthy()
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->sortBy($sort)
            ->first();

        if ($online) {
            return $online;
        }

        return GatewayServer::query()
            ->where('status', GatewayServer::STATUS_ACTIVE)
            ->whereNotNull('base_url')
            ->whereNotNull('public_url')
            ->whereNotNull('api_secret')
            ->whereNotNull('signing_secret')
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->sortBy($sort)
            ->first();
    }
}
