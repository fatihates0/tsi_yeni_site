<?php

namespace App\Services;

use App\Models\AudioCodec;
use App\Models\AudioEdition;
use App\Models\AudioSource;
use App\Models\FpsProfile;
use App\Models\VipPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

class SettingsBackupService
{
    private const ALLOWED_IMAGE_EXT = ['png', 'jpg', 'jpeg', 'webp', 'svg', 'gif'];

    /**
     * Build a ZIP archive containing all system settings and referenced images.
     * Caller is responsible for deleting the returned temp file.
     */
    public function createExportZip(): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Sunucuda PHP ZipArchive eklentisi yüklü değil.');
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'tsi_export_');
        if ($tmpPath === false) {
            throw new RuntimeException('Geçici yedek dosyası oluşturulamadı.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpPath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tmpPath);
            throw new RuntimeException('ZIP arşivi oluşturulamadı.');
        }

        $disk = Storage::disk('public');

        $audioSources = AudioSource::orderBy('sort_order')->orderBy('id')->get()->map(function (AudioSource $s) use ($zip, $disk) {
            $imageEntry = $this->addImageToZip($zip, $disk, $s->image_path, 'audio_sources');

            return [
                'name' => $s->name,
                'file_label' => $s->file_label,
                'matching_keys' => $s->matching_keys ?? [],
                'sub_filters' => $s->sub_filters ?? [],
                'is_active' => (bool) $s->is_active,
                'sort_order' => (int) $s->sort_order,
                'bg_color' => $s->bg_color,
                'image_entry' => $imageEntry,
            ];
        })->values()->all();

        $fpsProfiles = FpsProfile::orderBy('sort_order')->orderBy('id')->get()->map(function (FpsProfile $f) use ($zip, $disk) {
            $imageEntry = $this->addImageToZip($zip, $disk, $f->image_path, 'fps_profiles');

            return [
                'name' => $f->name,
                'matching_keys' => $f->matching_keys ?? [],
                'is_active' => (bool) $f->is_active,
                'sort_order' => (int) $f->sort_order,
                'image_entry' => $imageEntry,
            ];
        })->values()->all();

        $audioEditions = AudioEdition::orderBy('sort_order')->orderBy('id')->get()->map(function (AudioEdition $e) use ($zip, $disk) {
            $imageEntry = $this->addImageToZip($zip, $disk, $e->image_path, 'audio_editions');

            return [
                'name' => $e->name,
                'filename_position' => $e->filename_position ?: 'after_year',
                'matching_keys' => $e->matching_keys ?? [],
                'is_active' => (bool) $e->is_active,
                'sort_order' => (int) $e->sort_order,
                'image_entry' => $imageEntry,
            ];
        })->values()->all();

        $audioCodecs = AudioCodec::orderBy('sort_order')->orderBy('id')->get()->map(function (AudioCodec $c) use ($zip, $disk) {
            $imageEntry = $this->addImageToZip($zip, $disk, $c->image_path, 'audio_codecs');

            return [
                'name' => $c->name,
                'matching_keys' => $c->matching_keys ?? [],
                'is_active' => (bool) $c->is_active,
                'sort_order' => (int) $c->sort_order,
                'image_entry' => $imageEntry,
            ];
        })->values()->all();

        $vipPlans = VipPlan::with('audioCodecs:id,name')->orderBy('sort_order')->orderBy('id')->get()->map(function (VipPlan $p) {
            return [
                'name' => $p->name,
                'slug' => $p->slug,
                'badge' => $p->badge,
                'description' => $p->description,
                'monthly_price' => (int) $p->monthly_price,
                'yearly_price' => (int) $p->yearly_price,
                'currency' => $p->currency ?: 'TRY',
                'duration_days' => $p->duration_days,
                'is_lifetime' => (bool) $p->is_lifetime,
                'billing_cycle_mode' => $p->billing_cycle_mode ?: 'anniversary',
                'allow_rollover' => (bool) $p->allow_rollover,
                'include_in_download_delay' => (bool) $p->include_in_download_delay,
                'priority_level' => (int) $p->priority_level,
                'queue_name' => $p->queue_name ?: 'convert',
                'all_codecs_allowed' => (bool) $p->all_codecs_allowed,
                'allowed_codec_names' => $p->audioCodecs->pluck('name')->values()->all(),
                'daily_convert_limit' => $p->daily_convert_limit,
                'weekly_convert_limit' => $p->weekly_convert_limit,
                'monthly_convert_limit' => $p->monthly_convert_limit,
                'daily_request_limit' => $p->daily_request_limit,
                'weekly_request_limit' => $p->weekly_request_limit,
                'monthly_request_limit' => $p->monthly_request_limit,
                'daily_download_limit' => $p->daily_download_limit,
                'weekly_download_limit' => $p->weekly_download_limit,
                'monthly_download_limit' => $p->monthly_download_limit,
                'daily_zip_download_limit' => $p->daily_zip_download_limit,
                'weekly_zip_download_limit' => $p->weekly_zip_download_limit,
                'monthly_zip_download_limit' => $p->monthly_zip_download_limit,
                'concurrent_convert_limit' => $p->concurrent_convert_limit,
                'max_file_size_mb' => $p->max_file_size_mb,
                'min_bitrate_kbps' => $p->min_bitrate_kbps,
                'max_bitrate_kbps' => $p->max_bitrate_kbps,
                'allowed_channels' => $p->allowed_channels ?? [],
                'features' => $p->features ?? [],
                'is_popular' => (bool) $p->is_popular,
                'is_active' => (bool) $p->is_active,
                'sort_order' => (int) $p->sort_order,
            ];
        })->values()->all();

        $payload = [
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'audio_sources' => $audioSources,
            'fps_profiles' => $fpsProfiles,
            'audio_editions' => $audioEditions,
            'audio_codecs' => $audioCodecs,
            'vip_plans' => $vipPlans,
        ];

        $zip->addFromString('settings.json', json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->close();

        return $tmpPath;
    }

    /**
     * Restore settings and bundled images from an uploaded ZIP archive.
     *
     * @return array<string, int>
     */
    public function importFromZip(string $zipPath): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Sunucuda PHP ZipArchive eklentisi yüklü değil.');
        }

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('ZIP dosyası açılamadı. Dosyanın geçerli bir ayar yedeği olduğundan emin olun.');
        }

        try {
            $rawJson = $zip->getFromName('settings.json');
            if ($rawJson === false) {
                throw new RuntimeException('ZIP arşivinde settings.json bulunamadı.');
            }

            $data = json_decode($rawJson, true);
            if (! is_array($data)) {
                throw new RuntimeException('settings.json içeriği okunamadı.');
            }

            $disk = Storage::disk('public');
            $counts = [
                'audio_sources' => 0,
                'fps_profiles' => 0,
                'audio_editions' => 0,
                'audio_codecs' => 0,
                'vip_plans' => 0,
                'images' => 0,
            ];

            DB::transaction(function () use ($data, $zip, $disk, &$counts) {
                foreach (($data['audio_sources'] ?? []) as $row) {
                    if (! is_array($row) || empty($row['name'])) {
                        continue;
                    }
                    $attrs = [
                        'matching_keys' => TrackTaxonomyMatcher::parseKeys($row['matching_keys'] ?? []),
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'sort_order' => (int) ($row['sort_order'] ?? 0),
                        'bg_color' => ! empty($row['bg_color']) ? trim((string) $row['bg_color']) : null,
                    ];
                    if (array_key_exists('file_label', $row)) {
                        $fl = trim((string) ($row['file_label'] ?? ''));
                        $attrs['file_label'] = $fl !== '' ? $fl : null;
                    }
                    if (array_key_exists('sub_filters', $row)) {
                        $attrs['sub_filters'] = TrackTaxonomyMatcher::parseSubFilters($row['sub_filters'] ?? []);
                    }
                    $restoredImage = $this->restoreImageFromZip($zip, $disk, $row['image_entry'] ?? null, 'audio_sources');
                    if ($restoredImage !== null) {
                        $attrs['image_path'] = $restoredImage;
                        $counts['images']++;
                    }
                    AudioSource::updateOrCreate(['name' => trim((string) $row['name'])], $attrs);
                    $counts['audio_sources']++;
                }

                foreach (($data['fps_profiles'] ?? []) as $row) {
                    if (! is_array($row) || empty($row['name'])) {
                        continue;
                    }
                    $attrs = [
                        'matching_keys' => TrackTaxonomyMatcher::parseKeys($row['matching_keys'] ?? []),
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'sort_order' => (int) ($row['sort_order'] ?? 0),
                    ];
                    if (array_key_exists('filename_position', $row)) {
                        $validPositions = [
                            'after_title',
                            'after_year',
                            'after_bitrate',
                            'after_fps',
                            'after_channels',
                            'after_codec',
                            'after_source',
                            'after_tsi',
                            'none',
                        ];
                        $pos = trim((string) ($row['filename_position'] ?? 'after_year'));
                        $attrs['filename_position'] = in_array($pos, $validPositions, true) ? $pos : 'after_year';
                    }
                    $restoredImage = $this->restoreImageFromZip($zip, $disk, $row['image_entry'] ?? null, 'fps_profiles');
                    if ($restoredImage !== null) {
                        $attrs['image_path'] = $restoredImage;
                        $counts['images']++;
                    }
                    FpsProfile::updateOrCreate(['name' => trim((string) $row['name'])], $attrs);
                    $counts['fps_profiles']++;
                }

                foreach (($data['audio_editions'] ?? []) as $row) {
                    if (! is_array($row) || empty($row['name'])) {
                        continue;
                    }
                    $attrs = [
                        'matching_keys' => TrackTaxonomyMatcher::parseKeys($row['matching_keys'] ?? []),
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'sort_order' => (int) ($row['sort_order'] ?? 0),
                    ];
                    if (array_key_exists('filename_position', $row)) {
                        $validPositions = [
                            'after_title',
                            'after_year',
                            'after_bitrate',
                            'after_fps',
                            'after_channels',
                            'after_codec',
                            'after_source',
                            'after_tsi',
                            'none',
                        ];
                        $pos = trim((string) ($row['filename_position'] ?? 'after_year'));
                        $attrs['filename_position'] = in_array($pos, $validPositions, true) ? $pos : 'after_year';
                    }
                    $restoredImage = $this->restoreImageFromZip($zip, $disk, $row['image_entry'] ?? null, 'audio_editions');
                    if ($restoredImage !== null) {
                        $attrs['image_path'] = $restoredImage;
                        $counts['images']++;
                    }
                    AudioEdition::updateOrCreate(['name' => trim((string) $row['name'])], $attrs);
                    $counts['audio_editions']++;
                }

                foreach (($data['audio_codecs'] ?? []) as $row) {
                    if (! is_array($row) || empty($row['name'])) {
                        continue;
                    }
                    $attrs = [
                        'matching_keys' => TrackTaxonomyMatcher::parseKeys($row['matching_keys'] ?? []),
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'sort_order' => (int) ($row['sort_order'] ?? 0),
                    ];
                    if (array_key_exists('filename_position', $row)) {
                        $validPositions = [
                            'after_title',
                            'after_year',
                            'after_bitrate',
                            'after_fps',
                            'after_channels',
                            'after_codec',
                            'after_source',
                            'after_tsi',
                            'none',
                        ];
                        $pos = trim((string) ($row['filename_position'] ?? 'after_year'));
                        $attrs['filename_position'] = in_array($pos, $validPositions, true) ? $pos : 'after_year';
                    }
                    $restoredImage = $this->restoreImageFromZip($zip, $disk, $row['image_entry'] ?? null, 'audio_codecs');
                    if ($restoredImage !== null) {
                        $attrs['image_path'] = $restoredImage;
                        $counts['images']++;
                    }
                    AudioCodec::updateOrCreate(['name' => trim((string) $row['name'])], $attrs);
                    $counts['audio_codecs']++;
                }

                foreach (($data['vip_plans'] ?? []) as $row) {
                    if (! is_array($row) || empty($row['slug']) || empty($row['name'])) {
                        continue;
                    }
                    $plan = VipPlan::updateOrCreate(
                        ['slug' => trim((string) $row['slug'])],
                        [
                            'name' => trim((string) $row['name']),
                            'badge' => $row['badge'] ?? null,
                            'description' => (string) ($row['description'] ?? ''),
                            'monthly_price' => (int) ($row['monthly_price'] ?? 0),
                            'yearly_price' => (int) ($row['yearly_price'] ?? 0),
                            'currency' => $row['currency'] ?? 'TRY',
                            'duration_days' => $row['duration_days'] ?? null,
                            'is_lifetime' => (bool) ($row['is_lifetime'] ?? false),
                            'billing_cycle_mode' => in_array($row['billing_cycle_mode'] ?? '', ['anniversary', 'calendar'], true) ? $row['billing_cycle_mode'] : 'anniversary',
                            'allow_rollover' => (bool) ($row['allow_rollover'] ?? false),
                            'include_in_download_delay' => (bool) ($row['include_in_download_delay'] ?? false),
                            'priority_level' => (int) ($row['priority_level'] ?? 0),
                            'queue_name' => $row['queue_name'] ?? 'convert',
                            'all_codecs_allowed' => (bool) ($row['all_codecs_allowed'] ?? false),
                            'daily_convert_limit' => $row['daily_convert_limit'] ?? null,
                            'weekly_convert_limit' => $row['weekly_convert_limit'] ?? null,
                            'monthly_convert_limit' => $row['monthly_convert_limit'] ?? null,
                            'daily_request_limit' => $row['daily_request_limit'] ?? null,
                            'weekly_request_limit' => $row['weekly_request_limit'] ?? null,
                            'monthly_request_limit' => $row['monthly_request_limit'] ?? null,
                            'daily_download_limit' => $row['daily_download_limit'] ?? null,
                            'weekly_download_limit' => $row['weekly_download_limit'] ?? null,
                            'monthly_download_limit' => $row['monthly_download_limit'] ?? null,
                            'daily_zip_download_limit' => $row['daily_zip_download_limit'] ?? null,
                            'weekly_zip_download_limit' => $row['weekly_zip_download_limit'] ?? null,
                            'monthly_zip_download_limit' => $row['monthly_zip_download_limit'] ?? null,
                            'concurrent_convert_limit' => $row['concurrent_convert_limit'] ?? null,
                            'max_file_size_mb' => $row['max_file_size_mb'] ?? null,
                            'min_bitrate_kbps' => $row['min_bitrate_kbps'] ?? null,
                            'max_bitrate_kbps' => $row['max_bitrate_kbps'] ?? null,
                            'allowed_channels' => is_array($row['allowed_channels'] ?? null) ? $row['allowed_channels'] : null,
                            'features' => is_array($row['features'] ?? null) ? $row['features'] : [],
                            'is_popular' => (bool) ($row['is_popular'] ?? false),
                            'is_active' => (bool) ($row['is_active'] ?? true),
                            'sort_order' => (int) ($row['sort_order'] ?? 0),
                        ]
                    );
                    if (is_array($row['allowed_codec_names'] ?? null)) {
                        $codecIds = AudioCodec::whereIn('name', $row['allowed_codec_names'])->pluck('id')->all();
                        $plan->audioCodecs()->sync($codecIds);
                    }
                    $counts['vip_plans']++;
                }
            });

            return $counts;
        } finally {
            $zip->close();
        }
    }

    private function addImageToZip(ZipArchive $zip, $disk, ?string $imagePath, string $folder): ?string
    {
        if (! $imagePath || ! $disk->exists($imagePath)) {
            return null;
        }

        $safeName = basename($imagePath);
        $entry = "images/{$folder}/{$safeName}";
        $contents = $disk->get($imagePath);
        if ($contents === null) {
            return null;
        }

        $zip->addFromString($entry, $contents);

        return $entry;
    }

    private function restoreImageFromZip(ZipArchive $zip, $disk, ?string $entry, string $folder): ?string
    {
        if (! is_string($entry) || $entry === '') {
            return null;
        }

        $safeName = basename(str_replace('\\', '/', $entry));
        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
        if (! in_array($ext, self::ALLOWED_IMAGE_EXT, true)) {
            return null;
        }

        $expectedEntry = "images/{$folder}/{$safeName}";
        $contents = $zip->getFromName($expectedEntry);
        if ($contents === false) {
            return null;
        }

        $destPath = "{$folder}/{$safeName}";
        $disk->put($destPath, $contents);

        return $destPath;
    }
}
