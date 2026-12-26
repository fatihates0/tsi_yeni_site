<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BulkRenameBatch;
use App\Services\BulkRenameService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class AdminBulkRenameController extends Controller
{
    public function __construct(
        private readonly BulkRenameService $bulkRename,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['required', 'string', 'max:255'],
            'replace' => ['required', 'string', 'max:255'],
            'case_sensitive' => ['sometimes', 'boolean'],
            'target_scope' => ['sometimes', 'string', 'in:all,audio,subtitle'],
            'sync_source_mapping' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->bulkRename->preview($validated);
            unset($result['all_items']);

            return response()->json($result);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function execute(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['required', 'string', 'max:255'],
            'replace' => ['required', 'string', 'max:255'],
            'case_sensitive' => ['sometimes', 'boolean'],
            'target_scope' => ['sometimes', 'string', 'in:all,audio,subtitle'],
            'sync_source_mapping' => ['sometimes', 'boolean'],
            'skip_conflicts' => ['sometimes', 'boolean'],
        ]);

        try {
            $batch = $this->bulkRename->execute($request->user(), $validated);
            $batch->load(['user:id,name', 'targetAudioSource:id,name,file_label']);

            return response()->json([
                'message' => "{$batch->total_items} dosya için toplu yeniden adlandırma işlemi kuyruğa alındı.",
                'data' => $batch,
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function batches(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));

        $batches = BulkRenameBatch::with(['user:id,name', 'targetAudioSource:id,name,file_label'])
            ->latest('id')
            ->paginate($perPage);

        return response()->json($batches);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $batch = BulkRenameBatch::with(['user:id,name', 'targetAudioSource:id,name,file_label'])
            ->findOrFail($id);

        $statusFilter = $request->query('status');
        $itemsQuery = $batch->items()->with('mediaItem:id,title')->orderBy('id');

        if (is_string($statusFilter) && in_array($statusFilter, ['pending', 'processing', 'succeeded', 'failed', 'skipped'], true)) {
            $itemsQuery->where('status', $statusFilter);
        }

        $items = $itemsQuery->paginate(50);

        return response()->json([
            'batch' => $batch,
            'items' => $items,
        ]);
    }

    public function retryFailed(Request $request, int $id): JsonResponse
    {
        $batch = BulkRenameBatch::findOrFail($id);

        if ($batch->failed_items <= 0) {
            return response()->json([
                'message' => 'Bu işlemde yeniden denenecek başarısız dosya bulunmuyor.',
            ], 422);
        }

        $updated = $this->bulkRename->retryFailed($batch, $request->user());
        $updated->load(['user:id,name', 'targetAudioSource:id,name,file_label']);

        return response()->json([
            'message' => 'Başarısız dosyalar yeniden kuyruğa alındı.',
            'data' => $updated,
        ]);
    }
}
