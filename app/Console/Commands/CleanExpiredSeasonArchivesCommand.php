<?php

namespace App\Console\Commands;

use App\Models\SeasonArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CleanExpiredSeasonArchivesCommand extends Command
{
    protected $signature = 'season-archives:clean-expired';

    protected $description = 'Delete expired season ZIP files from storage';

    public function handle(): int
    {
        $cutoff = now();
        $deleted = 0;
        $failures = 0;

        SeasonArchive::where('expires_at', '<=', $cutoff)->select('id')->eachById(
            function (SeasonArchive $candidate) use ($cutoff, &$deleted, &$failures) {
                try {
                    $deleted += (int) DB::transaction(function () use ($candidate, $cutoff): bool {
                        $archive = SeasonArchive::whereKey($candidate->id)->where('expires_at', '<=', $cutoff)
                            ->lockForUpdate()->first();
                        if (! $archive) {
                            return false;
                        }

                        $archive->deleteStoredFile();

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
