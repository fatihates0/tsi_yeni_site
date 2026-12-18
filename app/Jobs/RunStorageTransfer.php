<?php

namespace App\Jobs;

use App\Models\StorageTransfer;
use App\Services\StorageTransferService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunStorageTransfer implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $uniqueFor = 1900;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $transferId)
    {
        $this->onQueue('depo_tasi');
    }

    public function uniqueId(): string
    {
        return (string) $this->transferId;
    }

    public static function dispatchDue(): void
    {
        StorageTransfer::whereIn('status', StorageTransfer::ACTIVE_STATUSES)
            ->where(fn ($query) => $query->where('status', '!=', 'retained')->orWhere('cleanup_at', '<=', now()))
            ->select('id')->eachById(fn (StorageTransfer $transfer) => self::dispatch($transfer->id));
    }

    public function handle(StorageTransferService $service): void
    {
        $transfer = StorageTransfer::whereKey($this->transferId)->whereIn('status', StorageTransfer::ACTIVE_STATUSES)->first();
        if ($transfer) {
            $service->process($transfer);
        }
    }

    public function failed(?Throwable $error): void
    {
        $transfer = StorageTransfer::whereKey($this->transferId)->whereIn('status', StorageTransfer::ACTIVE_STATUSES)->first();
        if ($transfer) {
            $service = app(StorageTransferService::class);
            $resume = in_array($transfer->status, ['retained', 'cleaning'], true) ? 'inventory' : $transfer->status;
            $service->pause($transfer, $resume, $error ? $service->errorMessage($error) : 'Depolama transferi yarıda kesildi.');
        }
    }
}
