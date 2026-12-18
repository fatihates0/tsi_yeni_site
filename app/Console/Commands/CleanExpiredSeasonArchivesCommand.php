<?php

namespace App\Console\Commands;

use App\Models\SeasonArchive;
use App\Services\ExternalStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CleanExpiredSeasonArchivesCommand extends Command
{
    protected $signature = 'season-archives:clean-expired';

    protected $description = 'Delete expired season ZIP files from storage';

    public function handle(ExternalStorageService $storage): int
    {
        $cutoff = now();
        $deleted = 0;
        $failures = 0;

        SeasonArchive::where('expires_at', '<=', $cutoff)->select('id')->eachById(
            function (SeasonArchive $candidate) use ($storage, $cutoff, &$deleted, &$failures) {
                try {
                    $deleted += (int) DB::transaction(function () use ($candidate, $storage, $cutoff): bool {
                        $archive = SeasonArchive::whereKey($candidate->id)->where('expires_at', '<=', $cutoff)
                            ->lockForUpdate()->first();
                        if (! $archive) {
                            return false;
                        }

                        if ($archive->file_path) {
                            $server = $archive->storageServer;
                            if ($server) {
                                $storage->delete($server, $archive->file_path);
                                $remains = $storage->fileExists($server, $archive->file_path);
                            } else {
                                $disk = Storage::disk('local');
                                $disk->delete($archive->file_path);
                                $remains = $disk->exists($archive->file_path);
                            }
                            if ($remains) {
                                throw new RuntimeException('Süresi dolan ZIP depolamadan silinemedi.');
                            }
                        }

                        return (bool) $archive->delete();
                    });
                } catch (Throwable $error) {
                    report($error);
                    $failures++;
                }
            }
        );

        $this->info("Silinen sezon paketi: {$deleted}. Yeniden denenecek: {$failures}.");

        return $failures ? self::FAILURE : self::SUCCESS;
    }
}
