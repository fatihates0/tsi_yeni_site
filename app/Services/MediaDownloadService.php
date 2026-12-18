<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\StorageServer;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class MediaDownloadService
{
    public function __construct(
        private readonly VipAccessService $vip,
        private readonly ExternalStorageService $storage,
    ) {}

    public function authorize(?User $user, AudioTrack $track, ?string $ip, bool $checkQuota = true): void
    {
        abort_unless($user, 401, 'Dosya indirmek için giriş yapın.');
        abort_unless($track->probe_status === 'done' && $track->mediaItem?->status === 'published', 404, 'Ses dosyası indirmeye hazır değil.');

        $error = $this->vip->checkCanDownload($user, $track, $ip, $checkQuota);
        abort_if($error !== null, 403, $error);
    }

    public function assertFileExists(?StorageServer $server, ?string $path, ?string $externalUrl = null): void
    {
        if (! $path) {
            abort_unless($externalUrl, 404, 'Dosya depolamada bulunamadı.');

            return;
        }

        try {
            $exists = $server
                ? $this->storage->fileExists($server, $path)
                : Storage::disk('local')->exists($path);
        } catch (RuntimeException $error) {
            report($error);
            abort(502, 'Depolama sunucusundaki dosya şu anda doğrulanamıyor.');
        }

        abort_unless($exists, 404, 'Dosya depolamada bulunamadı.');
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
}
