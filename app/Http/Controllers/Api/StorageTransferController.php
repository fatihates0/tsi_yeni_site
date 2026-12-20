<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RunStorageTransfer;
use App\Models\StorageServer;
use App\Models\StorageTransfer;
use App\Services\AuditLogService;
use App\Services\ExternalStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StorageTransferController extends Controller
{
    private const FILE_FIELDS = ['id', 'source_path', 'status', 'progress', 'stage', 'error'];

    public function index(): JsonResponse
    {
        $transfers = StorageTransfer::whereIn('status', StorageTransfer::ACTIVE_STATUSES)->latest('id')->get()
            ->concat(StorageTransfer::whereNotIn('status', StorageTransfer::ACTIVE_STATUSES)->latest('id')->limit(20)->get());
        $counts = DB::table('storage_transfer_files')->where('catalog_file', true)->whereIn('storage_transfer_id', $transfers->modelKeys())
            ->selectRaw('storage_transfer_id, status, COUNT(*) AS total')
            ->groupBy('storage_transfer_id', 'status')->get()->groupBy('storage_transfer_id');

        return response()->json(['data' => $transfers->map(function (StorageTransfer $transfer) use ($counts) {
            $statuses = $counts->get($transfer->id, collect())->pluck('total', 'status');

            return [
                ...$transfer->toArray(),
                'total_files' => (int) $statuses->sum(),
                'moved_files' => (int) ($statuses['copied'] ?? 0) + (int) ($statuses['cleaned'] ?? 0) + (int) ($statuses['preserved'] ?? 0),
                'cleaned_files' => (int) ($statuses['cleaned'] ?? 0),
                'failed_files' => (int) ($statuses['failed'] ?? 0),
                'current_file' => $transfer->current_path
                    ? DB::table('storage_transfer_files')->where('catalog_file', true)->where('storage_transfer_id', $transfer->id)
                        ->where('path_hash', hash('sha256', $transfer->current_path))->first(self::FILE_FIELDS)
                    : null,
                'errors' => $statuses->has('failed')
                    ? DB::table('storage_transfer_files')->where('catalog_file', true)->where('storage_transfer_id', $transfer->id)
                        ->where('status', 'failed')->orderBy('id')->limit(10)->get(['source_path', 'error'])
                    : [],
            ];
        })]);
    }

    public function files(StorageTransfer $transfer): JsonResponse
    {
        $files = DB::table('storage_transfer_files')->where('catalog_file', true)->where('storage_transfer_id', $transfer->id)
            ->orderBy('id')->paginate(20, self::FILE_FIELDS);

        return response()->json([
            'data' => $files->items(),
            'page' => $files->currentPage(),
            'last_page' => $files->lastPage(),
        ]);
    }

    public function store(Request $request, ExternalStorageService $storage): JsonResponse
    {
        $validated = $request->validate([
            'source_server_id' => ['required', 'integer', 'exists:storage_servers,id'],
            'target_server_id' => ['required', 'integer', 'different:source_server_id', 'exists:storage_servers,id'],
        ]);
        $serverIds = [(int) $validated['source_server_id'], (int) $validated['target_server_id']];

        $transfer = DB::transaction(function () use ($serverIds, $storage): StorageTransfer {
            [$source, $target] = $this->lockPair($serverIds);
            $this->ensureAvailable($serverIds);

            $sourceRoot = rtrim($storage->transferRoot($source), '/').'/';
            $targetRoot = rtrim($storage->transferRoot($target), '/').'/';
            abort_if(str_starts_with($sourceRoot, $targetRoot) || str_starts_with($targetRoot, $sourceRoot),
                422, 'Kaynak ve hedef depolama kökleri birbirinden farklı olmalı.');

            return StorageTransfer::create([
                'source_server_id' => $source->id,
                'target_server_id' => $target->id,
                'source_name' => $source->name,
                'target_name' => $target->name,
                'source_root' => hash('sha256', $storage->transferRoot($source)),
                'target_root' => hash('sha256', $storage->transferRoot($target)),
                'status' => 'queued',
                'message' => 'Depolama transferi kuyruğa alındı.',
            ]);
        }, 3);

        app(AuditLogService::class)->log(
            actor: request()->user(),
            action: 'admin.storage_transfer.retried',
            module: 'storage',
            targetType: StorageTransfer::class,
            targetId: $transfer->id,
        );

        RunStorageTransfer::dispatch($transfer->id);

        app(AuditLogService::class)->log(
            actor: $request->user(),
            action: 'admin.storage_transfer.created',
            module: 'storage',
            targetType: StorageTransfer::class,
            targetId: $transfer->id,
            newValues: [
                'source_server_id' => $transfer->source_server_id,
                'target_server_id' => $transfer->target_server_id,
                'source_name' => $transfer->source_name,
                'target_name' => $transfer->target_name,
            ],
            request: $request,
        );

        return response()->json(['message' => $transfer->message, 'data' => $transfer], 202);
    }

    public function retry(StorageTransfer $transfer, ExternalStorageService $storage): JsonResponse
    {
        DB::transaction(function () use ($transfer, $storage) {
            $serverIds = [$transfer->source_server_id, $transfer->target_server_id];
            [$source, $target] = $this->lockPair($serverIds);
            $this->ensureAvailable($serverIds);

            $locked = StorageTransfer::whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'failed', 422, 'Yalnızca başarısız bir transfer yeniden denenebilir.');
            abort_unless(hash('sha256', $storage->transferRoot($source)) === $locked->source_root
                && hash('sha256', $storage->transferRoot($target)) === $locked->target_root,
                422, 'Transferin kayıtlı kaynak ve hedef konumlarıyla devam edin.');

            DB::table('storage_transfer_files')->where('storage_transfer_id', $locked->id)->where('status', 'failed')
                ->update(['status' => 'pending', 'progress' => 0, 'stage' => null, 'error' => null]);
            $locked->update([
                'status' => $locked->resume_status ?: 'inventory',
                'resume_status' => null,
                'cleanup_at' => null,
                'message' => 'Transfer yeniden kuyruğa alındı.',
            ]);
        }, 3);

        app(AuditLogService::class)->log(
            actor: request()->user(),
            action: 'admin.storage_transfer.retried',
            module: 'storage',
            targetType: StorageTransfer::class,
            targetId: $transfer->id,
        );

        RunStorageTransfer::dispatch($transfer->id);

        return response()->json(['message' => 'Transfer yeniden kuyruğa alındı.'], 202);
    }

    /** @return array{StorageServer, StorageServer} */
    private function lockPair(array $serverIds): array
    {
        abort_if(in_array(null, $serverIds, true), 422, 'Kaynak veya hedef sunucu artık mevcut değil.');
        $servers = StorageServer::whereIn('id', $serverIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($servers->count() === 2, 422, 'Kaynak veya hedef sunucu bulunamadı.');

        return [$servers[$serverIds[0]], $servers[$serverIds[1]]];
    }

    private function ensureAvailable(array $serverIds): void
    {
        abort_if(StorageTransfer::usingServers($serverIds)->whereIn('status', StorageTransfer::ACTIVE_STATUSES)->exists(),
            409, 'Bu sunuculardan biri başka bir depolama transferinde kullanılıyor.');
    }
}
