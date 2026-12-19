<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VipPlan extends Model
{
    public const PRICING_CYCLES = ['1', '3', '6', '12', 'lifetime'];

    protected $guarded = [];

    protected $casts = [
        'features' => 'array',
        'allowed_channels' => 'array',
        'pricing_options' => 'array',
        'is_popular' => 'boolean',
        'is_active' => 'boolean',
        'is_lifetime' => 'boolean',
        'allow_rollover' => 'boolean',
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
        'monthly_download_limit' => 'integer',
        'monthly_zip_limit' => 'integer',
        'daily_zip_download_limit' => 'integer',
        'monthly_zip_download_limit' => 'integer',
        'concurrent_convert_limit' => 'integer',
        'max_file_size_mb' => 'integer',
        'min_bitrate_kbps' => 'integer',
        'max_bitrate_kbps' => 'integer',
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
     * Build showcase feature lines dynamically from the plan's real settings.
     */
    public function buildDynamicFeatures(): array
    {
        $items = [];
        if ($this->is_lifetime) {
            $items[] = 'Süresiz (Lifetime) üyelik';
        }
        $hasConvertAccess = $this->monthly_convert_limit === null || $this->monthly_convert_limit > 0;

        if ($this->monthly_convert_limit === null) {
            $items[] = 'Sınırsız aylık ses dönüştürme';
        } elseif ($this->monthly_convert_limit > 0) {
            $items[] = "Aylık {$this->monthly_convert_limit} ses dönüştürme hakkı";
        }

        if ($hasConvertAccess && $this->daily_convert_limit !== null && $this->daily_convert_limit > 0) {
            $items[] = "Günlük maks. {$this->daily_convert_limit} dönüştürme";
        }
        if ($hasConvertAccess && $this->weekly_convert_limit !== null && $this->weekly_convert_limit > 0) {
            $items[] = "Haftalık maks. {$this->weekly_convert_limit} dönüştürme";
        }

        if ($this->monthly_request_limit === null) {
            $items[] = 'Sınırsız aylık ses talebi';
        } elseif ($this->monthly_request_limit > 0) {
            $items[] = "Aylık {$this->monthly_request_limit} ses talebi hakkı";
        }

        if ($this->monthly_download_limit !== null && $this->monthly_download_limit > 0) {
            $items[] = "Aylık {$this->monthly_download_limit} ses indirme hakkı";
        }

        if ($this->monthly_zip_limit === null) {
            $items[] = 'Sınırsız aylık sezon ZIP paketi';
        } elseif ($this->monthly_zip_limit > 0) {
            $items[] = "Aylık {$this->monthly_zip_limit} sezon ZIP paketi hakkı";
        }

        if ($this->monthly_zip_download_limit === null) {
            $items[] = 'Sınırsız aylık sezon ZIP indirme';
        } elseif ($this->monthly_zip_download_limit > 0) {
            $items[] = "Aylık {$this->monthly_zip_download_limit} sezon ZIP indirme hakkı";
        }
        if ($this->daily_zip_download_limit !== null && $this->daily_zip_download_limit > 0 && $this->monthly_zip_download_limit !== 0) {
            $items[] = "Günlük maks. {$this->daily_zip_download_limit} sezon ZIP indirme";
        }

        if ($hasConvertAccess && $this->concurrent_convert_limit !== null && $this->concurrent_convert_limit > 0) {
            $items[] = "Eşzamanlı {$this->concurrent_convert_limit} dönüştürme işlemi";
        }

        if ($hasConvertAccess) {
            $items[] = $this->queue_name === 'vip_convert'
                ? 'VIP öncelikli dönüştürme kuyruğu'
                : 'Standart dönüştürme kuyruğu';
        }

        if ($this->max_file_size_mb !== null && $this->max_file_size_mb > 0) {
            $items[] = "Maks. {$this->max_file_size_mb} MB dosya boyutu";
        }

        if ($this->min_bitrate_kbps !== null && $this->max_bitrate_kbps !== null) {
            $items[] = "{$this->min_bitrate_kbps}–{$this->max_bitrate_kbps} kbps bitrate aralığı";
        } elseif ($this->max_bitrate_kbps !== null) {
            $items[] = "Maks. {$this->max_bitrate_kbps} kbps bitrate desteği";
        } elseif ($this->min_bitrate_kbps !== null) {
            $items[] = "Min. {$this->min_bitrate_kbps} kbps bitrate desteği";
        }

        if (is_array($this->allowed_channels) && count($this->allowed_channels) > 0) {
            $items[] = 'İzinli kanallar: '.implode(', ', $this->allowed_channels);
        }

        if ($this->all_codecs_allowed) {
            $items[] = 'Tüm ses codec formatlarına tam erişim';
        } else {
            $codecNames = $this->relationLoaded('audioCodecs')
                ? $this->audioCodecs->pluck('name')->all()
                : $this->audioCodecs()->pluck('name')->all();
            if (count($codecNames) > 0) {
                $preview = implode(', ', array_slice($codecNames, 0, 5));
                $extra = count($codecNames) > 5 ? ' +'.(count($codecNames) - 5).' format' : '';
                $items[] = "Codec erişimi: {$preview}{$extra}";
            }
        }

        $items[] = $this->billing_cycle_mode === 'calendar'
            ? 'Takvim ayına göre aylık kota yenileme'
            : 'VIP başlangıç tarihine göre aylık yenileme';

        if ($this->allow_rollover) {
            $items[] = 'Kullanılmayan aylık haklar sonraki aya devreder';
        }

        return $items;
    }
}
