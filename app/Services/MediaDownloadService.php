<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\GatewayServer;
use App\Models\TrackSubtitle;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MediaDownloadService
{
    public function __construct(
        private readonly VipAccessService $vip,
        private readonly GatewaySelectorService $gatewaySelector,
        private readonly GatewayTokenService $gatewayTokens,
        private readonly GatewayClientService $gatewayClients,
    ) {}

    public function authorize(?User $user, AudioTrack $track, ?string $ip, bool $checkQuota = true, bool $checkDownloadBitrate = true): void
    {
        abort_unless($user, 401, 'Dosya indirmek için giriş yapın.');
        abort_if($track->isRenaming(), 409, 'Bu ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');
        abort_unless($track->probe_status === 'done' && $track->mediaItem?->status === 'published', 404, 'Ses dosyası indirmeye hazır değil.');

        $error = $this->vip->checkCanDownload($user, $track, $ip, $checkQuota, $checkDownloadBitrate);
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
     * Issue an on-the-fly ZIP streaming Gateway URL for a bulk download list.
     *
     * @param  Collection<int, AudioTrack>  $tracks
     * @return array{url: string, token: string, expires_at: string, jti: string, gateway: GatewayServer}|null
     */
    public function issueBulkZipStreamGatewayDownload(
        User $user,
        Collection $tracks,
        string $archiveName,
        ?string $ip = null,
    ): ?array {
        if ($tracks->isEmpty()) {
            return null;
        }

        \Illuminate\Database\Eloquent\Collection::make($tracks->all())->loadMissing(['mediaItem', 'subtitles.gatewayServer']);

        /** @var GatewayServer|null $gateway */
        $gateway = null;
        $items = [];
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

            $media = $track->mediaItem;
            $folder = preg_replace('/[\\\\\\/\\:\\*\\?\\"\\<\\>\\|]+/', '', (string) ($media?->title ?? 'Media')) ?: 'Media';
            if ($media?->release_year) {
                $folder .= " ({$media->release_year})";
            }
            if ($media && ($media->type === 'series' || $media->type === 'documentary') && $track->season_number) {
                $folder = sprintf('%s/Sezon %02d', $folder, $track->season_number);
            }

            $fileName = basename(str_replace('\\', '/', (string) $track->file_name));
            $items[] = [
                'path' => (string) $selected['file_path'],
                'name' => $uniqueEntry("{$folder}/{$fileName}"),
            ];

            foreach ($track->subtitles as $subtitle) {
                $subSelected = $this->resolveGateway($subtitle);
                if (! $subSelected || (int) $subSelected['gateway']->id !== (int) $gateway->id) {
                    continue;
                }
                $subName = basename(str_replace('\\', '/', (string) ($subtitle->file_name ?: $subSelected['file_path'])));
                $items[] = [
                    'path' => (string) $subSelected['file_path'],
                    'name' => $uniqueEntry("{$folder}/subtitles/{$subName}"),
                ];
            }
        }

        if (! $gateway) {
            return null;
        }

        return $this->issueZipStreamDownload($gateway, $user, $archiveName, $items, $ip);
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
            }
        }

        if (! $gateway) {
            return null;
        }

        return $this->issueZipStreamDownload($gateway, $user, $archiveName, $items, $ip);
    }

    /**
     * @param  array<int, array{path: string, name: string}>  $items
     * @return array{url: string, token: string, expires_at: string, jti: string, gateway: GatewayServer}
     */
    private function issueZipStreamDownload(
        GatewayServer $gateway,
        User $user,
        string $archiveName,
        array $items,
        ?string $ip,
    ): array {
        $policy = $this->vip->downloadPolicy($user);
        $ttl = (int) config('gateway.zip_token_ttl_seconds', 1800);
        $sessionId = $this->gatewayClients->createZipStreamSession($gateway, $items, $ttl);

        $claims = [
            'uid' => (int) $user->id,
            'kind' => 'zip_stream',
            'name' => $archiveName,
            'zip_mode' => 'store',
            'max_bps' => $policy['max_bps'],
            'max_conns' => $policy['max_conns'],
            'prio' => $policy['prio'],
            'ip' => $this->tokenBoundIp($ip),
            'exp' => now()->addSeconds($ttl)->timestamp,
        ];

        if ($sessionId !== null) {
            $claims['zip_session_id'] = $sessionId;
        } else {
            $claims['zip_items'] = $items;
        }

        $issued = $this->gatewayTokens->issueDownloadUrl($gateway, $claims);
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
