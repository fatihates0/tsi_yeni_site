<?php

namespace App\Models;

use App\Services\VipAccessService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VipPlan extends Model
{
    public const PRICING_CYCLES = ['1', '3', '6', '12', 'lifetime'];

    protected $guarded = [];

    protected $casts = [
        'member_badge' => 'array',
        'features' => 'array',
        'allowed_channels' => 'array',
        'pricing_options' => 'array',
        'cycle_overrides' => 'array',
        'installment_options' => 'array',
        'is_popular' => 'boolean',
        'is_active' => 'boolean',
        'is_lifetime' => 'boolean',
        'allow_rollover' => 'boolean',
        'include_in_download_delay' => 'boolean',
        'all_codecs_allowed' => 'boolean',
        'monthly_price' => 'integer',
        'yearly_price' => 'integer',
        'duration_days' => 'integer',
        'priority_level' => 'integer',
        'daily_convert_limit' => 'integer',
        'weekly_convert_limit' => 'integer',
        'monthly_convert_limit' => 'integer',
        'daily_request_limit' => 'integer',
        'weekly_request_limit' => 'integer',
        'monthly_request_limit' => 'integer',
        'daily_download_limit' => 'integer',
        'weekly_download_limit' => 'integer',
        'monthly_download_limit' => 'integer',
        'daily_zip_download_limit' => 'integer',
        'weekly_zip_download_limit' => 'integer',
        'monthly_zip_download_limit' => 'integer',
        'daily_torrent_limit' => 'integer',
        'weekly_torrent_limit' => 'integer',
        'monthly_torrent_limit' => 'integer',
        'concurrent_convert_limit' => 'integer',
        'max_file_size_mb' => 'integer',
        'min_bitrate_kbps' => 'integer',
        'max_bitrate_kbps' => 'integer',
        'max_download_bitrate_kbps' => 'integer',
        'max_download_speed_kbps' => 'integer',
        'max_concurrent_downloads' => 'integer',
        'max_connections_per_download' => 'integer',
        'max_zip_size_mb' => 'integer',
        'max_zip_file_count' => 'integer',
        'max_download_list_items' => 'integer',
        'max_torrent_size_gb' => 'integer',
        'download_priority' => 'integer',
        'sort_order' => 'integer',
    ];

    public function audioCodecs(): BelongsToMany
    {
        return $this->belongsToMany(AudioCodec::class, 'vip_plan_audio_codec')
            ->orderBy('audio_codecs.sort_order')
            ->orderBy('audio_codecs.id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'vip_plan_id');
    }

    public function subscriptionHistories(): HasMany
    {
        return $this->hasMany(VipSubscriptionHistory::class, 'vip_plan_id');
    }

    /**
     * Resolve per-cycle pricing options (`1`, `3`, `6`, `12`, `lifetime`),
     * falling back to legacy `monthly_price`, `yearly_price`, and `is_lifetime` columns.
     *
     * @return array<string, int|null>
     */
    public function resolvedPricingOptions(): array
    {
        $raw = $this->pricing_options;
        if (is_array($raw) && count($raw) > 0) {
            $resolved = [];
            foreach (self::PRICING_CYCLES as $cycle) {
                $val = $raw[$cycle] ?? null;
                $resolved[$cycle] = ($val === null || $val === '') ? null : (int) $val;
            }

            return $resolved;
        }

        return [
            '1' => $this->monthly_price !== null ? (int) $this->monthly_price : null,
            '3' => null,
            '6' => null,
            '12' => $this->yearly_price !== null ? (int) $this->yearly_price : null,
            'lifetime' => $this->is_lifetime
                ? (int) ($this->yearly_price ?: $this->monthly_price ?: 0)
                : null,
        ];
    }

    /**
     * Resolve the configured price for a given billing cycle, or null if not offered.
     */
    public function priceForCycle(string $cycle): ?int
    {
        $options = $this->resolvedPricingOptions();

        return $options[$cycle] ?? null;
    }

    /**
     * Resolve effective plan configuration for a specific billing cycle,
     * merging base plan attributes with `cycle_overrides[$cycle]`.
     * Explicit null values in `cycle_overrides[$cycle]` represent unlimited.
     *
     * @return array<string, mixed>
     */
    public function effectiveConfigForCycle(?string $cycle): array
    {
        $overrides = is_array($this->cycle_overrides) ? $this->cycle_overrides : [];
        $resolvedCycle = $cycle;
        if ($resolvedCycle === null) {
            $enabledCycles = array_keys(array_filter(
                $this->resolvedPricingOptions(),
                fn (?int $price): bool => $price !== null
            ));
            if (count($enabledCycles) === 1) {
                $resolvedCycle = $enabledCycles[0];
            } elseif ($this->is_lifetime && isset($overrides['lifetime'])) {
                $resolvedCycle = 'lifetime';
            }
        }

        $cycleOverride = ($resolvedCycle !== null && isset($overrides[$resolvedCycle]) && is_array($overrides[$resolvedCycle]))
            ? $overrides[$resolvedCycle]
            : [];

        $config = [];
        foreach (VipAccessService::LIMIT_KEYS as $key) {
            if (array_key_exists($key, $cycleOverride)) {
                $val = $cycleOverride[$key];
                $config[$key] = ($val === null || $val === '') ? null : (int) $val;
            } else {
                $val = $this->{$key};
                $config[$key] = $val === null ? null : (int) $val;
            }
        }

        if (array_key_exists('allowed_channels', $cycleOverride)) {
            $channels = $cycleOverride['allowed_channels'];
            $config['allowed_channels'] = is_array($channels) && count($channels) > 0
                ? array_values(array_filter($channels))
                : null;
        } else {
            $config['allowed_channels'] = is_array($this->allowed_channels) && count($this->allowed_channels) > 0
                ? array_values($this->allowed_channels)
                : null;
        }

        $config['queue_name'] = array_key_exists('queue_name', $cycleOverride) && $cycleOverride['queue_name']
            ? (string) $cycleOverride['queue_name']
            : ($this->queue_name ?: 'convert');

        $config['allow_rollover'] = array_key_exists('allow_rollover', $cycleOverride)
            ? (bool) $cycleOverride['allow_rollover']
            : (bool) $this->allow_rollover;

        $config['include_in_download_delay'] = array_key_exists('include_in_download_delay', $cycleOverride)
            ? (bool) $cycleOverride['include_in_download_delay']
            : (bool) $this->include_in_download_delay;

        if (array_key_exists('all_codecs_allowed', $cycleOverride)) {
            $config['all_codecs_allowed'] = (bool) $cycleOverride['all_codecs_allowed'];
        } elseif (array_key_exists('audio_codec_ids', $cycleOverride) && is_array($cycleOverride['audio_codec_ids'])) {
            $config['all_codecs_allowed'] = false;
        } else {
            $config['all_codecs_allowed'] = (bool) $this->all_codecs_allowed;
        }

        $config['audio_codec_ids'] = (array_key_exists('audio_codec_ids', $cycleOverride) && is_array($cycleOverride['audio_codec_ids']))
            ? array_values(array_map('intval', $cycleOverride['audio_codec_ids']))
            : null;

        return $config;
    }

    /**
     * Build showcase feature lines dynamically from the plan's real settings
     * (optionally scoped to a specific billing cycle).
     *
     * @return array<int, string>
     */
    public function buildDynamicFeatures(?string $cycle = null): array
    {
        $cfg = $this->effectiveConfigForCycle($cycle);
        $items = [];
        if ($this->is_lifetime || $cycle === 'lifetime') {
            $items[] = 'Süresiz (Lifetime) üyelik';
        }
        $resolvePeriodQuota = static function (?int $daily, ?int $weekly, ?int $monthly): array {
            if ($daily !== null) {
                return ['period' => 'Günlük', 'limit' => $daily];
            }
            if ($weekly !== null) {
                return ['period' => 'Haftalık', 'limit' => $weekly];
            }
            if ($monthly !== null) {
                return ['period' => 'Aylık', 'limit' => $monthly];
            }

            return ['period' => 'Aylık', 'limit' => null];
        };

        $convertQuota = $resolvePeriodQuota($cfg['daily_convert_limit'], $cfg['weekly_convert_limit'], $cfg['monthly_convert_limit']);
        $hasConvertAccess = $convertQuota['limit'] === null || $convertQuota['limit'] > 0;
        if ($hasConvertAccess) {
            $items[] = $convertQuota['limit'] === null
                ? 'Sınırsız aylık ses dönüştürme'
                : "{$convertQuota['period']} {$convertQuota['limit']} ses dönüştürme hakkı";
        }

        $requestQuota = $resolvePeriodQuota($cfg['daily_request_limit'], $cfg['weekly_request_limit'], $cfg['monthly_request_limit']);
        if ($requestQuota['limit'] === null) {
            $items[] = 'Sınırsız aylık ses talebi';
        } elseif ($requestQuota['limit'] > 0) {
            $items[] = "{$requestQuota['period']} {$requestQuota['limit']} ses talebi hakkı";
        }

        $downloadQuota = $resolvePeriodQuota($cfg['daily_download_limit'], $cfg['weekly_download_limit'], $cfg['monthly_download_limit']);
        if ($downloadQuota['limit'] !== null && $downloadQuota['limit'] > 0) {
            $items[] = "{$downloadQuota['period']} {$downloadQuota['limit']} ses indirme hakkı";
        }

        $zipDownloadQuota = $resolvePeriodQuota($cfg['daily_zip_download_limit'], $cfg['weekly_zip_download_limit'], $cfg['monthly_zip_download_limit']);
        if ($zipDownloadQuota['limit'] === null) {
            $items[] = 'Sınırsız aylık paketli ZIP indirme';
        } elseif ($zipDownloadQuota['limit'] > 0) {
            $items[] = "{$zipDownloadQuota['period']} {$zipDownloadQuota['limit']} paketli ZIP indirme hakkı";
        }

        $torrentQuota = $resolvePeriodQuota($cfg['daily_torrent_limit'] ?? 0, $cfg['weekly_torrent_limit'] ?? 0, $cfg['monthly_torrent_limit'] ?? 0);
        if ($torrentQuota['limit'] === null) {
            $items[] = 'Sınırsız aylık torrent indirme';
        } elseif ($torrentQuota['limit'] > 0) {
            $items[] = "{$torrentQuota['period']} {$torrentQuota['limit']} torrent indirme hakkı";
        }
        if (($cfg['max_torrent_size_gb'] ?? null) !== null && $cfg['max_torrent_size_gb'] > 0) {
            $items[] = "Maks. {$cfg['max_torrent_size_gb']} GB torrent dosya boyutu";
        } elseif (($cfg['max_torrent_size_gb'] ?? null) === null && ($torrentQuota['limit'] === null || $torrentQuota['limit'] > 0)) {
            $items[] = 'Sınırsız torrent dosya boyutu';
        }

        if ($cfg['max_download_list_items'] === null) {
            $items[] = 'Sınırsız indirme listesi kapasitesi';
        } elseif ($cfg['max_download_list_items'] > 0) {
            $items[] = "İndirme listesinde maks. {$cfg['max_download_list_items']} içerik";
        }

        if ($hasConvertAccess && $cfg['concurrent_convert_limit'] !== null && $cfg['concurrent_convert_limit'] > 0) {
            $items[] = "Eşzamanlı {$cfg['concurrent_convert_limit']} dönüştürme işlemi";
        }

        if ($hasConvertAccess) {
            $items[] = $cfg['queue_name'] === 'vip_convert'
                ? 'VIP öncelikli dönüştürme kuyruğu'
                : 'Standart dönüştürme kuyruğu';
        }

        if ($cfg['max_file_size_mb'] !== null && $cfg['max_file_size_mb'] > 0) {
            $items[] = "Maks. {$cfg['max_file_size_mb']} MB dosya boyutu";
        }

        if ($cfg['min_bitrate_kbps'] !== null && $cfg['max_bitrate_kbps'] !== null) {
            $items[] = "{$cfg['min_bitrate_kbps']}–{$cfg['max_bitrate_kbps']} kbps bitrate aralığı";
        } elseif ($cfg['max_bitrate_kbps'] !== null) {
            $items[] = "Maks. {$cfg['max_bitrate_kbps']} kbps bitrate desteği";
        } elseif ($cfg['min_bitrate_kbps'] !== null) {
            $items[] = "Min. {$cfg['min_bitrate_kbps']} kbps bitrate desteği";
        }

        if (($cfg['max_download_bitrate_kbps'] ?? null) !== null && $cfg['max_download_bitrate_kbps'] > 0) {
            $items[] = "Maks. {$cfg['max_download_bitrate_kbps']} kbps ses indirme desteği";
        }

        if (is_array($cfg['allowed_channels']) && count($cfg['allowed_channels']) > 0) {
            $items[] = 'İzinli kanallar: '.implode(', ', $cfg['allowed_channels']);
        }

        if ($cfg['all_codecs_allowed']) {
            $items[] = 'Tüm ses codec formatlarına tam erişim';
        } else {
            if ($cfg['audio_codec_ids'] !== null) {
                $codecNames = count($cfg['audio_codec_ids']) > 0
                    ? AudioCodec::whereIn('id', $cfg['audio_codec_ids'])
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->pluck('name')
                        ->all()
                    : [];
            } else {
                $codecNames = $this->relationLoaded('audioCodecs')
                    ? $this->audioCodecs->pluck('name')->all()
                    : $this->audioCodecs()->pluck('name')->all();
            }
            if (count($codecNames) > 0) {
                $preview = implode(', ', array_slice($codecNames, 0, 5));
                $extra = count($codecNames) > 5 ? ' +'.(count($codecNames) - 5).' format' : '';
                $items[] = "Codec erişimi: {$preview}{$extra}";
            }
        }

        $items[] = $this->billing_cycle_mode === 'calendar'
            ? 'Takvim ayına göre aylık kota yenileme'
            : 'VIP başlangıç tarihine göre aylık yenileme';

        if ($cfg['allow_rollover']) {
            $items[] = 'Kullanılmayan aylık haklar sonraki aya devreder';
        }

        if ($cfg['include_in_download_delay']) {
            $items[] = 'Gecikmeli ses dosyalarında bekleme süresi uygulanır';
        } else {
            $items[] = 'Gecikmeli ses dosyalarına beklemeden anında erişim';
        }

        return $items;
    }
}
