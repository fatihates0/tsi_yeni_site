<?php

namespace App\Services;

use App\Models\MediaItem;
use RuntimeException;

class MediaDiskScanner
{
    /** @return array{audio: int, subtitles: int, zips: int, skipped: int} */
    public function scan(MediaItem $media): array
    {
        throw new RuntimeException('Depolama sunucuları kaldırıldığı için disk taraması artık kullanılmıyor; dosyaları doğrudan Gateway üzerinden yükleyin.');
    }
}
