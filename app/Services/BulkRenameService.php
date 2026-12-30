<?php

namespace App\Services;

use App\Events\MediaAudioTracksUpdated;
use App\Jobs\ProcessBulkRenameItemJob;
use App\Models\AudioEdition;
use App\Models\AudioSource;
use App\Models\AudioTrack;
use App\Models\BulkRenameBatch;
use App\Models\BulkRenameItem;
use App\Models\GatewayFileReplica;
use App\Models\GatewayServer;
use App\Models\TrackSubtitle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class BulkRenameService
{
    public function __construct(
        private readonly GatewayClientService $gateways,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * @param  array{search: string, replace: string, case_sensitive?: bool, target_scope?: string, sync_source_mapping?: bool}  $options
     * @return array<string, mixed>
     */
    public function preview(array $options): array
    {
        $search = (string) ($options['search'] ?? '');
        $replace = (string) ($options['replace'] ?? '');
        $caseSensitive = (bool) ($options['case_sensitive'] ?? true);
        $targetScope = in_array($options['target_scope'] ?? 'all', ['all', 'audio', 'subtitle'], true)
            ? (string) $options['target_scope']
            : 'all';
        $syncSourceMapping = (bool) ($options['sync_source_mapping'] ?? true);

        if (trim($search) === '') {
            throw new InvalidArgumentException('Aranacak değer boş olamaz.');
        }

        $sourceContext = $this->resolveSourceContext($search, $replace);
        $targetSource = $syncSourceMapping ? $sourceContext['to_source'] : null;

        $candidates = [];

        if ($targetScope === 'all' || $targetScope === 'audio') {
            $tracks = AudioTrack::with([
                'mediaItem:id,title',
                'gatewayServer:id,name',
                'audioSourceRef:id,name,file_label',
            ])
                ->whereNotNull('file_name')
                ->where('file_name', '!=', '')
                ->orderBy('id')
                ->get();

            foreach ($tracks as $track) {
                if (! $this->containsToken((string) $track->file_name, $search, $caseSensitive)) {
                    continue;
                }

                $newFileName = $this->replaceToken((string) $track->file_name, $search, $replace, $caseSensitive);
                if ($newFileName === $track->file_name) {
                    continue;
                }

                $oldFilePath = (string) ($track->file_path ?: $track->file_name);
                $newFilePath = $this->buildNewFilePath($oldFilePath, (string) $track->file_name, $newFileName);

                $newSourceId = $track->audio_source_id;
                $oldSourceName = $track->audioSourceRef?->name;
                $newSourceName = $oldSourceName;
                $sourceChanged = false;

                if ($targetSource && $track->audio_source_id !== $targetSource->id) {
                    $newSourceId = $targetSource->id;
                    $newSourceName = $targetSource->name;
                    $sourceChanged = true;
                }

                $candidates[] = [
                    'item_type' => 'audio',
                    'item_id' => $track->id,
                    'media_item_id' => $track->media_item_id,
                    'media_title' => $track->mediaItem?->title ?? '—',
                    'gateway_server_id' => $track->gateway_server_id,
                    'gateway_name' => $track->gatewayServer?->name ?? 'Yerel Disk',
                    'old_file_name' => (string) $track->file_name,
                    'new_file_name' => $newFileName,
                    'old_file_path' => $oldFilePath,
                    'new_file_path' => $newFilePath,
                    'old_audio_source_id' => $track->audio_source_id,
                    'new_audio_source_id' => $newSourceId,
                    'old_source_name' => $oldSourceName,
                    'new_source_name' => $newSourceName,
                    'source_changed' => $sourceChanged,
                    'has_conflict' => false,
                    'conflict_reason' => null,
                ];
            }
        }

        if ($targetScope === 'all' || $targetScope === 'subtitle') {
            $subtitles = TrackSubtitle::with([
                'audioTrack:id,media_item_id',
                'audioTrack.mediaItem:id,title',
                'gatewayServer:id,name',
            ])
                ->whereNotNull('file_name')
                ->where('file_name', '!=', '')
                ->orderBy('id')
                ->get();

            foreach ($subtitles as $subtitle) {
                if (! $this->containsToken((string) $subtitle->file_name, $search, $caseSensitive)) {
                    continue;
                }

                $newFileName = $this->replaceToken((string) $subtitle->file_name, $search, $replace, $caseSensitive);
                if ($newFileName === $subtitle->file_name) {
                    continue;
                }

                $oldFilePath = (string) ($subtitle->file_path ?: $subtitle->file_name);
                $newFilePath = $this->buildNewFilePath($oldFilePath, (string) $subtitle->file_name, $newFileName);

                $candidates[] = [
                    'item_type' => 'subtitle',
                    'item_id' => $subtitle->id,
                    'media_item_id' => $subtitle->media_item_id ?? $subtitle->audioTrack?->media_item_id,
                    'media_title' => $subtitle->audioTrack?->mediaItem?->title ?? '—',
                    'gateway_server_id' => $subtitle->gateway_server_id,
                    'gateway_name' => $subtitle->gatewayServer?->name ?? 'Yerel Disk',
                    'old_file_name' => (string) $subtitle->file_name,
                    'new_file_name' => $newFileName,
                    'old_file_path' => $oldFilePath,
                    'new_file_path' => $newFilePath,
                    'old_audio_source_id' => null,
                    'new_audio_source_id' => null,
                    'old_source_name' => null,
                    'new_source_name' => null,
                    'source_changed' => false,
                    'has_conflict' => false,
                    'conflict_reason' => null,
                ];
            }
        }

        $candidates = $this->detectConflicts($candidates);

        $audioCount = 0;
        $subtitleCount = 0;
        $conflictCount = 0;
        $sourceUpdatesCount = 0;

        foreach ($candidates as $item) {
            if ($item['item_type'] === 'audio') {
                $audioCount++;
            } else {
                $subtitleCount++;
            }
            if ($item['has_conflict']) {
                $conflictCount++;
            }
            if ($item['source_changed']) {
                $sourceUpdatesCount++;
            }
        }

        $maxPreview = 500;

        return [
            'summary' => [
                'total_matched' => count($candidates),
                'audio_count' => $audioCount,
                'subtitle_count' => $subtitleCount,
                'conflict_count' => $conflictCount,
                'ready_count' => count($candidates) - $conflictCount,
                'source_updates_count' => $sourceUpdatesCount,
            ],
            'source_mapping' => [
                'from_source' => $sourceContext['from_source'] ? [
                    'id' => $sourceContext['from_source']->id,
                    'name' => $sourceContext['from_source']->name,
                    'file_label' => $sourceContext['from_source']->file_label,
                ] : null,
                'to_source' => $sourceContext['to_source'] ? [
                    'id' => $sourceContext['to_source']->id,
                    'name' => $sourceContext['to_source']->name,
                    'file_label' => $sourceContext['to_source']->file_label,
                ] : null,
            ],
            'preview_truncated' => count($candidates) > $maxPreview,
            'items' => array_slice($candidates, 0, $maxPreview),
            'all_items' => $candidates,
        ];
    }

    /**
     * @param  array{search: string, replace: string, case_sensitive?: bool, target_scope?: string, sync_source_mapping?: bool, skip_conflicts?: bool}  $options
     */
    public function execute(User $actor, array $options): BulkRenameBatch
    {
        $preview = $this->preview($options);
        $skipConflicts = (bool) ($options['skip_conflicts'] ?? true);

        if ($preview['summary']['total_matched'] === 0) {
            throw new InvalidArgumentException('Eşleşen dosya bulunamadı.');
        }

        if (! $skipConflicts && $preview['summary']['conflict_count'] > 0) {
            throw new InvalidArgumentException('Çakışan dosya adları mevcut. Lütfen çakışmaları çözün veya çakışanları atla seçeneğini kullanın.');
        }

        $executableItems = array_values(array_filter(
            $preview['all_items'],
            static fn (array $item): bool => ! $item['has_conflict']
        ));

        if ($executableItems === []) {
            throw new InvalidArgumentException('Yeniden adlandırılabilecek çakışmasız dosya bulunamadı.');
        }

        $batch = DB::transaction(function () use ($actor, $options, $preview, $executableItems): BulkRenameBatch {
            $batch = BulkRenameBatch::create([
                'user_id' => $actor->id,
                'search' => (string) $options['search'],
                'replace' => (string) $options['replace'],
                'case_sensitive' => (bool) ($options['case_sensitive'] ?? true),
                'target_scope' => (string) ($options['target_scope'] ?? 'all'),
                'sync_source_mapping' => (bool) ($options['sync_source_mapping'] ?? true),
                'target_audio_source_id' => $preview['source_mapping']['to_source']['id'] ?? null,
                'status' => 'processing',
                'total_items' => count($executableItems),
                'skipped_items' => $preview['summary']['conflict_count'],
                'started_at' => now(),
            ]);

            $now = now();
            $rows = [];
            foreach ($executableItems as $item) {
                $rows[] = [
                    'batch_id' => $batch->id,
                    'item_type' => $item['item_type'],
                    'item_id' => $item['item_id'],
                    'media_item_id' => $item['media_item_id'],
                    'gateway_server_id' => $item['gateway_server_id'],
                    'old_file_name' => $item['old_file_name'],
                    'new_file_name' => $item['new_file_name'],
                    'old_file_path' => $item['old_file_path'],
                    'new_file_path' => $item['new_file_path'],
                    'old_audio_source_id' => $item['old_audio_source_id'],
                    'new_audio_source_id' => $item['new_audio_source_id'],
                    'old_source_name' => $item['old_source_name'],
                    'new_source_name' => $item['new_source_name'],
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 250) as $chunk) {
                BulkRenameItem::insert($chunk);
            }

            return $batch;
        });

        $this->auditLog->log(
            actor: $actor,
            action: 'admin.bulk_rename.started',
            module: 'media',
            targetType: BulkRenameBatch::class,
            targetId: $batch->id,
            metadata: [
                'search' => $batch->search,
                'replace' => $batch->replace,
                'target_scope' => $batch->target_scope,
                'total_items' => $batch->total_items,
                'skipped_items' => $batch->skipped_items,
            ],
        );

        $itemIds = BulkRenameItem::where('batch_id', $batch->id)->pluck('id');
        foreach ($itemIds as $itemId) {
            ProcessBulkRenameItemJob::dispatch((int) $itemId);
        }

        return $batch->fresh();
    }

    public function processItem(BulkRenameItem $item): void
    {
        $item->forceFill([
            'status' => 'processing',
            'attempts' => $item->attempts + 1,
            'error_message' => null,
        ])->save();

        try {
            if ($item->item_type === 'audio') {
                $this->processAudioTrackItem($item);
            } else {
                $this->processSubtitleItem($item);
            }

            $item->forceFill([
                'status' => 'succeeded',
                'error_message' => null,
                'processed_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $item->forceFill([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'processed_at' => now(),
            ])->save();
        }

        $this->refreshBatchProgress($item->batch_id);
    }

    public function retryFailed(BulkRenameBatch $batch, User $actor): BulkRenameBatch
    {
        $failedIds = $batch->items()->where('status', 'failed')->pluck('id')->all();
        if ($failedIds === []) {
            return $batch;
        }

        $batch->items()->whereIn('id', $failedIds)->update([
            'status' => 'pending',
            'error_message' => null,
            'processed_at' => null,
        ]);

        $batch->forceFill([
            'status' => 'processing',
            'finished_at' => null,
        ])->save();

        $this->refreshBatchProgress($batch->id);

        $this->auditLog->log(
            actor: $actor,
            action: 'admin.bulk_rename.retried',
            module: 'media',
            targetType: BulkRenameBatch::class,
            targetId: $batch->id,
            metadata: ['retried_count' => count($failedIds)],
        );

        foreach ($failedIds as $itemId) {
            ProcessBulkRenameItemJob::dispatch((int) $itemId);
        }

        return $batch->fresh();
    }

    public function refreshBatchProgress(int $batchId): void
    {
        DB::transaction(function () use ($batchId): void {
            $batch = BulkRenameBatch::whereKey($batchId)->lockForUpdate()->first();
            if (! $batch) {
                return;
            }

            $succeeded = BulkRenameItem::where('batch_id', $batchId)->where('status', 'succeeded')->count();
            $failed = BulkRenameItem::where('batch_id', $batchId)->where('status', 'failed')->count();
            $processed = $succeeded + $failed;

            $status = 'processing';
            $finishedAt = null;

            if ($processed >= $batch->total_items) {
                $status = $failed > 0 ? ($succeeded > 0 ? 'completed_with_errors' : 'failed') : 'completed';
                $finishedAt = now();
            }

            $batch->forceFill([
                'processed_items' => $processed,
                'succeeded_items' => $succeeded,
                'failed_items' => $failed,
                'status' => $status,
                'finished_at' => $finishedAt,
            ])->save();
        });
    }

    private function processAudioTrackItem(BulkRenameItem $item): void
    {
        $track = AudioTrack::with('gatewayServer')->find($item->item_id);
        if (! $track) {
            throw new RuntimeException("Ses kaydı (#{$item->item_id}) bulunamadı.");
        }

        $this->renamePhysicalFile(
            gateway: $track->gatewayServer,
            fileableType: $track->getMorphClass(),
            fileableId: $track->id,
            oldPath: $item->old_file_path,
            newPath: $item->new_file_path,
        );

        $updateData = [
            'file_name' => $item->new_file_name,
            'file_path' => $item->new_file_path,
        ];

        if ($item->new_audio_source_id !== null) {
            $updateData['audio_source_id'] = $item->new_audio_source_id;
        }

        AudioTrack::withoutEvents(function () use ($track, $updateData): void {
            $track->forceFill($updateData)->save();
        });

        if ($track->media_item_id) {
            MediaAudioTracksUpdated::dispatch((int) $track->media_item_id);
        }
    }

    private function processSubtitleItem(BulkRenameItem $item): void
    {
        $subtitle = TrackSubtitle::with('gatewayServer')->find($item->item_id);
        if (! $subtitle) {
            throw new RuntimeException("Altyazı kaydı (#{$item->item_id}) bulunamadı.");
        }

        $this->renamePhysicalFile(
            gateway: $subtitle->gatewayServer,
            fileableType: $subtitle->getMorphClass(),
            fileableId: $subtitle->id,
            oldPath: $item->old_file_path,
            newPath: $item->new_file_path,
        );

        $subtitle->forceFill([
            'file_name' => $item->new_file_name,
            'file_path' => $item->new_file_path,
            'public_url' => null,
        ])->save();
    }

    private function renamePhysicalFile(
        ?GatewayServer $gateway,
        string $fileableType,
        int $fileableId,
        string $oldPath,
        string $newPath,
    ): void {
        if ($oldPath === $newPath) {
            return;
        }

        if ($gateway && $gateway->effectiveBaseUrl() && $gateway->api_secret) {
            $this->gateways->renameFile($gateway, [
                'old_path' => $oldPath,
                'new_path' => $newPath,
            ]);

            GatewayFileReplica::where('gateway_server_id', $gateway->id)
                ->where('fileable_type', $fileableType)
                ->where('fileable_id', $fileableId)
                ->where('file_path', $oldPath)
                ->update(['file_path' => $newPath]);

            return;
        }

        $disk = Storage::disk('local');
        if ($disk->exists($oldPath)) {
            $dir = dirname($newPath);
            if ($dir !== '.' && $dir !== '') {
                $disk->makeDirectory($dir);
            }
            if (! $disk->move($oldPath, $newPath)) {
                throw new RuntimeException("Yerel dosya taşınamadı: {$oldPath}");
            }

            return;
        }

        if ($disk->exists($newPath)) {
            return;
        }

        throw new RuntimeException("Kaynak dosya depolamada bulunamadı: {$oldPath}");
    }

    /**
     * @return array{from_source: ?AudioSource, to_source: ?AudioSource}
     */
    private function resolveSourceContext(string $search, string $replace): array
    {
        $sources = AudioSource::query()->orderBy('sort_order')->orderBy('id')->get();
        $searchLower = mb_strtolower(trim($search));
        $replaceLower = mb_strtolower(trim($replace));

        $toSource = null;
        $fromSource = null;

        foreach ($sources as $source) {
            $labelLower = mb_strtolower(trim((string) ($source->file_label ?: $source->name)));
            $nameLower = mb_strtolower(trim((string) $source->name));

            if ($replaceLower !== '' && ($labelLower === $replaceLower || $nameLower === $replaceLower)) {
                $toSource = $source;
            }
            if ($labelLower === $searchLower || $nameLower === $searchLower) {
                $fromSource = $source;
            }
        }

        if ($toSource && ! $fromSource) {
            $keys = array_map(static fn ($k): string => mb_strtolower(trim((string) $k)), $toSource->matching_keys ?? []);
            if (in_array($searchLower, $keys, true)) {
                $fromSource = $toSource;
            }
        }

        return [
            'from_source' => $fromSource,
            'to_source' => $toSource,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private function detectConflicts(array $candidates): array
    {
        $targetCounts = [];
        foreach ($candidates as $item) {
            $key = $item['item_type'].':'.($item['gateway_server_id'] ?? 'local').':'.$item['new_file_path'];
            $targetCounts[$key] = ($targetCounts[$key] ?? 0) + 1;
        }

        $existingAudioPaths = AudioTrack::query()
            ->select(['id', 'gateway_server_id', 'file_path'])
            ->get()
            ->groupBy(fn (AudioTrack $t): string => ($t->gateway_server_id ?? 'local').':'.$t->file_path);

        $existingSubtitlePaths = TrackSubtitle::query()
            ->select(['id', 'gateway_server_id', 'file_path'])
            ->get()
            ->groupBy(fn (TrackSubtitle $s): string => ($s->gateway_server_id ?? 'local').':'.$s->file_path);

        foreach ($candidates as &$item) {
            $newFileName = (string) $item['new_file_name'];
            if (
                $newFileName === ''
                || str_contains($newFileName, '/')
                || str_contains($newFileName, '\\')
                || str_contains($newFileName, '..')
                || str_contains($newFileName, "\0")
            ) {
                $item['has_conflict'] = true;
                $item['conflict_reason'] = 'Hedef dosya adı geçersiz karakterler içeriyor.';

                continue;
            }

            $batchKey = $item['item_type'].':'.($item['gateway_server_id'] ?? 'local').':'.$item['new_file_path'];
            if (($targetCounts[$batchKey] ?? 0) > 1) {
                $item['has_conflict'] = true;
                $item['conflict_reason'] = 'Toplu işlem içinde aynı hedef dosya adına sahip başka bir dosya var.';

                continue;
            }

            $dbKey = ($item['gateway_server_id'] ?? 'local').':'.$item['new_file_path'];
            $existing = $item['item_type'] === 'audio'
                ? ($existingAudioPaths[$dbKey] ?? collect())
                : ($existingSubtitlePaths[$dbKey] ?? collect());

            $otherExists = $existing->contains(fn ($row): bool => (int) $row->id !== (int) $item['item_id']);
            if ($otherExists) {
                $item['has_conflict'] = true;
                $item['conflict_reason'] = 'Hedef dosya yolu veritabanında başka bir kayıt tarafından zaten kullanılıyor.';
            }
        }
        unset($item);

        return $candidates;
    }

    private function containsToken(string $haystack, string $needle, bool $caseSensitive): bool
    {
        return $caseSensitive
            ? str_contains($haystack, $needle)
            : mb_stripos($haystack, $needle) !== false;
    }

    private function replaceToken(string $haystack, string $search, string $replace, bool $caseSensitive): string
    {
        return $caseSensitive
            ? str_replace($search, $replace, $haystack)
            : str_ireplace($search, $replace, $haystack);
    }

    private function buildNewFilePath(string $oldFilePath, string $oldFileName, string $newFileName): string
    {
        $dir = dirname($oldFilePath);
        if ($dir === '.' || $dir === '') {
            return $newFileName;
        }

        if (str_ends_with($oldFilePath, '/'.$oldFileName)) {
            return substr($oldFilePath, 0, -strlen($oldFileName)).$newFileName;
        }

        return $dir.'/'.$newFileName;
    }

    /**
     * @return array<string, mixed>
     */
    public function previewEditionImpact(
        AudioEdition $edition,
        string $newName,
        string $newPosition,
        int $page = 1,
        int $perPage = 15,
    ): array {
        $built = $this->buildEditionCandidates($edition, $newName, $newPosition);
        $candidates = $built['candidates'];
        $total = count($candidates);
        $perPage = max(5, min(50, $perPage));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($lastPage, $page));
        $offset = ($page - 1) * $perPage;

        return [
            'summary' => [
                'edition_id' => $edition->id,
                'old_name' => $edition->name,
                'new_name' => $newName,
                'old_filename_position' => $edition->filename_position ?? 'after_year',
                'new_filename_position' => $newPosition,
                'affected_tracks_count' => $built['affected_tracks_count'],
                'total_files' => $total,
                'audio_count' => $built['audio_count'],
                'subtitle_count' => $built['subtitle_count'],
                'conflict_count' => $built['conflict_count'],
            ],
            'items' => array_slice($candidates, $offset, $perPage),
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    public function executeEditionRenameBatch(
        User $actor,
        AudioEdition $edition,
        string $oldName,
        string $newName,
        string $newPosition,
    ): ?BulkRenameBatch {
        $built = $this->buildEditionCandidates($edition, $newName, $newPosition);
        $executableItems = array_values(array_filter(
            $built['candidates'],
            static fn (array $item): bool => ! $item['has_conflict']
        ));

        if ($executableItems === []) {
            return null;
        }

        $batch = DB::transaction(function () use ($actor, $oldName, $newName, $built, $executableItems): BulkRenameBatch {
            $batch = BulkRenameBatch::create([
                'user_id' => $actor->id,
                'search' => $oldName,
                'replace' => $newName,
                'case_sensitive' => true,
                'target_scope' => 'all',
                'sync_source_mapping' => false,
                'target_audio_source_id' => null,
                'status' => 'processing',
                'total_items' => count($executableItems),
                'skipped_items' => $built['conflict_count'],
                'started_at' => now(),
            ]);

            $now = now();
            $rows = [];
            foreach ($executableItems as $item) {
                $rows[] = [
                    'batch_id' => $batch->id,
                    'item_type' => $item['item_type'],
                    'item_id' => $item['item_id'],
                    'media_item_id' => $item['media_item_id'],
                    'gateway_server_id' => $item['gateway_server_id'],
                    'old_file_name' => $item['old_file_name'],
                    'new_file_name' => $item['new_file_name'],
                    'old_file_path' => $item['old_file_path'],
                    'new_file_path' => $item['new_file_path'],
                    'old_audio_source_id' => null,
                    'new_audio_source_id' => null,
                    'old_source_name' => null,
                    'new_source_name' => null,
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 250) as $chunk) {
                BulkRenameItem::insert($chunk);
            }

            return $batch;
        });

        $this->auditLog->log(
            actor: $actor,
            action: 'admin.edition_rename.started',
            module: 'media',
            targetType: BulkRenameBatch::class,
            targetId: $batch->id,
            metadata: [
                'edition_id' => $edition->id,
                'old_name' => $oldName,
                'new_name' => $newName,
                'total_items' => $batch->total_items,
                'skipped_items' => $batch->skipped_items,
            ],
        );

        $itemIds = BulkRenameItem::where('batch_id', $batch->id)->pluck('id');
        foreach ($itemIds as $itemId) {
            ProcessBulkRenameItemJob::dispatch((int) $itemId);
        }

        return $batch->fresh();
    }

    /**
     * @return array{
     *     candidates: list<array<string, mixed>>,
     *     affected_tracks_count: int,
     *     audio_count: int,
     *     subtitle_count: int,
     *     conflict_count: int
     * }
     */
    private function buildEditionCandidates(AudioEdition $edition, string $newName, string $newPosition): array
    {
        $namer = app(AudioFileNamer::class);

        $tracks = AudioTrack::with([
            'mediaItem',
            'gatewayServer:id,name',
            'audioSourceRef:id,name,file_label',
            'audioEditionRef:id,name,filename_position',
            'subtitles.gatewayServer:id,name',
        ])
            ->where(function ($q) use ($edition): void {
                $q->where('audio_edition_id', $edition->id)
                    ->orWhereJsonContains('audio_edition_ids', $edition->id);
            })
            ->orderBy('id')
            ->get();

        $allEditionIds = $tracks
            ->flatMap(fn (AudioTrack $t) => is_array($t->audio_edition_ids) ? $t->audio_edition_ids : [])
            ->filter()
            ->unique()
            ->values()
            ->all();

        $editionsById = $allEditionIds !== []
            ? AudioEdition::whereIn('id', $allEditionIds)->orderBy('sort_order')->orderBy('id')->get()->keyBy('id')
            : collect();

        $candidates = [];

        foreach ($tracks as $track) {
            if (! $track->mediaItem || empty($track->file_name)) {
                continue;
            }

            $ids = is_array($track->audio_edition_ids) ? array_values(array_filter($track->audio_edition_ids)) : [];
            $editionsList = null;
            if ($ids !== []) {
                $editionsList = collect($ids)
                    ->map(fn ($id) => $editionsById->get((int) $id))
                    ->filter()
                    ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                    ->map(fn (AudioEdition $ed) => [
                        'name' => (int) $ed->id === (int) $edition->id ? $newName : $ed->name,
                        'position' => (int) $ed->id === (int) $edition->id ? $newPosition : ($ed->filename_position ?? 'after_year'),
                    ])
                    ->values()
                    ->all();
            }

            $simEditionName = (int) $track->audio_edition_id === (int) $edition->id ? $newName : $track->edition;
            $simEditionPos = (int) $track->audio_edition_id === (int) $edition->id
                ? $newPosition
                : ($track->audioEditionRef?->filename_position ?? 'after_year');

            $ext = strtolower(pathinfo((string) ($track->file_path ?: $track->file_name), PATHINFO_EXTENSION) ?: 'ac3');
            $newTrackFileName = $namer->build(
                $track->mediaItem,
                $track->episode_code,
                $track->bitrate,
                $track->fps,
                $track->channels,
                $track->codec,
                $track->audioSourceRef?->file_label ?: $track->audio_source ?: $track->source_release,
                $ext,
                $simEditionName,
                $simEditionPos,
                $track->audio_sub_source,
                $editionsList,
            );

            if ($newTrackFileName !== $track->file_name) {
                $oldFilePath = (string) ($track->file_path ?: $track->file_name);
                $newFilePath = $this->buildNewFilePath($oldFilePath, (string) $track->file_name, $newTrackFileName);

                $candidates[] = [
                    'item_type' => 'audio',
                    'item_id' => $track->id,
                    'media_item_id' => $track->media_item_id,
                    'media_title' => $track->mediaItem?->title ?? '—',
                    'gateway_server_id' => $track->gateway_server_id,
                    'gateway_name' => $track->gatewayServer?->name ?? 'Yerel Disk',
                    'old_file_name' => (string) $track->file_name,
                    'new_file_name' => $newTrackFileName,
                    'old_file_path' => $oldFilePath,
                    'new_file_path' => $newFilePath,
                    'has_conflict' => false,
                    'conflict_reason' => null,
                ];
            }

            foreach ($track->subtitles as $subtitle) {
                if (empty($subtitle->file_name)) {
                    continue;
                }

                $simTrack = clone $track;
                $simTrack->file_name = $newTrackFileName;
                $newSubFileName = $namer->buildSubtitleNameForTrack($simTrack, $track->mediaItem, (string) $subtitle->file_name);

                if ($newSubFileName !== $subtitle->file_name) {
                    $oldSubPath = (string) ($subtitle->file_path ?: $subtitle->file_name);
                    $newSubPath = $this->buildNewFilePath($oldSubPath, (string) $subtitle->file_name, $newSubFileName);

                    $candidates[] = [
                        'item_type' => 'subtitle',
                        'item_id' => $subtitle->id,
                        'media_item_id' => $track->media_item_id,
                        'media_title' => $track->mediaItem?->title ?? '—',
                        'gateway_server_id' => $subtitle->gateway_server_id,
                        'gateway_name' => $subtitle->gatewayServer?->name ?? 'Yerel Disk',
                        'old_file_name' => (string) $subtitle->file_name,
                        'new_file_name' => $newSubFileName,
                        'old_file_path' => $oldSubPath,
                        'new_file_path' => $newSubPath,
                        'has_conflict' => false,
                        'conflict_reason' => null,
                    ];
                }
            }
        }

        $candidates = $this->detectConflicts($candidates);

        $audioCount = 0;
        $subtitleCount = 0;
        $conflictCount = 0;
        foreach ($candidates as $item) {
            if ($item['item_type'] === 'audio') {
                $audioCount++;
            } else {
                $subtitleCount++;
            }
            if ($item['has_conflict']) {
                $conflictCount++;
            }
        }

        return [
            'candidates' => $candidates,
            'affected_tracks_count' => $tracks->count(),
            'audio_count' => $audioCount,
            'subtitle_count' => $subtitleCount,
            'conflict_count' => $conflictCount,
        ];
    }
}
