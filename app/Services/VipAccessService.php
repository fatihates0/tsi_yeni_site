<?php

namespace App\Services;

use App\Models\AudioCodec;
use App\Models\AudioTrack;
use App\Models\ConversionJob;
use App\Models\User;
use App\Models\VipAccessLog;
use App\Models\VipInstallment;
use App\Models\VipPlan;
use App\Models\VipSubscriptionHistory;
use App\Models\VipUsageCounter;
use App\Notifications\Vip\VipMembershipNotification;
use App\Services\Invitation\InvitationVipService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class VipAccessService
{
    /**
     * Numeric/tier limit keys configurable per plan and per-user override.
     * Note: `priority_level` is a metadata/display tier; actual worker queue
     * priority is enforced via queue routing (`admin_convert,vip_convert,convert`
     * in routes/console.php), as the database queue driver orders by queue name.
     */
    public const LIMIT_KEYS = [
        'daily_convert_limit',
        'weekly_convert_limit',
        'monthly_convert_limit',
        'daily_request_limit',
        'weekly_request_limit',
        'monthly_request_limit',
        'daily_download_limit',
        'weekly_download_limit',
        'monthly_download_limit',
        'daily_zip_download_limit',
        'weekly_zip_download_limit',
        'monthly_zip_download_limit',
        'daily_torrent_limit',
        'weekly_torrent_limit',
        'monthly_torrent_limit',
        'concurrent_convert_limit',
        'max_file_size_mb',
        'min_bitrate_kbps',
        'max_bitrate_kbps',
        'max_download_bitrate_kbps',
        'max_download_speed_kbps',
        'max_concurrent_downloads',
        'max_connections_per_download',
        'max_zip_size_mb',
        'max_zip_file_count',
        'max_download_list_items',
        'max_torrent_size_gb',
        'download_priority',
        'priority_level',
    ];

    public function __construct(private readonly TrackTaxonomyMatcher $matcher) {}

    /**
     * Resolve the user's currently active VIP plan. Automatically transitions
     * expired memberships to 'expired' status and writes history.
     */
    public function resolveActivePlan(User $user): ?VipPlan
    {
        if ($user->role === 'admin') {
            return $user->vip_plan_id ? VipPlan::with('audioCodecs')->find($user->vip_plan_id) : null;
        }

        if (in_array($user->vip_status, ['revoked', 'expired', 'none'], true) || ! $user->vip_plan_id) {
            return null;
        }

        if ($user->vip_expires_at && $user->vip_expires_at->isPast()) {
            if ($user->vip_status === 'active') {
                $this->markUserExpired($user);
            }

            return null;
        }

        $plan = $user->relationLoaded('vipPlanRef')
            ? $user->vipPlanRef
            : VipPlan::with('audioCodecs')->find($user->vip_plan_id);

        if (! $plan || ! $plan->is_active || $plan->slug === 'standart-uye') {
            return null;
        }

        if (! $plan->relationLoaded('audioCodecs')) {
            $plan->load('audioCodecs');
        }

        return $plan;
    }

    /**
     * Resolve the active free baseline plan (e.g. standart-uye or 0-price active plan).
     */
    public function resolveFallbackPlan(): ?VipPlan
    {
        return VipPlan::with('audioCodecs')
            ->where('slug', 'standart-uye')
            ->where('is_active', true)
            ->first()
            ?? VipPlan::with('audioCodecs')
                ->where('is_active', true)
                ->where('monthly_price', 0)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();
    }

    /**
     * Resolve the plan that governs limits for this user: active plan, or free baseline fallback.
     */
    public function resolveEffectivePlan(User $user): ?VipPlan
    {
        if ($user->role === 'admin') {
            return $this->resolveActivePlan($user);
        }

        return $this->resolveActivePlan($user) ?? $this->resolveFallbackPlan();
    }

    /**
     * Compute effective numeric/array limits merging plan defaults with
     * per-user custom overrides. null = unlimited.
     * When no active plan and no fallback free plan exist, non-admin users
     * receive restrictive zero limits (never unlimited).
     */
    public function effectiveLimits(User $user): array
    {
        $overrides = is_array($user->vip_custom_limits) ? $user->vip_custom_limits : [];

        if ($user->role === 'admin') {
            $limits = [];
            foreach (self::LIMIT_KEYS as $key) {
                $limits[$key] = array_key_exists($key, $overrides)
                    ? ($overrides[$key] === null || $overrides[$key] === '' ? null : (int) $overrides[$key])
                    : null;
            }
            $limits['allowed_channels'] = null;
            $limits['all_codecs_allowed'] = true;
            $limits['priority_level'] = $limits['priority_level'] ?? 0;
            $limits['queue_name'] = 'admin_convert';
            $limits['billing_cycle_mode'] = 'calendar';
            $limits['allow_rollover'] = false;
            $limits['include_in_download_delay'] = false;

            return $limits;
        }

        $activePlan = $this->resolveActivePlan($user);
        $plan = $activePlan ?? $this->resolveFallbackPlan();
        $planConfig = $plan ? $plan->effectiveConfigForCycle($activePlan ? $user->vip_billing_cycle : null) : null;

        $limits = [];
        foreach (self::LIMIT_KEYS as $key) {
            if (array_key_exists($key, $overrides)) {
                $limits[$key] = $overrides[$key] === null || $overrides[$key] === '' ? null : (int) $overrides[$key];
            } elseif ($planConfig === null) {
                $limits[$key] = 0;
            } else {
                $limits[$key] = $planConfig[$key];
            }
        }

        if (array_key_exists('allowed_channels', $overrides)) {
            $limits['allowed_channels'] = is_array($overrides['allowed_channels'])
                ? array_values(array_filter($overrides['allowed_channels']))
                : null;
        } elseif ($planConfig === null) {
            $limits['allowed_channels'] = [];
        } else {
            $limits['allowed_channels'] = $planConfig['allowed_channels'];
        }

        if (array_key_exists('all_codecs_allowed', $overrides)) {
            $limits['all_codecs_allowed'] = (bool) $overrides['all_codecs_allowed'];
        } elseif (array_key_exists('allowed_codec_ids', $overrides) && is_array($overrides['allowed_codec_ids'])) {
            $limits['all_codecs_allowed'] = false;
        } else {
            $limits['all_codecs_allowed'] = (bool) ($planConfig['all_codecs_allowed'] ?? false);
        }

        $limits['priority_level'] = $limits['priority_level'] ?? 0;
        $limits['queue_name'] = $overrides['queue_name'] ?? ($planConfig['queue_name'] ?? 'convert');
        $limits['billing_cycle_mode'] = $plan?->billing_cycle_mode ?: 'anniversary';
        $limits['allow_rollover'] = (bool) ($planConfig['allow_rollover'] ?? false);
        $limits['include_in_download_delay'] = array_key_exists('include_in_download_delay', $overrides)
            ? (bool) $overrides['include_in_download_delay']
            : (bool) ($planConfig['include_in_download_delay'] ?? false);

        return $limits;
    }

    /**
     * Determine whether the user is subject to audio track download delays.
     */
    public function isSubjectToDownloadDelay(User $user): bool
    {
        if ($user->role === 'admin') {
            return false;
        }

        return (bool) ($this->effectiveLimits($user)['include_in_download_delay'] ?? false);
    }

    /**
     * Returns null when all codecs are allowed (admin or all_codecs_allowed=true).
     * Otherwise returns array of allowed audio_codecs.id values (empty array if no plan/fallback).
     */
    public function allowedCodecIds(User $user): ?array
    {
        if ($user->role === 'admin') {
            return null;
        }

        $overrides = is_array($user->vip_custom_limits) ? $user->vip_custom_limits : [];
        if (array_key_exists('all_codecs_allowed', $overrides) && $overrides['all_codecs_allowed'] === true) {
            return null;
        }
        if (array_key_exists('allowed_codec_ids', $overrides) && is_array($overrides['allowed_codec_ids'])) {
            return array_values(array_map('intval', $overrides['allowed_codec_ids']));
        }

        $activePlan = $this->resolveActivePlan($user);
        $plan = $activePlan ?? $this->resolveFallbackPlan();
        if (! $plan) {
            return [];
        }

        $planConfig = $plan->effectiveConfigForCycle($activePlan ? $user->vip_billing_cycle : null);
        if ($planConfig['all_codecs_allowed']) {
            return null;
        }

        if ($planConfig['audio_codec_ids'] !== null) {
            return $planConfig['audio_codec_ids'];
        }

        return $plan->audioCodecs->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function canAccessCodec(User $user, AudioCodec|string|null $codec): bool
    {
        $allowedIds = $this->allowedCodecIds($user);
        if ($allowedIds === null) {
            return true;
        }

        if ($codec === null || $codec === '') {
            return false;
        }

        $model = $codec instanceof AudioCodec
            ? $codec
            : $this->matcher->matchAudioCodec($codec);

        if (! $model) {
            // Fallback: compare normalized name against allowed codec names.
            $needle = mb_strtolower(trim((string) $codec));

            return AudioCodec::whereIn('id', $allowedIds)
                ->get(['id', 'name'])
                ->contains(fn (AudioCodec $c) => mb_strtolower(trim($c->name)) === $needle);
        }

        return in_array((int) $model->id, $allowedIds, true);
    }

    /**
     * Resolve the queue name for conversion jobs.
     * Worker priority is enforced by queue order (`admin_convert,vip_convert,convert`)
     * in routes/console.php rather than numeric `priority_level`.
     */
    public function resolveConvertQueue(User $user): string
    {
        if ($user->role === 'admin') {
            return 'admin_convert';
        }

        $limits = $this->effectiveLimits($user);
        $queue = $limits['queue_name'] ?? 'convert';
        if (in_array($queue, ['vip_convert', 'convert'], true)) {
            return $queue;
        }

        return 'convert';
    }

    /**
     * Compute period keys & boundaries for daily, weekly, and monthly counters.
     */
    public function getPeriods(User $user, ?VipPlan $plan = null): array
    {
        $now = now();
        $plan = $plan ?? $this->resolveEffectivePlan($user);
        $mode = $plan?->billing_cycle_mode ?: 'anniversary';

        $dailyStart = $now->copy()->startOfDay();
        $dailyEnd = $now->copy()->endOfDay();

        $weeklyStart = $now->copy()->startOfWeek();
        $weeklyEnd = $now->copy()->endOfWeek();

        if ($mode === 'anniversary' && $user->vip_starts_at) {
            $anchor = $user->vip_starts_at->copy();
            $monthsDiff = max(0, (int) $anchor->diffInMonths($now));
            $monthlyStart = $anchor->copy()->addMonthsNoOverflow($monthsDiff);
            if ($monthlyStart->isFuture()) {
                $monthlyStart = $anchor->copy()->addMonthsNoOverflow(max(0, $monthsDiff - 1));
            }
            $monthlyEnd = $monthlyStart->copy()->addMonthNoOverflow()->subSecond();
            $monthlyKey = 'anniv:'.$monthlyStart->format('Y-m-d');
        } else {
            $monthlyStart = $now->copy()->startOfMonth();
            $monthlyEnd = $now->copy()->endOfMonth();
            $monthlyKey = $now->format('Y-m');
        }

        return [
            'daily' => [
                'key' => $now->format('Y-m-d'),
                'starts_at' => $dailyStart,
                'ends_at' => $dailyEnd,
            ],
            'weekly' => [
                'key' => $now->format('o-\WW'),
                'starts_at' => $weeklyStart,
                'ends_at' => $weeklyEnd,
            ],
            'monthly' => [
                'key' => $monthlyKey,
                'starts_at' => $monthlyStart,
                'ends_at' => $monthlyEnd,
            ],
        ];
    }

    /**
     * Compute rollover credits from the most recent ended monthly counter.
     *
     * @param  array{key: string, starts_at: Carbon, ends_at: Carbon}  $currentMonthlyPeriod
     * @return array{convert: int, request: int}
     */
    public function computeMonthlyRollover(User $user, ?VipPlan $plan, array $currentMonthlyPeriod): array
    {
        $limits = $this->effectiveLimits($user);
        if (! $plan || ! ($limits['allow_rollover'] ?? false)) {
            return ['convert' => 0, 'request' => 0];
        }

        $previousCounter = VipUsageCounter::where('user_id', $user->id)
            ->where('period_type', 'monthly')
            ->where('period_key', '!=', $currentMonthlyPeriod['key'])
            ->where(function ($q) use ($currentMonthlyPeriod): void {
                $q->whereNull('period_ends_at')
                    ->orWhere('period_ends_at', '<', $currentMonthlyPeriod['starts_at']);
            })
            ->orderByDesc('period_ends_at')
            ->orderByDesc('id')
            ->first();

        if (! $previousCounter) {
            return ['convert' => 0, 'request' => 0];
        }

        $convertLimit = $limits['monthly_convert_limit'] ?? null;
        $requestLimit = $limits['monthly_request_limit'] ?? null;

        return [
            'convert' => $convertLimit === null ? 0 : max(0, (int) $convertLimit - (int) $previousCounter->convert_used),
            'request' => $requestLimit === null ? 0 : max(0, (int) $requestLimit - (int) $previousCounter->request_used),
        ];
    }

    /**
     * Full usage snapshot for API responses & UI meters.
     */
    public function getUsageSnapshot(User $user): array
    {
        $plan = $this->resolveEffectivePlan($user);
        $limits = $this->effectiveLimits($user);
        $periods = $this->getPeriods($user, $plan);

        $counters = VipUsageCounter::where('user_id', $user->id)
            ->where(function ($q) use ($periods) {
                foreach ($periods as $type => $info) {
                    $q->orWhere(fn ($sub) => $sub->where('period_type', $type)->where('period_key', $info['key']));
                }
            })
            ->get()
            ->keyBy('period_type');

        $pendingRollover = $counters->has('monthly')
            ? null
            : $this->computeMonthlyRollover($user, $plan, $periods['monthly']);

        $activeConcurrent = ConversionJob::where('user_id', $user->id)
            ->whereIn('status', ['queued', 'processing'])
            ->count();

        $buildMetric = function (string $period, string $usedCol, string $limitKey, int $bonus = 0) use ($counters, $periods, $limits, $activeConcurrent, $pendingRollover) {
            $row = $counters->get($period);
            $used = (int) ($row?->{$usedCol} ?? 0);
            $rollover = 0;
            if ($period === 'monthly') {
                if ($row) {
                    $rollover = (int) ($usedCol === 'convert_used' ? $row->rollover_convert : ($usedCol === 'request_used' ? $row->rollover_request : 0));
                } elseif ($pendingRollover !== null) {
                    $rollover = $usedCol === 'convert_used' ? $pendingRollover['convert'] : ($usedCol === 'request_used' ? $pendingRollover['request'] : 0);
                }
            }
            $baseLimit = $limits[$limitKey] ?? null;
            $effectiveMax = $baseLimit === null ? null : max(0, $baseLimit + $bonus + $rollover);
            $reserved = $usedCol === 'convert_used' ? $activeConcurrent : 0;

            return [
                'used' => $used,
                'limit' => $baseLimit,
                'bonus' => $bonus,
                'rollover' => $rollover,
                'effective_limit' => $effectiveMax,
                'reserved' => $reserved,
                'remaining' => $effectiveMax === null ? null : max(0, $effectiveMax - $used - $reserved),
                'period_key' => $periods[$period]['key'],
                'resets_at' => $periods[$period]['ends_at']->toIso8601String(),
            ];
        };

        return [
            'convert' => [
                'daily' => $buildMetric('daily', 'convert_used', 'daily_convert_limit'),
                'weekly' => $buildMetric('weekly', 'convert_used', 'weekly_convert_limit'),
                'monthly' => $buildMetric('monthly', 'convert_used', 'monthly_convert_limit', (int) $user->vip_bonus_convert),
                'concurrent' => [
                    'active' => $activeConcurrent,
                    'limit' => $limits['concurrent_convert_limit'],
                    'remaining' => $limits['concurrent_convert_limit'] === null
                        ? null
                        : max(0, $limits['concurrent_convert_limit'] - $activeConcurrent),
                ],
            ],
            'request' => [
                'daily' => $buildMetric('daily', 'request_used', 'daily_request_limit'),
                'weekly' => $buildMetric('weekly', 'request_used', 'weekly_request_limit'),
                'monthly' => $buildMetric('monthly', 'request_used', 'monthly_request_limit', (int) $user->vip_bonus_request),
            ],
            'download' => [
                'daily' => $buildMetric('daily', 'download_used', 'daily_download_limit'),
                'weekly' => $buildMetric('weekly', 'download_used', 'weekly_download_limit'),
                'monthly' => $buildMetric('monthly', 'download_used', 'monthly_download_limit', (int) $user->vip_bonus_download),
            ],
            'zip_download' => [
                'daily' => $buildMetric('daily', 'zip_download_used', 'daily_zip_download_limit'),
                'weekly' => $buildMetric('weekly', 'zip_download_used', 'weekly_zip_download_limit'),
                'monthly' => $buildMetric('monthly', 'zip_download_used', 'monthly_zip_download_limit'),
            ],
            'torrent' => [
                'daily' => $buildMetric('daily', 'torrent_used', 'daily_torrent_limit'),
                'weekly' => $buildMetric('weekly', 'torrent_used', 'weekly_torrent_limit'),
                'monthly' => $buildMetric('monthly', 'torrent_used', 'monthly_torrent_limit'),
                'max_size_gb' => $limits['max_torrent_size_gb'],
            ],
        ];
    }

    /**
     * Validate a conversion request against all active VIP rules.
     * Logs and returns an error string on denial, or null if allowed.
     */
    public function checkCanConvert(User $user, AudioTrack $track, array $params, ?string $ip = null): ?string
    {
        if ($user->role === 'admin') {
            return null;
        }

        $plan = $this->resolveEffectivePlan($user);
        if (! $plan) {
            $this->logDenied($user, null, 'convert', 'no_active_plan', ['track_id' => $track->id], $ip);

            return 'Aktif bir üyelik paketiniz bulunmadığı için dönüştürme işlemi yapamazsınız.';
        }

        $limits = $this->effectiveLimits($user);

        // 1. Target codec authorization
        $targetCodec = (string) ($params['target_codec'] ?? '');
        if ($targetCodec !== '' && ! $this->canAccessCodec($user, $targetCodec)) {
            $this->logDenied($user, $plan, 'codec_access', 'target_codec_not_allowed', [
                'target_codec' => $targetCodec,
                'track_id' => $track->id,
            ], $ip);

            return "Mevcut VIP paketiniz {$targetCodec} formatına dönüştürme izni vermiyor.";
        }

        // 2. Channels authorization
        $channels = (string) ($params['channels'] ?? '');
        if ($limits['allowed_channels'] !== null && $channels !== '') {
            $normalizedAllowed = array_map(fn ($c) => strtolower(trim((string) $c)), $limits['allowed_channels']);
            if (! in_array(strtolower(trim($channels)), $normalizedAllowed, true)) {
                $this->logDenied($user, $plan, 'convert', 'channel_not_allowed', [
                    'channels' => $channels,
                    'allowed' => $limits['allowed_channels'],
                ], $ip);

                return "VIP paketiniz {$channels} kanal sayısını desteklemiyor. İzin verilenler: ".implode(', ', $limits['allowed_channels']);
            }
        }

        // 3. Bitrate bounds
        $bitrateKbps = isset($params['bitrate_kbps']) ? (int) $params['bitrate_kbps'] : null;
        if ($bitrateKbps !== null) {
            if ($limits['min_bitrate_kbps'] !== null && $bitrateKbps < $limits['min_bitrate_kbps']) {
                $this->logDenied($user, $plan, 'convert', 'bitrate_below_min', [
                    'bitrate_kbps' => $bitrateKbps,
                    'min' => $limits['min_bitrate_kbps'],
                ], $ip);

                return "Bitrate değeri en az {$limits['min_bitrate_kbps']} kbps olmalıdır.";
            }
            if ($limits['max_bitrate_kbps'] !== null && $bitrateKbps > $limits['max_bitrate_kbps']) {
                $this->logDenied($user, $plan, 'convert', 'bitrate_above_max', [
                    'bitrate_kbps' => $bitrateKbps,
                    'max' => $limits['max_bitrate_kbps'],
                ], $ip);

                return "VIP paketiniz en fazla {$limits['max_bitrate_kbps']} kbps bitrate değerine izin veriyor.";
            }
        }

        // 4. Max file size (MB)
        if ($limits['max_file_size_mb'] !== null && ($track->file_size_bytes ?? 0) > 0) {
            $sizeMb = round(((int) $track->file_size_bytes) / (1024 * 1024), 2);
            if ($sizeMb > $limits['max_file_size_mb']) {
                $this->logDenied($user, $plan, 'convert', 'file_size_exceeded', [
                    'file_size_mb' => $sizeMb,
                    'max_mb' => $limits['max_file_size_mb'],
                ], $ip);

                return "Bu ses dosyasının boyutu ({$sizeMb} MB), paketinizin {$limits['max_file_size_mb']} MB sınırını aşıyor.";
            }
        }

        // 5. Usage quotas (concurrent + daily/weekly/monthly)
        $usage = $this->getUsageSnapshot($user)['convert'];
        if ($usage['concurrent']['remaining'] !== null && $usage['concurrent']['remaining'] <= 0) {
            $this->logDenied($user, $plan, 'convert', 'concurrent_limit_reached', $usage['concurrent'], $ip);

            return "Aynı anda en fazla {$usage['concurrent']['limit']} dönüştürme işlemi çalıştırabilirsiniz.";
        }
        foreach (['daily' => 'günlük', 'weekly' => 'haftalık', 'monthly' => 'aylık'] as $p => $label) {
            if ($usage[$p]['effective_limit'] !== null) {
                if ($usage[$p]['remaining'] !== null && $usage[$p]['remaining'] <= 0) {
                    $this->logDenied($user, $plan, 'convert', "{$p}_convert_limit_reached", $usage[$p], $ip);

                    return "Bu {$label} dönemdeki ses dönüştürme limitiniz ({$usage[$p]['effective_limit']}) dolmuştur.";
                }
                break;
            }
        }

        return null;
    }

    public function checkCanRequest(User $user, ?string $ip = null): ?string
    {
        if ($user->role === 'admin') {
            return null;
        }

        $plan = $this->resolveEffectivePlan($user);
        if (! $plan) {
            $this->logDenied($user, null, 'request', 'no_active_plan', [], $ip);

            return 'Aktif bir üyelik paketiniz bulunmadığı için ses talebi oluşturamazsınız.';
        }

        $usage = $this->getUsageSnapshot($user)['request'];

        foreach (['daily' => 'günlük', 'weekly' => 'haftalık', 'monthly' => 'aylık'] as $p => $label) {
            if ($usage[$p]['effective_limit'] !== null) {
                if ($usage[$p]['remaining'] !== null && $usage[$p]['remaining'] <= 0) {
                    $this->logDenied($user, $plan, 'request', "{$p}_request_limit_reached", $usage[$p], $ip);

                    return "Bu {$label} dönemdeki ses talep limitiniz ({$usage[$p]['effective_limit']}) dolmuştur.";
                }
                break;
            }
        }

        return null;
    }

    public function checkCanDownload(User $user, AudioTrack $track, ?string $ip = null, bool $checkQuota = true, bool $checkDownloadBitrate = true): ?string
    {
        if ($user->role === 'admin') {
            return null;
        }

        $plan = $this->resolveEffectivePlan($user);
        if (! $plan) {
            $this->logDenied($user, null, 'download', 'no_active_plan', ['track_id' => $track->id], $ip);

            return 'Aktif bir üyelik paketiniz bulunmadığı için indirme işlemi yapamazsınız.';
        }

        $codecRef = $track->audio_codec_id ? AudioCodec::find($track->audio_codec_id) : (string) $track->codec;
        if (! $this->canAccessCodec($user, $codecRef)) {
            $this->logDenied($user, $plan, 'codec_access', 'download_codec_not_allowed', [
                'codec' => $track->codec,
                'track_id' => $track->id,
            ], $ip);

            return "Mevcut VIP paketiniz {$track->codec} formatındaki ses dosyalarını indirme izni vermiyor.";
        }

        if ($track->isDownloadDelayActive() && $this->isSubjectToDownloadDelay($user)) {
            $availableAt = $track->downloadAvailableAt();
            $this->logDenied($user, $plan, 'download', 'download_delay_active', [
                'track_id' => $track->id,
                'delay_days' => (int) $track->download_delay_days,
                'available_at' => $availableAt?->toIso8601String(),
            ], $ip);

            $formattedDate = $availableAt?->timezone(config('app.timezone', 'Europe/Istanbul'))->format('d.m.Y H:i') ?? '';

            return "Bu ses dosyası için {$track->download_delay_days} günlük indirme geciktirmesi aktif. İndirme tarihi: {$formattedDate}.";
        }

        if ($checkDownloadBitrate) {
            $limits = $this->effectiveLimits($user);
            $maxDownloadBitrate = $limits['max_download_bitrate_kbps'] ?? null;
            if ($maxDownloadBitrate !== null && $maxDownloadBitrate > 0) {
                $trackBitrateKbps = $track->parseBitrateKbps();
                if ($trackBitrateKbps !== null && $trackBitrateKbps > $maxDownloadBitrate) {
                    $this->logDenied($user, $plan, 'download', 'download_bitrate_above_max', [
                        'track_id' => $track->id,
                        'bitrate' => $track->bitrate,
                        'bitrate_kbps' => $trackBitrateKbps,
                        'max_download_bitrate_kbps' => $maxDownloadBitrate,
                    ], $ip);

                    return "Mevcut VIP paketiniz en fazla {$maxDownloadBitrate} kbps bitrate değerine sahip sesleri indirmenize izin veriyor (bu dosya: {$trackBitrateKbps} kbps).";
                }
            }
        }

        if (! $checkQuota) {
            return null;
        }

        $usage = $this->getUsageSnapshot($user)['download'];
        foreach (['daily' => 'günlük', 'weekly' => 'haftalık', 'monthly' => 'aylık'] as $p => $label) {
            if ($usage[$p]['effective_limit'] !== null) {
                if ($usage[$p]['remaining'] !== null && $usage[$p]['remaining'] <= 0) {
                    $this->logDenied($user, $plan, 'download', "{$p}_download_limit_reached", $usage[$p], $ip);

                    return "Bu {$label} dönemdeki indirme limitiniz ({$usage[$p]['effective_limit']}) dolmuştur.";
                }
                break;
            }
        }

        return null;
    }

    /**
     * Evaluate the user's ZIP download permission and remaining quota without logging.
     *
     * @return array{
     *     allowed: bool,
     *     reason: string|null,
     *     message: string|null,
     *     period: string|null,
     *     period_label: string|null,
     *     limit: int|null,
     *     remaining: int|null,
     *     plan: VipPlan|null,
     *     usage_entry: array<string, mixed>
     * }
     */
    public function getZipDownloadStatus(User $user, string $contextLabel = 'ZIP'): array
    {
        if ($user->role === 'admin') {
            return [
                'allowed' => true,
                'reason' => null,
                'message' => null,
                'period' => null,
                'period_label' => null,
                'limit' => null,
                'remaining' => null,
                'plan' => null,
                'usage_entry' => [],
            ];
        }

        $plan = $this->resolveEffectivePlan($user);
        if (! $plan) {
            return [
                'allowed' => false,
                'reason' => 'no_active_plan',
                'message' => "Aktif bir üyelik paketiniz bulunmadığı için {$contextLabel} indiremezsiniz.",
                'period' => null,
                'period_label' => null,
                'limit' => 0,
                'remaining' => 0,
                'plan' => null,
                'usage_entry' => [],
            ];
        }

        $usage = $this->getUsageSnapshot($user)['zip_download'];

        foreach (['daily' => 'günlük', 'weekly' => 'haftalık', 'monthly' => 'aylık'] as $p => $label) {
            if ($usage[$p]['effective_limit'] !== null) {
                if ($usage[$p]['effective_limit'] <= 0) {
                    return [
                        'allowed' => false,
                        'reason' => 'zip_download_disabled_for_plan',
                        'message' => "Mevcut paketinizde {$contextLabel} indirme yetkisi bulunmuyor.",
                        'period' => $p,
                        'period_label' => $label,
                        'limit' => 0,
                        'remaining' => 0,
                        'plan' => $plan,
                        'usage_entry' => $usage[$p],
                    ];
                }

                if ($usage[$p]['remaining'] !== null && $usage[$p]['remaining'] <= 0) {
                    return [
                        'allowed' => false,
                        'reason' => 'zip_download_limit_reached',
                        'message' => "Bu {$label} dönemdeki {$contextLabel} indirme limitiniz ({$usage[$p]['effective_limit']}) dolmuştur.",
                        'period' => $p,
                        'period_label' => $label,
                        'limit' => (int) $usage[$p]['effective_limit'],
                        'remaining' => 0,
                        'plan' => $plan,
                        'usage_entry' => $usage[$p],
                    ];
                }

                return [
                    'allowed' => true,
                    'reason' => null,
                    'message' => null,
                    'period' => $p,
                    'period_label' => $label,
                    'limit' => (int) $usage[$p]['effective_limit'],
                    'remaining' => $usage[$p]['remaining'] !== null ? (int) $usage[$p]['remaining'] : null,
                    'plan' => $plan,
                    'usage_entry' => $usage[$p],
                ];
            }
        }

        return [
            'allowed' => true,
            'reason' => null,
            'message' => null,
            'period' => null,
            'period_label' => null,
            'limit' => null,
            'remaining' => null,
            'plan' => $plan,
            'usage_entry' => [],
        ];
    }

    public function checkCanDownloadZip(User $user, ?string $ip = null, string $contextLabel = 'ZIP'): ?string
    {
        $status = $this->getZipDownloadStatus($user, $contextLabel);
        if ($status['allowed']) {
            return null;
        }

        $logReason = $status['reason'] === 'zip_download_limit_reached' && $status['period']
            ? "{$status['period']}_zip_download_limit_reached"
            : (string) $status['reason'];

        $this->logDenied($user, $status['plan'], 'zip_download', $logReason, $status['usage_entry'], $ip);

        return $status['message'];
    }

    public function checkCanDownloadSeasonArchive(User $user, ?string $ip = null): ?string
    {
        return $this->checkCanDownloadZip($user, $ip, 'sezon ZIP');
    }

    public function checkCanDownloadTorrent(User $user, ?int $fileSizeBytes = null, ?string $ip = null): ?string
    {
        if ($user->role === 'admin') {
            return null;
        }

        $plan = $this->resolveEffectivePlan($user);
        if (! $plan) {
            $this->logDenied($user, null, 'torrent', 'no_active_plan', [], $ip);

            return 'Aktif bir üyelik paketiniz bulunmadığı için torrent indiremezsiniz.';
        }

        $limits = $this->effectiveLimits($user);
        $maxSizeGb = $limits['max_torrent_size_gb'] ?? null;
        if ($maxSizeGb !== null) {
            if ($maxSizeGb <= 0) {
                $this->logDenied($user, $plan, 'torrent', 'torrent_disabled_for_plan', [], $ip);

                return 'Mevcut paketinizde torrent indirme yetkisi bulunmuyor.';
            }
            if ($fileSizeBytes !== null && $fileSizeBytes > ($maxSizeGb * 1024 * 1024 * 1024)) {
                $sizeGb = round($fileSizeBytes / (1024 * 1024 * 1024), 2);
                $this->logDenied($user, $plan, 'torrent', 'torrent_size_exceeded', [
                    'file_size_gb' => $sizeGb,
                    'max_torrent_size_gb' => $maxSizeGb,
                ], $ip);

                return "Bu torrent dosyasının boyutu ({$sizeGb} GB), paketinizin {$maxSizeGb} GB sınırını aşıyor.";
            }
        }

        $usage = $this->getUsageSnapshot($user)['torrent'];
        foreach (['daily' => 'günlük', 'weekly' => 'haftalık', 'monthly' => 'aylık'] as $p => $label) {
            if ($usage[$p]['effective_limit'] !== null) {
                if ($usage[$p]['effective_limit'] <= 0) {
                    $this->logDenied($user, $plan, 'torrent', 'torrent_disabled_for_plan', $usage[$p], $ip);

                    return 'Mevcut paketinizde torrent indirme yetkisi bulunmuyor.';
                }
                if ($usage[$p]['remaining'] !== null && $usage[$p]['remaining'] <= 0) {
                    $this->logDenied($user, $plan, 'torrent', "{$p}_torrent_limit_reached", $usage[$p], $ip);

                    return "Bu {$label} dönemdeki torrent indirme limitiniz ({$usage[$p]['effective_limit']}) dolmuştur.";
                }
                break;
            }
        }

        return null;
    }

    /**
     * Atomically increment usage across daily, weekly, and monthly counters.
     * Call ONLY after the underlying operation has succeeded.
     */
    public function incrementUsageAtomic(User $user, string $metric, int $amount = 1): void
    {
        if ($amount <= 0) {
            return;
        }

        $col = match ($metric) {
            'convert' => 'convert_used',
            'request' => 'request_used',
            'download' => 'download_used',
            'zip_download' => 'zip_download_used',
            'torrent' => 'torrent_used',
            default => throw new RuntimeException("Unknown VIP usage metric: {$metric}"),
        };

        $plan = $this->resolveEffectivePlan($user);
        $periods = $this->getPeriods($user, $plan);
        $rollover = $this->computeMonthlyRollover($user, $plan, $periods['monthly']);

        DB::transaction(function () use ($user, $col, $periods, $rollover, $amount) {
            foreach ($periods as $type => $info) {
                $counter = VipUsageCounter::where('user_id', $user->id)
                    ->where('period_type', $type)
                    ->where('period_key', $info['key'])
                    ->lockForUpdate()
                    ->first();

                if (! $counter) {
                    $counter = VipUsageCounter::create([
                        'user_id' => $user->id,
                        'period_type' => $type,
                        'period_key' => $info['key'],
                        'period_starts_at' => $info['starts_at'],
                        'period_ends_at' => $info['ends_at'],
                        'convert_used' => 0,
                        'request_used' => 0,
                        'download_used' => 0,
                        'zip_used' => 0,
                        'zip_download_used' => 0,
                        'rollover_convert' => $type === 'monthly' ? $rollover['convert'] : 0,
                        'rollover_request' => $type === 'monthly' ? $rollover['request'] : 0,
                    ]);
                }

                $counter->increment($col, $amount);
            }
        });
    }

    /**
     * Resolve the remaining download quota for the user across active periods.
     * Returns null when unlimited.
     */
    public function getRemainingDownloadQuota(User $user): ?int
    {
        if ($user->role === 'admin') {
            return null;
        }

        $plan = $this->resolveEffectivePlan($user);
        if (! $plan) {
            return 0;
        }

        $usage = $this->getUsageSnapshot($user)['download'];
        $minRemaining = null;
        foreach (['daily', 'weekly', 'monthly'] as $period) {
            if ($usage[$period]['effective_limit'] !== null) {
                $rem = (int) ($usage[$period]['remaining'] ?? 0);
                $minRemaining = $minRemaining === null ? $rem : min($minRemaining, $rem);
            }
        }

        return $minRemaining;
    }

    /**
     * Resolve the maximum number of items allowed in the user's download list.
     * Returns null when unlimited.
     */
    public function getMaxDownloadListItems(User $user): ?int
    {
        if ($user->role === 'admin') {
            return null;
        }

        $plan = $this->resolveEffectivePlan($user);
        if (! $plan) {
            return 0;
        }

        $limits = $this->effectiveLimits($user);

        return $limits['max_download_list_items'] ?? null;
    }

    /**
     * Assign or change a user's VIP plan with full audit trail and transfer mode.
     */
    public function assignPlan(User $user, ?VipPlan $plan, array $options = [], ?User $actor = null): User
    {
        if ($plan !== null && $plan->slug === 'standart-uye') {
            throw new RuntimeException('Standart Üye varsayılan temel pakettir, VIP paketi olarak atanamaz.');
        }

        return DB::transaction(function () use ($user, $plan, $options, $actor) {
            $locked = User::where('id', $user->id)->lockForUpdate()->firstOrFail();
            $previousPlanId = $locked->vip_plan_id;
            $previousExpiresAt = $locked->vip_expires_at;

            $startsAt = ! empty($options['starts_at'])
                ? Carbon::parse($options['starts_at'])
                : ($locked->vip_starts_at ?: now());

            $isInstallment = $plan !== null && ! empty($options['is_installment']);
            $installmentTotal = $isInstallment && isset($options['installment_total'])
                ? max(1, (int) $options['installment_total'])
                : null;
            $installmentRemaining = $isInstallment
                ? (isset($options['installment_remaining'])
                    ? max(0, (int) $options['installment_remaining'])
                    : ($installmentTotal !== null ? max(0, $installmentTotal - 1) : null))
                : null;
            $installmentTargetPlanId = $isInstallment && ! empty($options['installment_target_plan_id'])
                ? (int) $options['installment_target_plan_id']
                : null;
            $installmentTargetCycle = $isInstallment && ! empty($options['installment_target_cycle'])
                ? (string) $options['installment_target_cycle']
                : null;

            $expiresAt = null;
            if ($plan !== null) {
                if (! empty($options['expires_at'])) {
                    $expiresAt = Carbon::parse($options['expires_at']);
                } elseif ($isInstallment) {
                    $paidCount = ($installmentTotal !== null && $installmentRemaining !== null)
                        ? max(1, $installmentTotal - $installmentRemaining)
                        : 1;
                    $expiresAt = $startsAt->copy()->addDays(30 * $paidCount);
                } elseif (! empty($options['billing_cycle'])) {
                    $cycle = (string) $options['billing_cycle'];
                    $expiresAt = $cycle === 'lifetime'
                        ? null
                        : $startsAt->copy()->addMonths((int) $cycle);
                } elseif ($plan->is_lifetime && empty($options['duration_days'])) {
                    $expiresAt = null;
                } elseif (! empty($options['duration_days'])) {
                    $expiresAt = $startsAt->copy()->addDays((int) $options['duration_days']);
                } elseif ($plan->duration_days) {
                    $expiresAt = $startsAt->copy()->addDays((int) $plan->duration_days);
                } else {
                    $expiresAt = $startsAt->copy()->addMonth();
                }
            }

            $transferMode = $options['transfer_mode'] ?? 'keep_usage';
            if ($plan !== null && $transferMode === 'reset') {
                $tempUser = clone $locked;
                $tempUser->vip_starts_at = $startsAt;
                $periodsBefore = $this->getPeriods($locked, $plan);
                $periodsAfter = $this->getPeriods($tempUser, $plan);

                foreach (['daily', 'weekly', 'monthly'] as $periodType) {
                    $keys = array_values(array_unique([
                        $periodsBefore[$periodType]['key'],
                        $periodsAfter[$periodType]['key'],
                    ]));

                    VipUsageCounter::where('user_id', $locked->id)
                        ->where('period_type', $periodType)
                        ->whereIn('period_key', $keys)
                        ->update([
                            'convert_used' => 0,
                            'request_used' => 0,
                            'download_used' => 0,
                            'zip_used' => 0,
                            'zip_download_used' => 0,
                        ]);
                }
            }

            $action = 'assigned';
            if ($plan === null) {
                $action = 'revoked';
            } elseif ($previousPlanId && (int) $previousPlanId !== (int) $plan->id) {
                $prevPlan = VipPlan::find($previousPlanId);
                $action = ($prevPlan && $plan->monthly_price >= $prevPlan->monthly_price) ? 'upgraded' : 'downgraded';
            } elseif ($previousExpiresAt && $expiresAt) {
                $action = $expiresAt->greaterThan($previousExpiresAt) ? 'extended' : 'shortened';
            }

            $billingCycle = ($plan !== null && ! $isInstallment && ! empty($options['billing_cycle']))
                ? (string) $options['billing_cycle']
                : null;

            $locked->update([
                'vip_plan' => $plan ? $plan->name : 'Standart Üye',
                'vip_plan_id' => $plan?->id,
                'vip_starts_at' => $plan ? $startsAt : null,
                'vip_expires_at' => $plan ? $expiresAt : null,
                'vip_status' => $plan ? ($expiresAt && $expiresAt->isPast() ? 'expired' : 'active') : 'revoked',
                'vip_billing_cycle' => $billingCycle,
                'vip_is_installment' => $isInstallment,
                'vip_installment_total' => $installmentTotal,
                'vip_installment_remaining' => $installmentRemaining,
                'vip_installment_target_plan_id' => $installmentTargetPlanId,
                'vip_installment_target_cycle' => $installmentTargetCycle,
            ]);

            VipInstallment::where('user_id', $locked->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled']);

            if ($isInstallment && $installmentTotal !== null) {
                $installmentAmount = isset($options['installment_amount']) && $options['installment_amount'] !== ''
                    ? max(0, (int) $options['installment_amount'])
                    : null;
                $firstDueDate = ! empty($options['installment_first_due_date'])
                    ? Carbon::parse($options['installment_first_due_date'])->startOfDay()
                    : $startsAt->copy()->startOfDay();
                $paidUpfront = max(0, $installmentTotal - (int) $installmentRemaining);
                $currency = $plan->currency ?? 'TRY';

                for ($i = 1; $i <= $installmentTotal; $i++) {
                    $isPaid = $i <= $paidUpfront;
                    VipInstallment::create([
                        'user_id' => $locked->id,
                        'vip_plan_id' => $plan->id,
                        'target_plan_id' => $installmentTargetPlanId,
                        'installment_number' => $i,
                        'amount' => $installmentAmount,
                        'currency' => $currency,
                        'due_date' => $firstDueDate->copy()->addMonths($i - 1),
                        'status' => $isPaid ? 'paid' : 'pending',
                        'paid_at' => $isPaid ? now() : null,
                        'paid_by' => $isPaid ? $actor?->id : null,
                    ]);
                }
            }

            $meta = is_array($options['meta'] ?? null) ? $options['meta'] : [];
            if ($plan !== null && ! empty($options['billing_cycle'])) {
                $cycle = (string) $options['billing_cycle'];
                $meta['billing_cycle'] = $cycle;
                $meta['price'] = $plan->priceForCycle($cycle);
                $meta['currency'] = $plan->currency ?? 'TRY';
            }
            if ($isInstallment) {
                $meta['installment'] = [
                    'total' => $installmentTotal,
                    'remaining' => $installmentRemaining,
                    'target_plan_id' => $installmentTargetPlanId,
                    'target_cycle' => $installmentTargetCycle,
                ];
            }

            VipSubscriptionHistory::create([
                'user_id' => $locked->id,
                'vip_plan_id' => $plan?->id,
                'previous_plan_id' => $previousPlanId,
                'actor_id' => $actor?->id,
                'action' => $action,
                'transfer_mode' => $plan ? $transferMode : null,
                'starts_at' => $plan ? $startsAt : null,
                'expires_at' => $plan ? $expiresAt : null,
                'previous_expires_at' => $previousExpiresAt,
                'note' => $options['note'] ?? null,
                'meta' => ! empty($meta) ? $meta : null,
            ]);

            if ($plan !== null && in_array($action, ['assigned', 'renewed', 'upgraded'], true)) {
                DB::afterCommit(function () use ($locked, $plan, $action): void {
                    try {
                        app(InvitationVipService::class)->handlePlanAssigned($locked, $plan, $action);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }

            return $locked->fresh(['vipPlanRef.audioCodecs', 'installmentTargetPlan']);
        });
    }

    /**
     * Reset a user's active usage counters for the current plan & cycle without altering plan dates.
     *
     * @return array{plan: ?VipPlan, periods: array<string, mixed>, reset_types: list<string>}
     */
    public function resetUserQuotas(
        User $user,
        string $scope = 'all',
        ?User $actor = null,
        ?string $note = null
    ): array {
        $periodTypes = match ($scope) {
            'daily', 'weekly', 'monthly' => [$scope],
            default => ['daily', 'weekly', 'monthly'],
        };

        return DB::transaction(function () use ($user, $scope, $periodTypes, $actor, $note) {
            $locked = User::where('id', $user->id)->lockForUpdate()->firstOrFail();
            $plan = $this->resolveEffectivePlan($locked);
            $periods = $this->getPeriods($locked, $plan);

            $resetKeys = [];
            foreach ($periodTypes as $periodType) {
                $key = $periods[$periodType]['key'];
                $resetKeys[$periodType] = $key;

                VipUsageCounter::where('user_id', $locked->id)
                    ->where('period_type', $periodType)
                    ->where('period_key', $key)
                    ->update([
                        'convert_used' => 0,
                        'request_used' => 0,
                        'download_used' => 0,
                        'zip_used' => 0,
                        'zip_download_used' => 0,
                    ]);
            }

            $scopeLabel = match ($scope) {
                'daily' => 'Günlük',
                'weekly' => 'Haftalık',
                'monthly' => 'Aylık',
                default => 'Tüm dönem (günlük/haftalık/aylık)',
            };

            VipSubscriptionHistory::create([
                'user_id' => $locked->id,
                'vip_plan_id' => $locked->vip_plan_id,
                'previous_plan_id' => $locked->vip_plan_id,
                'actor_id' => $actor?->id,
                'action' => 'quotas_reset',
                'note' => $note ?: "{$scopeLabel} kotaları sıfırlandı.",
                'meta' => [
                    'scope' => $scope,
                    'plan_id' => $plan?->id,
                    'plan_name' => $plan?->name,
                    'billing_cycle' => $locked->vip_billing_cycle,
                    'period_keys' => $resetKeys,
                ],
            ]);

            return [
                'plan' => $plan,
                'periods' => $periods,
                'reset_types' => $periodTypes,
            ];
        });
    }

    /**
     * Record one or more manual installment payments, extending VIP expiration by +N months
     * and transitioning to the target plan when remaining installments reach 0.
     */
    public function recordInstallmentPayment(
        User $user,
        int $count = 1,
        ?User $actor = null,
        ?string $note = null,
        ?int $installmentId = null
    ): User {
        return DB::transaction(function () use ($user, $count, $actor, $note, $installmentId) {
            $locked = User::where('id', $user->id)->lockForUpdate()->firstOrFail();

            if (! $locked->vip_is_installment) {
                throw new RuntimeException('Kullanıcının aktif bir taksitli VIP üyeliği bulunmuyor.');
            }

            $prevRemaining = (int) ($locked->vip_installment_remaining ?? 0);
            $paidAt = now();

            if ($installmentId !== null) {
                $row = VipInstallment::where('user_id', $locked->id)
                    ->where('id', $installmentId)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->first();

                if (! $row) {
                    throw new RuntimeException('Belirtilen bekleyen taksit kaydı bulunamadı.');
                }

                $row->update(array_filter([
                    'status' => 'paid',
                    'paid_at' => $paidAt,
                    'paid_by' => $actor?->id,
                    'note' => ($note !== null && $note !== '') ? $note : $row->note,
                ], fn ($v) => $v !== null || $note === null));

                $paidCount = 1;
            } else {
                $count = max(1, $count);
                $pendingRows = VipInstallment::where('user_id', $locked->id)
                    ->where('status', 'pending')
                    ->orderBy('installment_number')
                    ->orderBy('id')
                    ->limit($count)
                    ->lockForUpdate()
                    ->get();

                if ($pendingRows->isNotEmpty()) {
                    foreach ($pendingRows as $row) {
                        $row->update([
                            'status' => 'paid',
                            'paid_at' => $paidAt,
                            'paid_by' => $actor?->id,
                            'note' => ($note !== null && $note !== '') ? $note : $row->note,
                        ]);
                    }
                    $paidCount = $pendingRows->count();
                } else {
                    $paidCount = $count;
                }
            }

            $hasScheduleRows = VipInstallment::where('user_id', $locked->id)
                ->whereIn('status', ['paid', 'pending'])
                ->exists();

            $newRemaining = $hasScheduleRows
                ? VipInstallment::where('user_id', $locked->id)->where('status', 'pending')->count()
                : max(0, $prevRemaining - $paidCount);

            $prevExpires = $locked->vip_expires_at;

            if ($prevExpires === null && $locked->vip_installment_target_cycle === 'lifetime') {
                $newExpires = null;
            } else {
                $base = ($prevExpires && $prevExpires->isFuture()) ? $prevExpires->copy() : now();
                $newExpires = $base->addMonths($paidCount);
            }

            $locked->update([
                'vip_installment_remaining' => $newRemaining,
                'vip_expires_at' => $newExpires,
                'vip_status' => ($newExpires === null || $newExpires->isFuture()) ? 'active' : 'expired',
            ]);

            VipSubscriptionHistory::create([
                'user_id' => $locked->id,
                'vip_plan_id' => $locked->vip_plan_id,
                'previous_plan_id' => $locked->vip_plan_id,
                'actor_id' => $actor?->id,
                'action' => 'installment_paid',
                'starts_at' => $locked->vip_starts_at,
                'expires_at' => $newExpires,
                'previous_expires_at' => $prevExpires,
                'note' => $note ?: "{$paidCount} taksit ödemesi işlendi (Kalan: {$newRemaining}).",
                'meta' => array_filter([
                    'count' => $paidCount,
                    'installment_id' => $installmentId,
                    'previous_remaining' => $prevRemaining,
                    'remaining' => $newRemaining,
                    'total' => $locked->vip_installment_total,
                ], fn ($v) => $v !== null),
            ]);

            if ($newRemaining === 0 && $locked->vip_installment_target_plan_id) {
                $this->completeInstallmentTransition($locked, $actor, $note);
            }

            return $locked->fresh(['vipPlanRef.audioCodecs', 'installmentTargetPlan', 'vipInstallments']);
        });
    }

    /**
     * Allow an admin to manually update installment state; transitions to target plan if remaining reaches 0.
     *
     * @param  array{is_installment?: bool, total?: int|null, remaining?: int|null, target_plan_id?: int|null, target_cycle?: string|null, note?: string|null}  $data
     */
    public function updateInstallmentState(User $user, array $data, ?User $actor = null): User
    {
        return DB::transaction(function () use ($user, $data, $actor) {
            $locked = User::where('id', $user->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('is_installment', $data) && ! $data['is_installment']) {
                $locked->update([
                    'vip_is_installment' => false,
                    'vip_installment_total' => null,
                    'vip_installment_remaining' => null,
                    'vip_installment_target_plan_id' => null,
                    'vip_installment_target_cycle' => null,
                ]);

                VipInstallment::where('user_id', $locked->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'cancelled']);

                return $locked->fresh(['vipPlanRef.audioCodecs', 'installmentTargetPlan']);
            }

            $updates = ['vip_is_installment' => true];

            if (array_key_exists('total', $data)) {
                $updates['vip_installment_total'] = $data['total'] !== null ? max(1, (int) $data['total']) : null;
            }
            if (array_key_exists('remaining', $data)) {
                $updates['vip_installment_remaining'] = $data['remaining'] !== null ? max(0, (int) $data['remaining']) : null;
            }
            if (array_key_exists('target_plan_id', $data)) {
                $updates['vip_installment_target_plan_id'] = $data['target_plan_id'] !== null ? (int) $data['target_plan_id'] : null;
            }
            if (array_key_exists('target_cycle', $data)) {
                $updates['vip_installment_target_cycle'] = $data['target_cycle'] !== null ? (string) $data['target_cycle'] : null;
            }

            $locked->update($updates);

            if ($locked->vip_installment_remaining === 0 && $locked->vip_installment_target_plan_id) {
                $this->completeInstallmentTransition($locked, $actor, $data['note'] ?? null);
            }

            return $locked->fresh(['vipPlanRef.audioCodecs', 'installmentTargetPlan']);
        });
    }

    /**
     * Update due_date, amount, or note on a specific VipInstallment row belonging to the user.
     *
     * @param  array{due_date?: string, amount?: int|null, note?: string|null}  $data
     */
    public function updateInstallmentRow(User $user, int $installmentId, array $data): VipInstallment
    {
        $row = VipInstallment::where('user_id', $user->id)
            ->where('id', $installmentId)
            ->firstOrFail();

        $updates = [];
        if (array_key_exists('due_date', $data) && $data['due_date'] !== null) {
            $updates['due_date'] = Carbon::parse($data['due_date'])->startOfDay();
        }
        if (array_key_exists('amount', $data)) {
            $updates['amount'] = $data['amount'] !== null && $data['amount'] !== ''
                ? max(0, (int) $data['amount'])
                : null;
        }
        if (array_key_exists('note', $data)) {
            $updates['note'] = $data['note'] !== null && $data['note'] !== ''
                ? (string) $data['note']
                : null;
        }

        if (! empty($updates)) {
            $row->update($updates);
        }

        return $row->fresh();
    }

    /**
     * Transition a user whose remaining installments reached 0 to their target plan and clear installment state.
     */
    private function completeInstallmentTransition(User $locked, ?User $actor = null, ?string $note = null): void
    {
        $targetPlan = VipPlan::find($locked->vip_installment_target_plan_id);
        if (! $targetPlan) {
            return;
        }

        VipInstallment::where('user_id', $locked->id)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled']);

        $prevPlanId = $locked->vip_plan_id;
        $prevExpiresAt = $locked->vip_expires_at;
        $targetCycle = $locked->vip_installment_target_cycle;
        $finalExpiresAt = $targetCycle === 'lifetime' ? null : $locked->vip_expires_at;

        $locked->update([
            'vip_plan' => $targetPlan->name,
            'vip_plan_id' => $targetPlan->id,
            'vip_billing_cycle' => $targetCycle,
            'vip_expires_at' => $finalExpiresAt,
            'vip_status' => ($finalExpiresAt === null || $finalExpiresAt->isFuture()) ? 'active' : 'expired',
            'vip_is_installment' => false,
            'vip_installment_total' => null,
            'vip_installment_remaining' => null,
            'vip_installment_target_plan_id' => null,
            'vip_installment_target_cycle' => null,
        ]);

        VipSubscriptionHistory::create([
            'user_id' => $locked->id,
            'vip_plan_id' => $targetPlan->id,
            'previous_plan_id' => $prevPlanId,
            'actor_id' => $actor?->id,
            'action' => 'installment_completed',
            'starts_at' => $locked->vip_starts_at,
            'expires_at' => $finalExpiresAt,
            'previous_expires_at' => $prevExpiresAt,
            'note' => $note ?: "Taksitler tamamlandı, kullanıcı {$targetPlan->name} paketine geçirildi.",
            'meta' => [
                'target_plan_id' => $targetPlan->id,
                'target_cycle' => $targetCycle,
            ],
        ]);
    }

    public function extendVip(User $user, int $days, ?User $actor = null, ?string $note = null): User
    {
        return DB::transaction(function () use ($user, $days, $actor, $note) {
            $locked = User::where('id', $user->id)->lockForUpdate()->firstOrFail();
            $prevExpires = $locked->vip_expires_at;
            $base = ($prevExpires && $prevExpires->isFuture()) ? $prevExpires->copy() : now();
            $newExpires = $base->addDays($days);

            $locked->update([
                'vip_expires_at' => $newExpires,
                'vip_status' => $newExpires->isFuture() ? 'active' : 'expired',
            ]);

            VipSubscriptionHistory::create([
                'user_id' => $locked->id,
                'vip_plan_id' => $locked->vip_plan_id,
                'previous_plan_id' => $locked->vip_plan_id,
                'actor_id' => $actor?->id,
                'action' => $days >= 0 ? 'extended' : 'shortened',
                'starts_at' => $locked->vip_starts_at,
                'expires_at' => $newExpires,
                'previous_expires_at' => $prevExpires,
                'meta' => ['days_delta' => $days],
                'note' => $note,
            ]);

            return $locked->fresh('vipPlanRef.audioCodecs');
        });
    }

    public function markUserExpired(User $user): void
    {
        DB::transaction(function () use ($user) {
            $locked = User::where('id', $user->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }

            $wasActive = $locked->vip_status === 'active';
            $hasStalePlan = $locked->vip_status === 'expired' && $locked->vip_plan_id !== null;

            if (! $wasActive && ! $hasStalePlan) {
                return;
            }

            $expiredPlanId = $locked->vip_plan_id;
            $expiredPlanName = $locked->vip_plan;

            $locked->update([
                'vip_plan' => 'Standart Üye',
                'vip_plan_id' => null,
                'vip_status' => 'expired',
                'vip_billing_cycle' => null,
                'vip_custom_limits' => null,
            ]);

            VipSubscriptionHistory::create([
                'user_id' => $locked->id,
                'vip_plan_id' => null,
                'previous_plan_id' => $expiredPlanId,
                'actor_id' => null,
                'action' => 'expired',
                'starts_at' => $locked->vip_starts_at,
                'expires_at' => $locked->vip_expires_at,
                'previous_expires_at' => $locked->vip_expires_at,
                'note' => 'VIP üyelik süresi dolduğu için sistem tarafından Standart Üye statüsüne geçirildi.',
            ]);

            if ($wasActive && $expiredPlanId !== null) {
                $expiredPlan = VipPlan::find($expiredPlanId);
                DB::afterCommit(function () use ($locked, $expiredPlan, $expiredPlanName): void {
                    try {
                        $locked->notify(new VipMembershipNotification(
                            event: 'expired',
                            planName: $expiredPlan?->name ?? $expiredPlanName,
                            expiresAtFormatted: $locked->vip_expires_at?->format('d.m.Y H:i'),
                        ));
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }
        });
    }

    public function expireDueSubscriptions(): int
    {
        $due = User::where(function ($q): void {
            $q->where('vip_status', 'active')
                ->whereNotNull('vip_expires_at')
                ->where('vip_expires_at', '<', now());
        })->orWhere(function ($q): void {
            $q->where('vip_status', 'expired')
                ->whereNotNull('vip_plan_id');
        })->get();

        $count = 0;
        foreach ($due as $user) {
            $this->markUserExpired($user);
            $count++;
        }

        return $count;
    }

    /**
     * Persist monthly rollover credits for active VIP users whose period has rolled over.
     */
    public function processRollovers(): int
    {
        $activeUsers = User::where('vip_status', 'active')
            ->whereNotNull('vip_plan_id')
            ->where(fn ($q) => $q->whereNull('vip_expires_at')->orWhere('vip_expires_at', '>', now()))
            ->get();

        $processed = 0;

        foreach ($activeUsers as $user) {
            $plan = $this->resolveActivePlan($user);
            if (! $plan) {
                continue;
            }

            $periods = $this->getPeriods($user, $plan);
            $monthly = $periods['monthly'];
            $rollover = $this->computeMonthlyRollover($user, $plan, $monthly);

            $allowRollover = (bool) ($this->effectiveLimits($user)['allow_rollover'] ?? false);

            $updated = DB::transaction(function () use ($user, $allowRollover, $monthly, $rollover): bool {
                $counter = VipUsageCounter::where('user_id', $user->id)
                    ->where('period_type', 'monthly')
                    ->where('period_key', $monthly['key'])
                    ->lockForUpdate()
                    ->first();

                if (! $allowRollover) {
                    if ($counter && ((int) $counter->rollover_convert !== 0 || (int) $counter->rollover_request !== 0)) {
                        $counter->update([
                            'rollover_convert' => 0,
                            'rollover_request' => 0,
                        ]);

                        return true;
                    }

                    return false;
                }

                if (! $counter) {
                    if ($rollover['convert'] === 0 && $rollover['request'] === 0) {
                        return false;
                    }

                    VipUsageCounter::create([
                        'user_id' => $user->id,
                        'period_type' => 'monthly',
                        'period_key' => $monthly['key'],
                        'period_starts_at' => $monthly['starts_at'],
                        'period_ends_at' => $monthly['ends_at'],
                        'convert_used' => 0,
                        'request_used' => 0,
                        'download_used' => 0,
                        'zip_used' => 0,
                        'zip_download_used' => 0,
                        'rollover_convert' => $rollover['convert'],
                        'rollover_request' => $rollover['request'],
                    ]);

                    return true;
                }

                if ((int) $counter->rollover_convert !== $rollover['convert'] || (int) $counter->rollover_request !== $rollover['request']) {
                    $counter->update([
                        'rollover_convert' => $rollover['convert'],
                        'rollover_request' => $rollover['request'],
                    ]);

                    return true;
                }

                return false;
            });

            if ($updated) {
                $processed++;
            }
        }

        return $processed;
    }

    public function logDenied(?User $user, ?VipPlan $plan, string $action, string $reason, array $details = [], ?string $ip = null): void
    {
        VipAccessLog::create([
            'user_id' => $user?->id,
            'vip_plan_id' => $plan?->id,
            'action' => $action,
            'reason' => $reason,
            'details' => $details,
            'ip_address' => $ip,
        ]);
    }

    /**
     * Resolve effective Gateway download policy embedded into signed download tokens.
     *
     * @return array{
     *     max_bps: int,
     *     max_conns: int,
     *     prio: int,
     *     max_concurrent_downloads: int|null,
     *     max_zip_size_mb: int|null,
     *     max_zip_file_count: int|null
     * }
     */
    public function downloadPolicy(User $user): array
    {
        if ($user->role === 'admin') {
            return [
                'max_bps' => 0,
                'max_conns' => 0,
                'prio' => 100,
                'max_concurrent_downloads' => null,
                'max_zip_size_mb' => null,
                'max_zip_file_count' => null,
            ];
        }

        $limits = $this->effectiveLimits($user);
        $speedKbps = $limits['max_download_speed_kbps'] ?? null;
        $maxConns = $limits['max_connections_per_download'] ?? null;
        $prio = $limits['download_priority'] ?? $limits['priority_level'] ?? 0;

        return [
            'max_bps' => ($speedKbps !== null && $speedKbps > 0) ? (int) $speedKbps * 1000 : 0,
            'max_conns' => ($maxConns !== null && $maxConns > 0) ? (int) $maxConns : 0,
            'prio' => max(0, (int) $prio),
            'max_concurrent_downloads' => $limits['max_concurrent_downloads'] ?? null,
            'max_zip_size_mb' => $limits['max_zip_size_mb'] ?? null,
            'max_zip_file_count' => $limits['max_zip_file_count'] ?? null,
        ];
    }

    public function buildUserSummary(User $user): array
    {
        $plan = $this->resolveActivePlan($user);
        $allowedIds = $this->allowedCodecIds($user);

        $status = $user->role === 'admin'
            ? 'admin'
            : ($plan === null && $user->vip_status === 'active' ? 'none' : ($user->vip_status ?: 'none'));

        return [
            'status' => $status,
            'plan' => $plan ? [
                'id' => $plan->id,
                'name' => $plan->name,
                'slug' => $plan->slug,
                'badge' => $plan->badge,
                'is_lifetime' => (bool) $plan->is_lifetime,
                'all_codecs_allowed' => (bool) $plan->all_codecs_allowed,
                'queue_name' => $plan->queue_name,
                'priority_level' => (int) $plan->priority_level,
                'billing_cycle_mode' => $plan->billing_cycle_mode,
                'allow_rollover' => (bool) $plan->allow_rollover,
                'include_in_download_delay' => (bool) $plan->include_in_download_delay,
            ] : null,
            'starts_at' => $user->vip_starts_at?->toIso8601String(),
            'expires_at' => $user->vip_expires_at?->toIso8601String(),
            'billing_cycle' => $user->vip_billing_cycle,
            'is_lifetime' => (bool) ($plan !== null && $user->vip_status === 'active' && $user->vip_expires_at === null),
            'days_remaining' => $user->vip_expires_at && $user->vip_expires_at->isFuture()
                ? (int) now()->diffInDays($user->vip_expires_at, false)
                : ($plan !== null && $user->vip_status === 'active' && $user->vip_expires_at === null ? null : 0),
            'allowed_codec_ids' => $allowedIds,
            'limits' => $this->effectiveLimits($user),
            'usage' => $this->getUsageSnapshot($user),
            'bonus' => [
                'convert' => (int) $user->vip_bonus_convert,
                'request' => (int) $user->vip_bonus_request,
                'download' => (int) $user->vip_bonus_download,
            ],
            'has_custom_overrides' => is_array($user->vip_custom_limits) && count($user->vip_custom_limits) > 0,
            'installment' => $this->formatInstallmentSummary($user),
        ];
    }

    /**
     * Build the installment summary & schedule payload for a user.
     */
    public function formatInstallmentSummary(User $user): ?array
    {
        if (! $user->vip_is_installment) {
            return null;
        }

        $rows = $user->relationLoaded('vipInstallments')
            ? $user->vipInstallments->whereIn('status', ['paid', 'pending'])->values()
            : VipInstallment::where('user_id', $user->id)
                ->whereIn('status', ['paid', 'pending'])
                ->orderBy('installment_number')
                ->orderBy('id')
                ->get();

        $total = (int) ($user->vip_installment_total ?? 0);
        if ($total > 0 && $rows->count() > $total) {
            $rows = $rows->sortByDesc('id')->take($total)->sortBy('installment_number')->values();
        }

        $schedule = $rows->map(fn (VipInstallment $row) => $row->toScheduleArray())->values();
        $nextPending = $rows
            ->where('status', 'pending')
            ->sortBy(fn (VipInstallment $row) => [$row->due_date?->format('Y-m-d') ?? '9999-12-31', $row->installment_number])
            ->first();

        return [
            'is_active' => true,
            'total' => $total,
            'remaining' => (int) ($user->vip_installment_remaining ?? 0),
            'paid' => max(0, $total - (int) ($user->vip_installment_remaining ?? 0)),
            'target_plan_id' => $user->vip_installment_target_plan_id,
            'target_plan_name' => $user->installmentTargetPlan?->name,
            'target_cycle' => $user->vip_installment_target_cycle,
            'next_due_date' => $nextPending?->due_date?->format('Y-m-d'),
            'overdue_count' => (int) $schedule->where('is_overdue', true)->count(),
            'schedule' => $schedule->all(),
        ];
    }
}
