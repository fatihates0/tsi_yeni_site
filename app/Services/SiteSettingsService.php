<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SiteSettingsService
{
    public const string SETTINGS_PATH = 'site_settings.json';

    public const string DEFAULT_SITE_LOGO = '/assets/images/8b78a133a3b44fdd.svg';

    public const string DEFAULT_SITE_FAVICON = '/favicon.ico';

    public const string DEFAULT_SITE_BRAND_NAME = 'TSI';

    public const string DEFAULT_SITE_BRAND_TAGLINE = 'TürkçeSesİndir.com';

    public const int DEFAULT_SITE_LOGO_HEIGHT = 32;

    public const string VISIBILITY_PUBLIC = 'public';

    public const string VISIBILITY_HOME_ONLY = 'home_only';

    public const string VISIBILITY_PRIVATE = 'private';

    /** @var list<string> */
    public const array ALLOWED_VISIBILITY_MODES = [
        self::VISIBILITY_PUBLIC,
        self::VISIBILITY_HOME_ONLY,
        self::VISIBILITY_PRIVATE,
    ];

    /** @var list<string> */
    public const array ALLOWED_SOCIAL_PLATFORMS = [
        'facebook',
        'twitter',
        'instagram',
        'whatsapp',
        'telegram',
        'youtube',
        'discord',
        'tiktok',
        'website',
    ];

    /** @var array{mode: string, all_vip: bool, standard_users: bool, vip_plan_ids: list<int>, role_ids: list<int>} */
    public const array DEFAULT_TWO_FACTOR_POLICY = [
        'mode' => 'disabled',
        'all_vip' => false,
        'standard_users' => false,
        'vip_plan_ids' => [],
        'role_ids' => [],
    ];

    /** @var array{site_name: string, brand_title: string, default_description: string, default_keywords: string, titles: array<string, string>} */
    public const array DEFAULT_SEO_SETTINGS = [
        'site_name' => 'TürkçeSesİndir',
        'brand_title' => 'TSI — TürkçeSesİndir.com',
        'default_description' => 'Filmler, diziler ve belgeseller için yüksek kaliteli Türkçe dublaj ses dosyaları, senkronize ses paketleri, altyazılar ve online ses dönüştürücü platformu.',
        'default_keywords' => 'türkçe ses dosyası, türkçe dublaj indir, film ses dosyası, dizi ses dosyası, senkronize ses, ac3, eac3, dts, truehd, altyazı',
        'titles' => [
            'home' => 'TSI — TürkçeSesİndir.com | Türkçe Dublaj Ses Dosyası Arşivi',
            'movies' => 'Filmler — Türkçe Dublaj Ses Dosyaları | {site_name}',
            'series' => 'Diziler — Türkçe Dublaj Ses Dosyaları | {site_name}',
            'documentaries' => 'Belgeseller — Türkçe Dublaj Ses Dosyaları | {site_name}',
            'coming_soon' => 'Yakında Eklenecekler — {site_name}',
            'comments' => 'Son Yorumlar — {site_name}',
            'audio_requests' => 'Ses İstekleri — {site_name}',
            'vip' => 'VIP Üyelik Planları — {site_name}',
            'media_detail' => '{title}{year} Türkçe Dublaj Ses Dosyası İndir — {site_name}',
            'actor' => '{actor} Filmleri ve Dizileri — Türkçe Ses Dosyaları | {site_name}',
            'not_found' => 'Sayfa Bulunamadı (404) — {site_name}',
        ],
    ];

    public const string AUDIO_GROUP_ID = 'ses-uzantilari';

    public const string SUBTITLE_GROUP_ID = 'altyazi-uzantilari';

    /** @var list<string> */
    public const array DEFAULT_AUDIO_EXTENSIONS = [
        'ac3',
        'eac3',
        'ec3',
        'dts',
        'dtshd',
        'thd',
        'truehd',
        'mka',
        'mkv',
        'mp4',
        'm4a',
        'aac',
        'flac',
        'mp3',
        'wav',
        'ogg',
        'opus',
        'mlp',
    ];

    /** @var list<string> */
    public const array DEFAULT_SUBTITLE_EXTENSIONS = [
        'srt',
        'ass',
        'ssa',
        'vtt',
    ];

    /** @var list<string> */
    public const array DEFAULT_ALLOWED_AUDIO_EXTENSIONS = [
        'ac3',
        'eac3',
        'ec3',
        'dts',
        'dtshd',
        'thd',
        'truehd',
        'mka',
        'mkv',
        'mp4',
        'm4a',
        'aac',
        'flac',
        'mp3',
        'wav',
        'ogg',
        'opus',
        'mlp',
        'srt',
        'ass',
        'ssa',
        'vtt',
    ];

    /** @var list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}> */
    public const array DEFAULT_AUDIO_EXTENSION_GROUPS = [
        [
            'id' => self::AUDIO_GROUP_ID,
            'name' => 'Ses Uzantıları',
            'extensions' => self::DEFAULT_AUDIO_EXTENSIONS,
            'ffprobe_enabled' => true,
            'locked' => true,
        ],
        [
            'id' => self::SUBTITLE_GROUP_ID,
            'name' => 'Altyazı Uzantıları',
            'extensions' => self::DEFAULT_SUBTITLE_EXTENSIONS,
            'ffprobe_enabled' => false,
            'locked' => true,
        ],
    ];

    /**
     * @return array{
     *     carousel_version: string,
     *     home_items_limit: int,
     *     site_privacy_mode: bool,
     *     allowed_audio_extensions: list<string>,
     *     audio_extension_groups: list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}>
     * }
     */
    public function get(): array
    {
        $raw = [];
        if (Storage::disk('local')->exists(self::SETTINGS_PATH)) {
            $decoded = json_decode((string) Storage::disk('local')->get(self::SETTINGS_PATH), true);
            if (is_array($decoded)) {
                $raw = $decoded;
            }
        }

        return $this->normalizeSettings($raw);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array{
     *     carousel_version: string,
     *     home_items_limit: int,
     *     site_privacy_mode: bool,
     *     allowed_audio_extensions: list<string>,
     *     audio_extension_groups: list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}>
     * }
     */
    public function update(array $changes): array
    {
        $current = $this->get();

        if (array_key_exists('audio_extension_groups', $changes) && ! array_key_exists('allowed_audio_extensions', $changes)) {
            unset($current['allowed_audio_extensions']);
        } elseif (array_key_exists('allowed_audio_extensions', $changes) && ! array_key_exists('audio_extension_groups', $changes)) {
            $changes['audio_extension_groups'] = $this->syncGroupsWithExtensions(
                $current['audio_extension_groups'],
                $this->normalizeExtensions($changes['allowed_audio_extensions'])
            );
        }

        if (array_key_exists('site_visibility_mode', $changes)) {
            $changes['site_privacy_mode'] = $changes['site_visibility_mode'] !== self::VISIBILITY_PUBLIC;
        } elseif (array_key_exists('site_privacy_mode', $changes)) {
            $changes['site_visibility_mode'] = $changes['site_privacy_mode']
                ? self::VISIBILITY_HOME_ONLY
                : self::VISIBILITY_PUBLIC;
        }

        if (array_key_exists('torrent_settings', $changes) && is_array($changes['torrent_settings']) && array_key_exists('enabled', $changes['torrent_settings'])) {
            $changes['torrent_enabled'] = (bool) $changes['torrent_settings']['enabled'];
        } elseif (array_key_exists('torrent_enabled', $changes)) {
            $ts = is_array($current['torrent_settings'] ?? null) ? $current['torrent_settings'] : [];
            $ts['enabled'] = (bool) $changes['torrent_enabled'];
            $changes['torrent_settings'] = $ts;
        }

        $merged = array_merge($current, $changes);
        $next = $this->normalizeSettings($merged);

        Storage::disk('local')->put(
            self::SETTINGS_PATH,
            json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );

        return $next;
    }

    /**
     * @return list<string>
     */
    public function allowedAudioExtensions(): array
    {
        return $this->get()['allowed_audio_extensions'];
    }

    public function visibilityMode(): string
    {
        return (string) ($this->get()['site_visibility_mode'] ?? self::VISIBILITY_PUBLIC);
    }

    public function isPrivacyModeEnabled(): bool
    {
        return $this->visibilityMode() !== self::VISIBILITY_PUBLIC;
    }

    public function isFullyPrivate(): bool
    {
        return $this->visibilityMode() === self::VISIBILITY_PRIVATE;
    }

    public function isHomeOnly(): bool
    {
        return $this->visibilityMode() === self::VISIBILITY_HOME_ONLY;
    }

    public function isTorrentEnabled(): bool
    {
        return (bool) ($this->get()['torrent_settings']['enabled'] ?? $this->get()['torrent_enabled'] ?? true);
    }

    /**
     * @return array{
     *     enabled: bool,
     *     torrentio_base_url: string,
     *     search_cache_hours: int,
     *     retention_days: int,
     *     max_concurrent_per_user: int,
     *     allowed_video_extensions: list<string>
     * }
     */
    public function torrentSettings(): array
    {
        return $this->get()['torrent_settings'];
    }

    public function siteLogo(): ?string
    {
        return $this->get()['site_logo'] ?? null;
    }

    public function resolvedSiteLogo(): string
    {
        return $this->siteLogo() ?? self::DEFAULT_SITE_LOGO;
    }

    public function siteFavicon(): ?string
    {
        return $this->get()['site_favicon'] ?? null;
    }

    public function resolvedSiteFavicon(): string
    {
        return $this->siteFavicon() ?? self::DEFAULT_SITE_FAVICON;
    }

    public function contactEmail(): ?string
    {
        $email = $this->get()['contact_email'] ?? null;
        if (! is_string($email)) {
            return null;
        }

        $trimmed = trim($email);

        return $trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false
            ? $trimmed
            : null;
    }

    /**
     * @return array{site_name: string, brand_title: string, default_description: string, default_keywords: string, titles: array<string, string>}
     */
    public function seoSettings(): array
    {
        return $this->get()['seo_settings'];
    }

    /**
     * @return array{mode: string, all_vip: bool, standard_users: bool, vip_plan_ids: list<int>, role_ids: list<int>}
     */
    public function twoFactorPolicy(): array
    {
        return $this->get()['two_factor_policy'];
    }

    /**
     * @return list<string>
     */
    public function allowedSubtitleExtensions(): array
    {
        foreach ($this->audioExtensionGroups() as $group) {
            if ($group['id'] === self::SUBTITLE_GROUP_ID) {
                return $group['extensions'];
            }
        }

        return self::DEFAULT_SUBTITLE_EXTENSIONS;
    }

    /**
     * @return list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}>
     */
    public function audioExtensionGroups(): array
    {
        return $this->get()['audio_extension_groups'];
    }

    public function shouldRunFfprobeForExtension(string $fileNameOrExt): bool
    {
        $ext = strtolower(ltrim(pathinfo($fileNameOrExt, PATHINFO_EXTENSION) ?: $fileNameOrExt, '.'));
        if ($ext === '') {
            return false;
        }

        foreach ($this->audioExtensionGroups() as $group) {
            if ($group['id'] === self::AUDIO_GROUP_ID) {
                return in_array($ext, $group['extensions'], true);
            }
        }

        return false;
    }

    public function isSubtitleExtension(string $fileNameOrExt): bool
    {
        $ext = strtolower(ltrim(pathinfo($fileNameOrExt, PATHINFO_EXTENSION) ?: $fileNameOrExt, '.'));
        if ($ext === '') {
            return false;
        }

        foreach ($this->audioExtensionGroups() as $group) {
            if ($group['id'] === self::SUBTITLE_GROUP_ID) {
                return in_array($ext, $group['extensions'], true);
            }
        }

        return false;
    }

    /**
     * @param  list<string>|null  $extensions
     */
    public function formatAllowedExtensionsLabel(?array $extensions = null): string
    {
        $list = $extensions ?? $this->allowedAudioExtensions();

        return implode(', ', array_map('strtoupper', $list));
    }

    /**
     * @param  array<int, mixed>|string  $input
     * @return list<string>
     */
    public function normalizeExtensions(array|string $input): array
    {
        $items = is_string($input)
            ? (preg_split('/[\s,;]+/', $input) ?: [])
            : $input;

        $normalized = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $ext = strtolower(ltrim(trim((string) $item), '.'));
            if ($ext === '' || ! preg_match('/^[a-z0-9]{1,16}$/', $ext)) {
                continue;
            }

            if (! in_array($ext, $normalized, true)) {
                $normalized[] = $ext;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<int, mixed>  $groups
     * @return list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}>
     */
    public function normalizeGroups(array $groups): array
    {
        $audioExtensions = null;
        $subtitleExtensions = null;
        $customGroups = [];
        $usedIds = [self::AUDIO_GROUP_ID, self::SUBTITLE_GROUP_ID];

        foreach ($groups as $index => $group) {
            if (! is_array($group)) {
                continue;
            }

            $rawId = trim((string) ($group['id'] ?? ''));
            $slugId = Str::slug($rawId);
            $extensions = $this->normalizeExtensions(is_array($group['extensions'] ?? null) ? $group['extensions'] : []);

            if ($slugId === self::AUDIO_GROUP_ID) {
                $audioExtensions = $extensions;

                continue;
            }

            if ($slugId === self::SUBTITLE_GROUP_ID) {
                $subtitleExtensions = $extensions;

                continue;
            }

            $name = trim((string) ($group['name'] ?? ''));
            if ($name === '' || $extensions === []) {
                continue;
            }

            $id = $slugId !== '' ? $slugId : Str::slug($name);
            if ($id === '' || in_array($id, $usedIds, true)) {
                $id = 'grup-'.($index + 1);
                while (in_array($id, $usedIds, true)) {
                    $id .= '-x';
                }
            }
            $usedIds[] = $id;

            $customGroups[] = [
                'id' => substr($id, 0, 64),
                'name' => mb_substr($name, 0, 80),
                'extensions' => $extensions,
                'ffprobe_enabled' => false,
                'locked' => false,
            ];
        }

        return array_merge(
            [
                [
                    'id' => self::AUDIO_GROUP_ID,
                    'name' => 'Ses Uzantıları',
                    'extensions' => $audioExtensions ?? self::DEFAULT_AUDIO_EXTENSIONS,
                    'ffprobe_enabled' => true,
                    'locked' => true,
                ],
                [
                    'id' => self::SUBTITLE_GROUP_ID,
                    'name' => 'Altyazı Uzantıları',
                    'extensions' => $subtitleExtensions ?? self::DEFAULT_SUBTITLE_EXTENSIONS,
                    'ffprobe_enabled' => false,
                    'locked' => true,
                ],
            ],
            $customGroups
        );
    }

    /**
     * @param  list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}>  $groups
     * @param  list<string>  $allowedExtensions
     * @return list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}>
     */
    private function syncGroupsWithExtensions(array $groups, array $allowedExtensions): array
    {
        if ($allowedExtensions === []) {
            return $groups;
        }

        $synced = [];
        $assigned = [];
        foreach ($groups as $group) {
            $kept = array_values(array_intersect($group['extensions'], $allowedExtensions));
            if ($group['locked'] || $kept !== []) {
                $synced[] = [
                    'id' => $group['id'],
                    'name' => $group['name'],
                    'extensions' => $kept,
                    'ffprobe_enabled' => $group['id'] === self::AUDIO_GROUP_ID,
                    'locked' => $group['locked'],
                ];
                foreach ($kept as $ext) {
                    $assigned[] = $ext;
                }
            }
        }

        $unassigned = array_values(array_diff($allowedExtensions, $assigned));
        if ($unassigned !== [] && $synced !== []) {
            $synced[0]['extensions'] = array_values(array_unique(array_merge($synced[0]['extensions'], $unassigned)));
        }

        return $synced;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{
     *     carousel_version: string,
     *     home_items_limit: int,
     *     site_privacy_mode: bool,
     *     allowed_audio_extensions: list<string>,
     *     audio_extension_groups: list<array{id: string, name: string, extensions: list<string>, ffprobe_enabled: bool, locked: bool}>
     * }
     */
    private function normalizeSettings(array $raw): array
    {
        $version = in_array($raw['carousel_version'] ?? 'v1', ['v1', 'v2'], true)
            ? (string) ($raw['carousel_version'] ?? 'v1')
            : 'v1';

        $homeItemsLimit = (int) ($raw['home_items_limit'] ?? 16);
        if ($homeItemsLimit < 1 || $homeItemsLimit > 100) {
            $homeItemsLimit = 16;
        }

        $groups = self::DEFAULT_AUDIO_EXTENSION_GROUPS;
        if (array_key_exists('audio_extension_groups', $raw) && is_array($raw['audio_extension_groups'])) {
            $hasLockedGroup = false;
            foreach ($raw['audio_extension_groups'] as $group) {
                if (is_array($group) && in_array($group['id'] ?? '', [self::AUDIO_GROUP_ID, self::SUBTITLE_GROUP_ID], true)) {
                    $hasLockedGroup = true;

                    break;
                }
            }

            if ($hasLockedGroup) {
                $groups = $this->normalizeGroups($raw['audio_extension_groups']);
            }
        } elseif (array_key_exists('allowed_audio_extensions', $raw) && is_array($raw['allowed_audio_extensions'])) {
            $parsedExtensions = $this->normalizeExtensions($raw['allowed_audio_extensions']);
            if ($parsedExtensions !== []) {
                $groups = $this->syncGroupsWithExtensions($groups, $parsedExtensions);
            }
        }

        $extensions = [];
        foreach ($groups as $group) {
            foreach ($group['extensions'] as $ext) {
                if (! in_array($ext, $extensions, true)) {
                    $extensions[] = $ext;
                }
            }
        }

        if ($extensions === []) {
            $extensions = self::DEFAULT_ALLOWED_AUDIO_EXTENSIONS;
            $groups = self::DEFAULT_AUDIO_EXTENSION_GROUPS;
        }

        $brandName = array_key_exists('site_brand_name', $raw)
            ? $this->normalizeBrandText($raw['site_brand_name'], 40)
            : self::DEFAULT_SITE_BRAND_NAME;

        $brandTagline = array_key_exists('site_brand_tagline', $raw)
            ? $this->normalizeBrandText($raw['site_brand_tagline'], 80)
            : self::DEFAULT_SITE_BRAND_TAGLINE;

        $logoHeight = (int) ($raw['site_logo_height'] ?? self::DEFAULT_SITE_LOGO_HEIGHT);
        if ($logoHeight < 20 || $logoHeight > 120) {
            $logoHeight = self::DEFAULT_SITE_LOGO_HEIGHT;
        }

        $visibilityMode = $this->normalizeVisibilityMode($raw);

        $torrentSettings = $this->normalizeTorrentSettings($raw);

        $privateLandingNote = array_key_exists('private_landing_note', $raw) && is_string($raw['private_landing_note'])
            ? trim($raw['private_landing_note'])
            : '';

        $contactEmail = array_key_exists('contact_email', $raw) && is_string($raw['contact_email'])
            ? trim($raw['contact_email'])
            : '';

        $rawCampaign = is_array($raw['force_password_reset_campaign'] ?? null)
            ? $raw['force_password_reset_campaign']
            : null;
        $forcePasswordResetCampaign = null;
        if ($rawCampaign && isset($rawCampaign['total_targeted'])) {
            $forcePasswordResetCampaign = [
                'triggered_at' => is_string($rawCampaign['triggered_at'] ?? null) ? $rawCampaign['triggered_at'] : null,
                'total_targeted' => max(0, (int) $rawCampaign['total_targeted']),
            ];
        }

        return [
            'carousel_version' => $version,
            'home_items_limit' => $homeItemsLimit,
            'site_visibility_mode' => $visibilityMode,
            'site_privacy_mode' => $visibilityMode !== self::VISIBILITY_PUBLIC,
            'private_landing_note' => $privateLandingNote !== '' ? mb_substr($privateLandingNote, 0, 1000) : null,
            'contact_email' => $contactEmail !== '' ? mb_substr($contactEmail, 0, 150) : null,
            'force_password_reset_campaign' => $forcePasswordResetCampaign,
            'torrent_enabled' => $torrentSettings['enabled'],
            'torrent_settings' => $torrentSettings,
            'site_logo' => $this->normalizeSiteLogo($raw['site_logo'] ?? null),
            'site_favicon' => $this->normalizeSiteLogo($raw['site_favicon'] ?? null),
            'site_logo_height' => $logoHeight,
            'site_brand_name' => $brandName,
            'site_brand_tagline' => $brandTagline,
            'allowed_audio_extensions' => $extensions,
            'audio_extension_groups' => $groups,
            'seo_settings' => $this->normalizeSeoSettings($raw['seo_settings'] ?? null),
            'social_channels' => $this->normalizeSocialChannels($raw['social_channels'] ?? null),
            'two_factor_policy' => $this->normalizeTwoFactorPolicy($raw['two_factor_policy'] ?? null),
        ];
    }

    /**
     * @return array{
     *     enabled: bool,
     *     torrentio_base_url: string,
     *     search_cache_hours: int,
     *     retention_days: int,
     *     max_concurrent_per_user: int,
     *     allowed_video_extensions: list<string>
     * }
     */
    private function normalizeTorrentSettings(array $raw): array
    {
        $ts = is_array($raw['torrent_settings'] ?? null) ? $raw['torrent_settings'] : [];
        $enabled = array_key_exists('enabled', $ts)
            ? (bool) $ts['enabled']
            : (array_key_exists('torrent_enabled', $raw) ? (bool) $raw['torrent_enabled'] : true);

        $baseUrl = trim((string) ($ts['torrentio_base_url'] ?? 'https://torrentio.strem.fun'));
        if ($baseUrl === '' || ! filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            $baseUrl = 'https://torrentio.strem.fun';
        }
        $baseUrl = rtrim($baseUrl, '/');

        $cacheHours = (int) ($ts['search_cache_hours'] ?? 6);
        if ($cacheHours < 1 || $cacheHours > 168) {
            $cacheHours = 6;
        }

        $retentionDays = (int) ($ts['retention_days'] ?? 3);
        if ($retentionDays < 1 || $retentionDays > 30) {
            $retentionDays = 3;
        }

        $maxConcurrent = (int) ($ts['max_concurrent_per_user'] ?? 2);
        if ($maxConcurrent < 0 || $maxConcurrent > 50) {
            $maxConcurrent = 2;
        }

        $defaultExts = ['mkv', 'mp4', 'avi', 'mov', 'm4v', 'wmv', 'ts', 'm2ts', 'webm', 'flv'];
        $rawExts = $ts['allowed_video_extensions'] ?? $defaultExts;
        $exts = $this->normalizeExtensions(is_array($rawExts) ? $rawExts : $defaultExts);
        if ($exts === []) {
            $exts = $defaultExts;
        }

        return [
            'enabled' => $enabled,
            'torrentio_base_url' => $baseUrl,
            'search_cache_hours' => $cacheHours,
            'retention_days' => $retentionDays,
            'max_concurrent_per_user' => $maxConcurrent,
            'allowed_video_extensions' => $exts,
        ];
    }

    private function normalizeVisibilityMode(array $raw): string
    {
        $rawMode = $raw['site_visibility_mode'] ?? null;
        if (is_string($rawMode) && in_array($rawMode, self::ALLOWED_VISIBILITY_MODES, true)) {
            return $rawMode;
        }

        if (! empty($raw['site_privacy_mode'])) {
            return self::VISIBILITY_HOME_ONLY;
        }

        return self::VISIBILITY_PUBLIC;
    }

    private function normalizeBrandText(mixed $raw, int $maxLen): string
    {
        if (! is_string($raw)) {
            return '';
        }

        return mb_substr(trim($raw), 0, $maxLen);
    }

    private function normalizeSiteLogo(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || str_contains($trimmed, '..')) {
            return null;
        }

        if (str_starts_with($trimmed, '/storage/branding/') || str_starts_with($trimmed, '/assets/images/')) {
            return mb_substr($trimmed, 0, 255);
        }

        return null;
    }

    /**
     * @return list<array{id: string, platform: string, label: string, url: string}>
     */
    private function normalizeSocialChannels(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $channels = [];
        $usedIds = [];

        foreach (array_slice($raw, 0, 30) as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $platform = strtolower(trim((string) ($item['platform'] ?? '')));
            if (! in_array($platform, self::ALLOWED_SOCIAL_PLATFORMS, true)) {
                continue;
            }

            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '' || ! preg_match('/^https?:\/\//i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }

            $rawId = Str::slug(trim((string) ($item['id'] ?? '')));
            $id = $rawId !== '' ? substr($rawId, 0, 64) : ($platform.'-'.($index + 1));
            while (in_array($id, $usedIds, true)) {
                $id .= '-x';
            }
            $usedIds[] = $id;

            $label = mb_substr(trim((string) ($item['label'] ?? '')), 0, 80);

            $channels[] = [
                'id' => $id,
                'platform' => $platform,
                'label' => $label,
                'url' => mb_substr($url, 0, 500),
            ];
        }

        return $channels;
    }

    /**
     * @return array{site_name: string, brand_title: string, default_description: string, default_keywords: string, titles: array<string, string>}
     */
    private function normalizeSeoSettings(mixed $raw): array
    {
        $input = is_array($raw) ? $raw : [];
        $defaults = self::DEFAULT_SEO_SETTINGS;

        $pick = static function (mixed $val, string $fallback, int $maxLen): string {
            if (! is_string($val)) {
                return $fallback;
            }
            $trimmed = trim($val);

            return $trimmed !== '' ? mb_substr($trimmed, 0, $maxLen) : $fallback;
        };

        $rawTitles = is_array($input['titles'] ?? null) ? $input['titles'] : [];
        $titles = [];
        foreach ($defaults['titles'] as $key => $defaultTitle) {
            $titles[$key] = $pick($rawTitles[$key] ?? null, $defaultTitle, 200);
        }

        return [
            'site_name' => $pick($input['site_name'] ?? null, $defaults['site_name'], 120),
            'brand_title' => $pick($input['brand_title'] ?? null, $defaults['brand_title'], 160),
            'default_description' => $pick($input['default_description'] ?? null, $defaults['default_description'], 500),
            'default_keywords' => $pick($input['default_keywords'] ?? null, $defaults['default_keywords'], 500),
            'titles' => $titles,
        ];
    }

    /**
     * @return array{mode: string, all_vip: bool, standard_users: bool, vip_plan_ids: list<int>, role_ids: list<int>}
     */
    private function normalizeTwoFactorPolicy(mixed $raw): array
    {
        $input = is_array($raw) ? $raw : [];
        $mode = is_string($input['mode'] ?? null) && in_array($input['mode'], ['disabled', 'all_users', 'groups'], true)
            ? $input['mode']
            : 'disabled';

        $normalizeIds = static function (mixed $values): array {
            if (! is_array($values)) {
                return [];
            }

            $ids = [];
            foreach ($values as $value) {
                $int = (int) $value;
                if ($int > 0 && ! in_array($int, $ids, true)) {
                    $ids[] = $int;
                }
            }

            return $ids;
        };

        return [
            'mode' => $mode,
            'all_vip' => (bool) ($input['all_vip'] ?? false),
            'standard_users' => (bool) ($input['standard_users'] ?? false),
            'vip_plan_ids' => $normalizeIds($input['vip_plan_ids'] ?? []),
            'role_ids' => $normalizeIds($input['role_ids'] ?? []),
        ];
    }
}
