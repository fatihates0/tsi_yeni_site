<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class GatewayServer extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_PASSIVE = 'passive';

    public const STATUS_MAINTENANCE = 'maintenance';

    public const STATUS_OFFLINE = 'offline';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PASSIVE,
        self::STATUS_MAINTENANCE,
        self::STATUS_OFFLINE,
    ];

    protected $guarded = [];

    protected $hidden = [
        'registration_token_hash',
        'api_secret',
        'signing_secret',
    ];

    protected $appends = [
        'is_online',
        'is_registered',
        'has_pending_token',
    ];

    protected function casts(): array
    {
        return [
            'api_secret' => 'encrypted',
            'signing_secret' => 'encrypted',
            'storage_config' => 'array',
            'limits_config' => 'array',
            'trusted_proxies' => 'array',
            'metrics_snapshot' => 'array',
            'alert_thresholds' => 'array',
            'ssl_enabled' => 'boolean',
            'mtls_enabled' => 'boolean',
            'priority' => 'integer',
            'uptime_seconds' => 'integer',
            'last_heartbeat_at' => 'datetime',
            'registration_token_expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (GatewayServer $server): void {
            if (empty($server->uuid)) {
                $server->uuid = (string) Str::uuid();
            }
        });
    }

    public function replicas(): HasMany
    {
        return $this->hasMany(GatewayFileReplica::class);
    }

    public function activeDownloads(): HasMany
    {
        return $this->hasMany(GatewayActiveDownload::class);
    }

    public function trafficStats(): HasMany
    {
        return $this->hasMany(GatewayTrafficStat::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(GatewayAlert::class);
    }

    public function audioTracks(): HasMany
    {
        return $this->hasMany(AudioTrack::class);
    }

    public function scopeHealthy(Builder $query): Builder
    {
        $offlineAfter = (int) config('gateway.offline_after_seconds', 90);

        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->whereNotNull('base_url')
            ->whereNotNull('public_url')
            ->whereNotNull('api_secret')
            ->whereNotNull('signing_secret')
            ->whereNotNull('last_heartbeat_at')
            ->where('last_heartbeat_at', '>=', now()->subSeconds($offlineAfter));
    }

    public function getIsOnlineAttribute(): bool
    {
        if (! $this->last_heartbeat_at) {
            return false;
        }

        $offlineAfter = (int) config('gateway.offline_after_seconds', 90);

        return $this->last_heartbeat_at->gte(now()->subSeconds($offlineAfter));
    }

    public function getIsRegisteredAttribute(): bool
    {
        return ! empty($this->api_secret) && ! empty($this->signing_secret);
    }

    public function getHasPendingTokenAttribute(): bool
    {
        return ! empty($this->registration_token_hash)
            && ($this->registration_token_expires_at === null || $this->registration_token_expires_at->isFuture());
    }

    public function isHealthyForServing(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->is_online
            && ! empty($this->public_url)
            && ! empty($this->signing_secret);
    }

    public function effectiveBaseUrl(): ?string
    {
        return $this->base_url ? rtrim($this->base_url, '/') : null;
    }

    public function effectivePublicUrl(): ?string
    {
        return $this->public_url ? rtrim($this->public_url, '/') : null;
    }
}
