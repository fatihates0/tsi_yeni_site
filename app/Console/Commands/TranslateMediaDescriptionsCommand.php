<?php

namespace App\Console\Commands;

use App\Models\MediaItem;
use App\Services\ImdbScraperService;
use Illuminate\Console\Command;

class TranslateMediaDescriptionsCommand extends Command
{
    protected $signature = 'media:translate-descriptions
                            {--type= : Belirli bir içerik türü (movie, series, documentary)}
                            {--dry-run : Veritabanını değiştirmeden kaç içeriğin etkileneceğini gösterir}';

    protected $description = 'İngilizce veya yabancı dilde kalmış medya özet/açıklamalarını Türkçeye çevirir.';

    public function handle(ImdbScraperService $imdb): int
    {
        $query = MediaItem::query()
            ->whereNotNull('description')
            ->where('description', '!=', '');

        if ($type = $this->option('type')) {
            $query->where('type', $type);
        }

        $dryRun = (bool) $this->option('dry-run');
        $checked = 0;
        $translated = 0;

        $query->chunkById(50, function ($items) use ($imdb, $dryRun, &$checked, &$translated) {
            foreach ($items as $item) {
                $checked++;
                $original = trim((string) $item->description);
                if ($original === '' || $imdb->isLikelyTurkish($original)) {
                    continue;
                }

                if ($dryRun) {
                    $this->line("[DRY-RUN] #{$item->id} ({$item->type}) {$item->title}");
                    $translated++;
                    continue;
                }

                $result = $imdb->translateToTurkish($original);
                if ($result !== '' && $result !== $original) {
                    $item->update(['description' => $result]);
                    $translated++;
                    $this->info("Çevrildi: #{$item->id} ({$item->type}) {$item->title}");
                }
            }
        });

        $this->info("Tamamlandı. İncelenen: {$checked}, Çevrilen: {$translated}" . ($dryRun ? ' (dry-run)' : ''));

        return self::SUCCESS;
    }
}
