<?php

return [
    'retention_days' => (int) env('SUBTITLE_CONVERTER_RETENTION_DAYS', 3),

    'max_upload_kb' => (int) env('SUBTITLE_CONVERTER_MAX_UPLOAD_KB', 51200), // 50 MB (supports large 4K .sup)

    'process_timeout' => (int) env('SUBTITLE_CONVERTER_TIMEOUT', 300),

    'formats' => [
        'srt' => [
            'label' => 'SRT (SubRip)',
            'ext' => 'srt',
            'mime' => 'application/x-subrip',
            'type' => 'text',
            'description' => 'Evrensel metin altyazı formatı. Tüm oynatıcılarla uyumludur.',
        ],
        'vtt' => [
            'label' => 'WebVTT (.vtt)',
            'ext' => 'vtt',
            'mime' => 'text/vtt',
            'type' => 'text',
            'description' => 'Modern web oynatıcılar (HTML5, HLS) için standart format.',
        ],
        'ass' => [
            'label' => 'ASS (Advanced SubStation)',
            'ext' => 'ass',
            'mime' => 'text/x-ssa',
            'type' => 'text',
            'description' => 'Gelişmiş tipografi, konumlandırma ve stil destekli format.',
        ],
        'ttml' => [
            'label' => 'TTML / DFXP',
            'ext' => 'ttml',
            'mime' => 'application/ttml+xml',
            'type' => 'text',
            'description' => 'Netflix ve profesyonel yayıncılık XML altyazı standardı.',
        ],
        'sup' => [
            'label' => 'SUP (Blu-ray PGS)',
            'ext' => 'sup',
            'mime' => 'application/octet-stream',
            'type' => 'bitmap',
            'description' => 'Blu-ray & 4K Remux uyumlu yüksek kaliteli bitmap altyazı.',
        ],
    ],

    'fps_presets' => [
        '23.976' => 24000 / 1001,
        '24' => 24.0,
        '25' => 25.0,
        '29.97' => 30000 / 1001,
        '30' => 30.0,
        '50' => 50.0,
        '59.94' => 60000 / 1001,
        '60' => 60.0,
    ],

    'sup_resolutions' => [
        '1920x1080' => ['width' => 1920, 'height' => 1080, 'label' => '1080p (Full HD)'],
        '3840x2160' => ['width' => 3840, 'height' => 2160, 'label' => '2160p (4K UHD)'],
        '1280x720' => ['width' => 1280, 'height' => 720, 'label' => '720p (HD)'],
    ],

    'ocr_languages' => [
        'tur' => 'Türkçe',
        'eng' => 'İngilizce',
        'deu' => 'Almanca',
        'fra' => 'Fransızca',
        'spa' => 'İspanyolca',
        'ita' => 'İtalyanca',
        'jpn' => 'Japonca',
    ],

    'binaries' => [
        'subtitle_edit' => env('SUBTITLE_EDIT_BIN', 'subtitleedit'),
        'pgsrip' => env('PGSRIP_BIN', 'pgsrip'),
        'bdsup2sub' => env('BDSUP2SUB_BIN', 'bdsup2sub++'),
        'ass2bdnxml' => env('ASS2BDNXML_BIN', 'ass2bdnxml'),
        'tesseract' => env('TESSERACT_BIN', 'tesseract'),
    ],

    'default_style' => [
        'font_name' => env('SUBTITLE_DEFAULT_FONT', 'Arial'),
        'font_size_1080p' => 58,
        'primary_color' => '&H00EBEBEB',
        'outline_color' => '&H00000000',
        'back_color' => '&H80000000',
        'outline' => 2.5,
        'shadow' => 1.2,
        'margin_v' => 65,
        'margin_h' => 80,
    ],
];
