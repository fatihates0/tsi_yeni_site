<!DOCTYPE html>
<html lang="tr" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('code') — @yield('title') | TSI</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=poppins:400,500,600,700&display=swap" rel="stylesheet" />
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            height: 100%;
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background-color: #0e1518;
            color: #f9f8ff;
            -webkit-font-smoothing: antialiased;
        }
        ::selection { background: #f5c518; color: #0e1518; }
        .page {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px;
            position: relative;
            overflow: hidden;
            background:
                radial-gradient(circle at 50% 0%, rgba(245, 197, 24, 0.08) 0%, transparent 55%),
                #0e1518;
        }
        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 24px;
            text-decoration: none;
            color: #f9f8ff;
            font-weight: 700;
            font-size: 15px;
            letter-spacing: 0.02em;
            opacity: 0.9;
        }
        .brand-dot {
            width: 10px;
            height: 10px;
            border-radius: 9999px;
            background: #f5c518;
            box-shadow: 0 0 14px rgba(245, 197, 24, 0.7);
        }
        .card {
            background-color: #161e24;
            border: 1px solid #2a343c;
            border-radius: 24px;
            padding: 36px 32px;
            max-width: 440px;
            width: 100%;
            text-align: center;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 16px;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.65);
        }
        .icon-box {
            width: 56px;
            height: 56px;
            border-radius: 16px;
            background: rgba(245, 197, 24, 0.10);
            border: 1px solid rgba(245, 197, 24, 0.30);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #f5c518;
        }
        .icon-box svg {
            width: 28px;
            height: 28px;
            stroke: currentColor;
            fill: none;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }
        .badge {
            background: rgba(245, 197, 24, 0.15);
            color: #f5c518;
            font-weight: 700;
            font-size: 12px;
            padding: 5px 12px;
            border-radius: 10px;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        h1 {
            font-size: 22px;
            font-weight: 700;
            color: #f9f8ff;
            line-height: 1.3;
        }
        p.desc {
            font-size: 13px;
            color: #959ca3;
            line-height: 1.65;
        }
        .meta {
            width: 100%;
            background: #0e1518;
            border: 1px solid #2a343c;
            border-radius: 12px;
            padding: 10px 14px;
            font-size: 11px;
            color: #959ca3;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            word-break: break-word;
        }
        .meta strong { color: #f5c518; font-weight: 600; }
        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: center;
            padding-top: 6px;
            width: 100%;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            padding: 11px 20px;
            border-radius: 12px;
            text-decoration: none;
            cursor: pointer;
            border: 1px solid transparent;
            transition: filter 0.15s ease, background-color 0.15s ease, border-color 0.15s ease;
        }
        .btn svg {
            width: 16px;
            height: 16px;
            stroke: currentColor;
            fill: none;
            stroke-width: 2;
            stroke-linecap: round;
            stroke-linejoin: round;
        }
        .btn-primary {
            background: #f5c518;
            color: #0e1518;
        }
        .btn-primary:hover { filter: brightness(1.06); }
        .btn-secondary {
            background: #0e1518;
            color: #f9f8ff;
            border-color: #2a343c;
        }
        .btn-secondary:hover {
            border-color: #3d4a55;
            background: #131b20;
        }
        .footer {
            margin-top: 24px;
            font-size: 12px;
            color: #6b737a;
        }
    </style>
</head>
<body>
    <main class="page">
        <a href="{{ url('/') }}" class="brand">
            <span class="brand-dot"></span>
            <span>TürkçeSesİndir.com</span>
        </a>

        <section class="card">
            <div class="icon-box">
                @yield('icon')
            </div>

            <span class="badge">@yield('badge')</span>

            <h1>@yield('title')</h1>

            <p class="desc">@yield('message')</p>

            @hasSection('meta')
                <div class="meta">@yield('meta')</div>
            @endif

            <div class="actions">
                @yield('actions')
            </div>
        </section>

        <footer class="footer">
            &copy; {{ date('Y') }} TSI — TürkçeSesİndir.com
        </footer>
    </main>
</body>
</html>
