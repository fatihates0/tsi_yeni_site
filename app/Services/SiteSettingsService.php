<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SiteSettingsService
{
    public const string SETTINGS_PATH = 'site_settings.json';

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

    public function isPrivacyModeEnabled(): bool
    {
        return (bool) ($this->get()['site_privacy_mode'] ?? false);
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

        return [
            'carousel_version' => $version,
            'home_items_limit' => $homeItemsLimit,
            'site_privacy_mode' => (bool) ($raw['site_privacy_mode'] ?? false),
            'allowed_audio_extensions' => $extensions,
            'audio_extension_groups' => $groups,
        ];
    }
}
