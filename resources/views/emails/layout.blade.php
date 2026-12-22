@php
    $appName = config('app.name', 'TürkçeSesİndir');
    $appUrl = rtrim((string) config('app.url', 'https://turkcesesindir.com'), '/');
    $tone = $tone ?? 'info';

    $tonePalette = match ($tone) {
        'success' => ['bg' => '#064e3b', 'border' => '#10b981', 'text' => '#6ee7b7', 'btn' => '#10b981', 'btnText' => '#042f2e'],
        'warning' => ['bg' => '#451a03', 'border' => '#f59e0b', 'text' => '#fcd34d', 'btn' => '#f59e0b', 'btnText' => '#271300'],
        'danger'  => ['bg' => '#450a0a', 'border' => '#ef4444', 'text' => '#fca5a5', 'btn' => '#ef4444', 'btnText' => '#ffffff'],
        default   => ['bg' => '#083344', 'border' => '#06b6d4', 'text' => '#67e8f9', 'btn' => '#06b6d4', 'btnText' => '#042f2e'],
    };
@endphp
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <meta name="supported-color-schemes" content="dark">
    <title>{{ $subject ?? $heading ?? $appName }}</title>
</head>
<body style="margin:0; padding:0; background-color:#0b1115; color:#e2e8f0; font-family:-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing:antialiased;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color:#0b1115; width:100%; margin:0; padding:0;">
        <tr>
            <td align="center" style="padding:32px 16px;">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:600px; width:100%;">
                    <!-- Brand Header -->
                    <tr>
                        <td align="center" style="padding:0 0 20px 0;">
                            <a href="{{ $appUrl }}" style="text-decoration:none; display:inline-block;">
                                <span style="display:inline-block; padding:8px 16px; border-radius:999px; background-color:#111a20; border:1px solid #1e2d36; color:#f8fafc; font-size:15px; font-weight:700; letter-spacing:0.4px;">
                                    <span style="color:#06b6d4;">TSI</span> &bull; {{ $appName }}
                                </span>
                            </a>
                        </td>
                    </tr>

                    <!-- Main Card -->
                    <tr>
                        <td style="background-color:#111a20; border:1px solid #1e2d36; border-radius:14px; overflow:hidden; box-shadow:0 12px 32px rgba(0, 0, 0, 0.35);">
                            <!-- Top Accent Bar -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td style="height:4px; background-color:{{ $tonePalette['border'] }}; font-size:0; line-height:0;">&nbsp;</td>
                                </tr>
                            </table>

                            <!-- Card Body -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                                <tr>
                                    <td style="padding:28px 28px 24px 28px;">
                                        @if(!empty($category))
                                            <div style="margin:0 0 14px 0;">
                                                <span style="display:inline-block; padding:4px 10px; border-radius:6px; background-color:{{ $tonePalette['bg'] }}; border:1px solid {{ $tonePalette['border'] }}; color:{{ $tonePalette['text'] }}; font-size:11px; font-weight:700; letter-spacing:0.8px; text-transform:uppercase;">
                                                    {{ $category }}
                                                </span>
                                            </div>
                                        @endif

                                        @yield('content')
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td align="center" style="padding:20px 16px 0 16px;">
                            @if(!empty($footerNote))
                                <p style="margin:0 0 10px 0; font-size:12px; line-height:1.55; color:#64748b;">
                                    {{ $footerNote }}
                                </p>
                            @endif
                            <p style="margin:0; font-size:12px; line-height:1.55; color:#64748b;">
                                &copy; {{ date('Y') }} <a href="{{ $appUrl }}" style="color:#94a3b8; text-decoration:none;">{{ $appName }}</a>. Bu e-posta sistem tarafından otomatik olarak gönderilmiştir.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
