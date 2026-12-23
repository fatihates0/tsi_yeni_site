<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class SiteNotice extends Model
{
    use HasFactory;

    public const array DISPLAY_TYPES = [
        'block_top' => 'Sayfa Üstü Blok',
        'fixed_bottom' => 'Site Altında Sabit Bant',
        'floating' => 'Sağ Alt Yüzen Kart',
        'popup' => 'Popup (Modal Pencere)',
    ];

    public const array STYLES = [
        'info' => 'Bilgi (Mavi)',
        'success' => 'Başarılı / Duyuru (Yeşil)',
        'warning' => 'Uyarı (Turuncu)',
        'danger' => 'Kritik / Acil (Kırmızı)',
        'primary' => 'Marka Vurgusu (Altın)',
        'dark' => 'Sade Koyu',
    ];

    public const array DISMISS_MODES = [
        'permanent' => 'Kalıcı Olarak Kapat',
        'until_tomorrow' => 'Bugünlük Kapat (24 Saat)',
        'session' => 'Sadece Bu Oturumda Kapat',
    ];

    public const array AUDIENCE_TYPES = [
        'all' => 'Tüm Ziyaretçiler',
        'guests' => 'Sadece Misafirler',
        'authenticated' => 'Giriş Yapmış Üyeler',
        'vip' => 'Aktif VIP Üyeler',
        'non_vip' => 'VIP Olmayan Üyeler',
        'vip_plan' => 'Belirli VIP Planı',
        'role' => 'Belirli Rol',
    ];

    public const array PAGE_TARGETING_TYPES = [
        'all' => 'Tüm Sayfalar',
        'home_only' => 'Sadece Ana Sayfa',
        'specific' => 'Belirli Sayfalar',
        'exclude' => 'Hariç Tutulan Sayfalar',
    ];

    protected $fillable = [
        'title',
        'content',
        'display_type',
        'style',
        'is_active',
        'is_dismissible',
        'dismiss_mode',
        'daily_limit',
        'delay_seconds',
        'auto_hide_seconds',
        'priority',
        'audience_type',
        'audience_target_id',
        'page_targeting',
        'page_patterns',
        'action_text',
        'action_url',
        'action_new_tab',
        'starts_at',
        'ends_at',
        'dismiss_reset_at',
        'view_count',
        'dismiss_count',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_dismissible' => 'boolean',
            'action_new_tab' => 'boolean',
            'daily_limit' => 'integer',
            'delay_seconds' => 'integer',
            'auto_hide_seconds' => 'integer',
            'priority' => 'integer',
            'audience_target_id' => 'integer',
            'view_count' => 'integer',
            'dismiss_count' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'dismiss_reset_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function dismissals(): HasMany
    {
        return $this->hasMany(SiteNoticeDismissal::class, 'notice_id');
    }

    public function views(): HasMany
    {
        return $this->hasMany(SiteNoticeView::class, 'notice_id');
    }

    public function scopeCurrentlyScheduled(Builder $query, ?Carbon $now = null): Builder
    {
        $now ??= now();

        return $query
            ->where('is_active', true)
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            });
    }

    public function matchesUser(?User $user): bool
    {
        return match ($this->audience_type) {
            'all' => true,
            'guests' => $user === null,
            'authenticated' => $user !== null,
            'vip' => $user !== null && $user->vip_status === 'active',
            'non_vip' => $user === null || $user->vip_status !== 'active',
            'vip_plan' => $user !== null
                && $user->vip_status === 'active'
                && (int) $user->vip_plan_id === (int) $this->audience_target_id,
            'role' => $user !== null
                && $this->audience_target_id !== null
                && $user->roles()->where('roles.id', (int) $this->audience_target_id)->exists(),
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toPublicPayload(int $dailyViewsUsed = 0): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'content' => $this->content,
            'display_type' => $this->display_type,
            'style' => $this->style,
            'is_dismissible' => $this->is_dismissible,
            'dismiss_mode' => $this->dismiss_mode,
            'daily_limit' => $this->daily_limit,
            'daily_views_used' => $dailyViewsUsed,
            'delay_seconds' => $this->delay_seconds,
            'auto_hide_seconds' => $this->auto_hide_seconds,
            'priority' => $this->priority,
            'page_targeting' => $this->page_targeting,
            'page_patterns' => $this->page_patterns,
            'action_text' => $this->action_text,
            'action_url' => $this->action_url,
            'action_new_tab' => $this->action_new_tab,
            'dismiss_reset_at' => $this->dismiss_reset_at?->toIso8601String(),
        ];
    }
}
