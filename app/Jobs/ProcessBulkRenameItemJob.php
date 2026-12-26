<?php

namespace App\Jobs;

use App\Models\BulkRenameItem;
use App\Services\BulkRenameService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessBulkRenameItemJob implements ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'dosya_guncelle';

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public int $itemId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(BulkRenameService $service): void
    {
        $item = BulkRenameItem::find($this->itemId);
        if (! $item || $item->status === 'succeeded') {
            return;
        }

        $service->processItem($item);
    }

    public function failed(?Throwable $error = null): void
    {
        $item = BulkRenameItem::find($this->itemId);
        if (! $item || $item->status === 'succeeded') {
            return;
        }

        $item->forceFill([
            'status' => 'failed',
            'error_message' => $error?->getMessage() ?: 'Beklenmeyen bir hata oluştu.',
            'processed_at' => now(),
        ])->save();

        app(BulkRenameService::class)->refreshBatchProgress($item->batch_id);
    }
}
