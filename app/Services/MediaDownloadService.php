<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayServer;
use App\Models\SeasonArchive;
use App\Models\TrackSubtitle;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class MediaDownloadService
{
    public function __construct(
        private readonly VipAccessService $vip,
        private readonly GatewaySelectorService $gatewaySelector,
        private readonly GatewayTokenService $gatewayTokens,
    ) {}

    public function authorize(?User $user, AudioTrack $track, ?string $ip, bool $checkQuota = true): void
    {
        abort_unless($user, 401, 'Dosya indirmek için giriş yapın.');
        abort_if($track->isRenaming(), 409, 'Bu ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');
        abort_unless($track->probe_status === 'done' && $track->mediaItem?->status === 'published', 404, 'Ses dosyası indirmeye hazır değil.');

        $error = $this->vip->checkCanDownload($user, $track, $ip, $checkQuota);
        abort_if($error !== null, 403, $error);
    }

    /**
     * Resolve the best healthy Gateway server for a model, or null to use legacy storage fallback.
     *
     * @return array{gateway: GatewayServer, file_path: string}|null
     */
    public function resolveGateway(Model $model): ?array
    {
        return $this->gatewaySelector->selectForModel($model);
    }

    /**
     * Issue a signed Gateway download URL for an audio track, or null when no healthy gateway applies.
     *
     * @return array{url: string, token: string, expires_at: string, jti: string, gateway: GatewayServer}|null
     */
    public function issueTrackGatewayDownload(User $user, AudioTrack $track, ?string $ip = null): ?array
    {
        $selected = $this->resolveGateway($track);
        if (! $selected) {
            return null;
        }

        $policy = $this->vip->downloadPolicy($user);
        $ttl = (int) config('gateway.download_token_ttl_seconds', 900);
        $issued = $this->gatewayTokens->issueDownloadUrl($selected['gateway'], [
            'uid' => (int) $user->id,
            'kind' => 'track',
            'path' => $selected['file_path'],
            'name' => $track->file_name ?: basename($selected['file_path']),
            'max_bps' => $policy['max_bps'],
            'max_conns' => $policy['max_conns'],
            'prio' => $policy['prio'],
            'ip' => $this->tokenBoundIp($ip),
            'exp' => now()->addSeconds($ttl)->timestamp,
            'track_id' => (int) $track->id,
        ]);

        $issued['gateway'] = $selected['gateway'];

        return $issued;
    }

    /**
     * Issue a signed Gateway download URL for a subtitle file, or null when no healthy gateway applies.
     *
     * @return array{url: string, token: string, expires_at: string, jti: string, gateway: GatewayServer}|null
     */
    public function issueSubtitleGatewayDownload(User $user, TrackSubtitle $subtitle, ?string $ip = null): ?array
    {
        $selected = $this->resolveGateway($subtitle);
        if (! $selected) {
            return null;
        }

        $policy = $this->vip->downloadPolicy($user);
        $ttl = (int) config('gateway.subtitle_token_ttl_seconds', 900);
        $issued = $this->gatewayTokens->issueDownloadUrl($selected['gateway'], [
            'uid' => (int) $user->id,
            'kind' => 'subtitle',
            'path' => $selected['file_path'],
            'name' => $subtitle->file_name ?: basename($selected['file_path']),
            'max_bps' => $policy['max_bps'],
            'max_conns' => $policy['max_conns'],
            'prio' => $policy['prio'],
            'ip' => $this->tokenBoundIp($ip),
            'exp' => now()->addSeconds($ttl)->timestamp,
            'track_id' => $subtitle->audio_track_id ? (int) $subtitle->audio_track_id : null,
        ]);

        $issued['gateway'] = $selected['gateway'];

        return $issued;
    }

    /**
     * Issue a signed Gateway download URL for a cached season archive ZIP.
     *
     * @return array{url: string, token: string, expires_at: string, jti: string, gateway: GatewayServer}|null
     */
    public function issueSeasonArchiveGatewayDownload(User $user, SeasonArchive $archive, ?string $ip = null): ?array
    {
        $selected = $this->resolveGateway($archive);
        if (! $selected) {
            return null;
        }

        $policy = $this->vip->downloadPolicy($user);
        $ttl = (int) config('gateway.zip_token_ttl_seconds', 1800);
        $issued = $this->gatewayTokens->issueDownloadUrl($selected['gateway'], [
            'uid' => (int) $user->id,
            'kind' => 'zip_cached',
            'path' => $selected['file_path'],
            'name' => $archive->archive_name ?: basename($selected['file_path']),
            'max_bps' => $policy['max_bps'],
            'max_conns' => $policy['max_conns'],
            'prio' => $policy['prio'],
            'ip' => $this->tokenBoundIp($ip),
            'exp' => now()->addSeconds($ttl)->timestamp,
            'archive_uuid' => (string) $archive->uuid,
        ]);

        $issued['gateway'] = $selected['gateway'];

        return $issued;
    }

    /**
     * Issue an on-the-fly ZIP streaming Gateway URL when all tracks are available on one Gateway.
     *
     * @param  Collection<int, AudioTrack>  $tracks
     * @return array{url: string, token: string, expires_at: string, jti: string, gateway: GatewayServer}|null
     */
    public function issueSeasonZipStreamGatewayDownload(
        User $user,
        Collection $tracks,
        string $archiveName,
        ?string $ip = null,
    ): ?array {
        if ($tracks->isEmpty()) {
            return null;
        }

        $tracks->loadMissing('subtitles.gatewayServer');

        /** @var GatewayServer|null $gateway */
        $gateway = null;
        $items = [];
        $hashParts = [];
        $usedNames = [];

        $uniqueEntry = static function (string $entry) use (&$usedNames): string {
            $lower = strtolower($entry);
            if (! isset($usedNames[$lower])) {
                $usedNames[$lower] = 1;

                return $entry;
            }
            $usedNames[$lower]++;
            $ext = pathinfo($entry, PATHINFO_EXTENSION);
            $dir = pathinfo($entry, PATHINFO_DIRNAME);
            $stem = pathinfo($entry, PATHINFO_FILENAME);
            $prefix = ($dir !== '' && $dir !== '.') ? $dir.'/' : '';

            return $prefix.$stem.' ('.$usedNames[$lower].')'.($ext !== '' ? '.'.$ext : '');
        };

        foreach ($tracks as $track) {
            $selected = $this->resolveGateway($track);
            if (! $selected) {
                return null;
            }
            if ($gateway === null) {
                $gateway = $selected['gateway'];
            } elseif ((int) $gateway->id !== (int) $selected['gateway']->id) {
                return null;
            }

            $fileName = basename(str_replace('\\', '/', (string) $track->file_name));
            $items[] = [
                'path' => (string) $selected['file_path'],
                'name' => $uniqueEntry($fileName),
            ];
            $hashParts[] = $track->id.':'.$selected['file_path'];

            foreach ($track->subtitles as $subtitle) {
                $subSelected = $this->resolveGateway($subtitle);
                if (! $subSelected || (int) $subSelected['gateway']->id !== (int) $gateway->id) {
                    continue;
                }
                $subName = basename(str_replace('\\', '/', (string) ($subtitle->file_name ?: $subSelected['file_path'])));
                $items[] = [
                    'path' => (string) $subSelected['file_path'],
                    'name' => $uniqueEntry("subtitles/{$subName}"),
                ];
                $hashParts[] = 'sub:'.$subtitle->id.':'.$subSelected['file_path'];
            }
        }

        if (! $gateway) {
            return null;
        }

        $policy = $this->vip->downloadPolicy($user);
        $ttl = (int) config('gateway.zip_token_ttl_seconds', 1800);
        $totalBytes = (int) $tracks->sum('file_size_bytes');

        // Prefer cached physical Store-mode ZIP (<= 4 GB) so IDM/browsers get Accept-Ranges: bytes + multi-connection speed.
        if ($totalBytes <= 4 * 1024 * 1024 * 1024) {
            $hash = substr(hash('sha256', implode('|', $hashParts)), 0, 12);
            $destPath = 'season-archives/'.preg_replace('/\.zip$/i', '', $archiveName).'_'.$hash.'.zip';
            $ensured = app(GatewayClientService::class)->ensureZip($gateway, [
                'dest_path' => $destPath,
                'archive_name' => $archiveName,
                'mode' => 'store',
                'items' => $items,
            ]);
            if ($ensured !== null && ! empty($ensured['file_path'])) {
                $issued = $this->gatewayTokens->issueDownloadUrl($gateway, [
                    'uid' => (int) $user->id,
                    'kind' => 'zip_cached',
                    'path' => (string) $ensured['file_path'],
                    'name' => $archiveName,
                    'max_bps' => $policy['max_bps'],
                    'max_conns' => $policy['max_conns'],
                    'prio' => $policy['prio'],
                    'ip' => $this->tokenBoundIp($ip),
                    'exp' => now()->addSeconds($ttl)->timestamp,
                ]);
                $issued['gateway'] = $gateway;

                return $issued;
            }
        }

        $issued = $this->gatewayTokens->issueDownloadUrl($gateway, [
            'uid' => (int) $user->id,
            'kind' => 'zip_stream',
            'name' => $archiveName,
            'zip_items' => $items,
            'zip_mode' => 'store',
            'max_bps' => $policy['max_bps'],
            'max_conns' => $policy['max_conns'],
            'prio' => $policy['prio'],
            'ip' => $this->tokenBoundIp($ip),
            'exp' => now()->addSeconds($ttl)->timestamp,
        ]);

        $issued['gateway'] = $gateway;

        return $issued;
    }

    /**
     * Issue a signed Gateway download URL for a completed conversion job output.
     *
     * @return array{url: string, token: string, expires_at: string, jti: string, gateway: GatewayServer}|null
     */
    public function issueConvertGatewayDownload(User $user, ConversionJob $job, ?string $ip = null): ?array
    {
        $selected = $this->resolveGateway($job);
        if (! $selected) {
            return null;
        }

        $policy = $this->vip->downloadPolicy($user);
        $ttl = (int) config('gateway.convert_token_ttl_seconds', 14400);
        $issued = $this->gatewayTokens->issueDownloadUrl($selected['gateway'], [
            'uid' => (int) $user->id,
            'kind' => 'convert',
            'path' => $selected['file_path'],
            'name' => $job->output_file ?: basename($selected['file_path']),
            'max_bps' => $policy['max_bps'],
            'max_conns' => $policy['max_conns'],
            'prio' => $policy['prio'],
            'ip' => $this->tokenBoundIp($ip),
            'exp' => now()->addSeconds($ttl)->timestamp,
            'track_id' => $job->audio_track_id ? (int) $job->audio_track_id : null,
        ]);

        $issued['gateway'] = $selected['gateway'];

        return $issued;
    }

    public function assertFileExists(?string $path, ?string $externalUrl = null): void
    {
        if (! $path) {
            abort_unless($externalUrl, 404, 'Dosya depolamada bulunamadı.');

            return;
        }

        abort_unless(Storage::disk('local')->exists($path), 404, 'Dosya depolamada bulunamadı.');
    }

    public function seasonArchiveResponse(SeasonArchive $archive): Response
    {
        $this->assertFileExists($archive->file_path);

        return response()->download(
            Storage::disk('local')->path($archive->file_path),
            $archive->archive_name,
            ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store']
        );
    }

    /** @param iterable<AudioTrack> $tracks */
    public function record(User $user, iterable $tracks, ?string $ip, Closure $record): void
    {
        DB::transaction(function () use ($user, $tracks, $ip, $record) {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            foreach ($tracks as $track) {
                $this->authorize($account, $track, $ip);
            }
            if ($account->role !== 'admin') {
                $this->vip->incrementUsageAtomic($account, 'download');
            }
            $record();
        }, 3);
    }

    private function tokenBoundIp(?string $ip): ?string
    {
        if (! config('gateway.bind_token_ip', false) || ! $ip) {
            return null;
        }

        return $ip;
    }
}
