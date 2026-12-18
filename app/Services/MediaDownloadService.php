<?php

namespace App\Services;

use App\Models\AudioTrack;
use App\Models\SeasonArchive;
use App\Models\StorageServer;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class MediaDownloadService
{
    public function __construct(
        private readonly VipAccessService $vip,
        private readonly ExternalStorageService $storage,
    ) {}

    public function authorize(?User $user, AudioTrack $track, ?string $ip, bool $checkQuota = true): void
    {
        abort_unless($user, 401, 'Dosya indirmek için giriş yapın.');
        abort_if($track->isRenaming(), 409, 'Bu ses dosyası şu anda güncelleniyor. İşlem tamamlanana kadar bekleyin.');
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

    public function seasonArchiveResponse(SeasonArchive $archive): Response
    {
        $server = $archive->storageServer;
        $this->assertFileExists($server, $archive->file_path);
        $url = $server ? $this->storage->directArchiveUrl($server, $archive->file_path, $archive->archive_name) : null;
        $headers = ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store'];

        if ($url) {
            return redirect()->away($url)->header('Cache-Control', 'private, no-store');
        }

        if ($server) {
            return response()->streamDownload(function () use ($server, $archive) {
                @set_time_limit(0);
                $this->storage->streamToOutput($server, $archive->file_path);
            }, $archive->archive_name, $headers);
        }

        return response()->download(Storage::disk('local')->path($archive->file_path), $archive->archive_name, $headers);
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
