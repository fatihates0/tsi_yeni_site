@extends('emails.layout')

@php
    $tone = $tone ?? 'info';
    $tonePalette = match ($tone) {
        'success' => ['bg' => '#064e3b', 'border' => '#10b981', 'text' => '#6ee7b7', 'btn' => '#10b981', 'btnText' => '#042f2e'],
        'warning' => ['bg' => '#451a03', 'border' => '#f59e0b', 'text' => '#fcd34d', 'btn' => '#f59e0b', 'btnText' => '#271300'],
        'danger'  => ['bg' => '#450a0a', 'border' => '#ef4444', 'text' => '#fca5a5', 'btn' => '#ef4444', 'btnText' => '#ffffff'],
        default   => ['bg' => '#083344', 'border' => '#06b6d4', 'text' => '#67e8f9', 'btn' => '#06b6d4', 'btnText' => '#042f2e'],
    };
@endphp

@section('content')
    @if(!empty($heading))
        <h1 style="margin:0 0 16px 0; font-size:21px; line-height:1.35; font-weight:700; color:#f8fafc;">
            {{ $heading }}
        </h1>
    @endif

    @if(!empty($greeting))
        <p style="margin:0 0 14px 0; font-size:15px; line-height:1.6; font-weight:600; color:#f1f5f9;">
            {{ $greeting }}
        </p>
    @endif

    @foreach(($introLines ?? []) as $line)
        <p style="margin:0 0 12px 0; font-size:14px; line-height:1.65; color:#cbd5e1;">
            {{ $line }}
        </p>
    @endforeach

    @if(!empty($highlightBox))
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:18px 0; background-color:#0b1115; border:1px dashed {{ $tonePalette['border'] }}; border-radius:10px;">
            <tr>
                <td align="center" style="padding:14px 16px;">
                    @if(!empty($highlightLabel))
                        <div style="margin:0 0 6px 0; font-size:11px; font-weight:700; letter-spacing:0.8px; text-transform:uppercase; color:#94a3b8;">
                            {{ $highlightLabel }}
                        </div>
                    @endif
                    <div style="font-family:Consolas, Monaco, 'Courier New', monospace; font-size:20px; font-weight:700; letter-spacing:1.5px; color:{{ $tonePalette['text'] }};">
                        {{ $highlightBox }}
                    </div>
                </td>
            </tr>
        </table>
    @endif

    @if(!empty($details) && is_array($details))
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:18px 0; background-color:#0d1419; border:1px solid #1e2d36; border-radius:10px; overflow:hidden;">
            @foreach($details as $label => $value)
                <tr>
                    <td style="padding:10px 14px; font-size:13px; color:#94a3b8; border-bottom:{{ $loop->last ? 'none' : '1px solid #1a262e' }}; width:38%; vertical-align:top;">
                        {{ $label }}
                    </td>
                    <td style="padding:10px 14px; font-size:13px; font-weight:600; color:#f1f5f9; border-bottom:{{ $loop->last ? 'none' : '1px solid #1a262e' }}; vertical-align:top; word-break:break-word;">
                        {{ $value }}
                    </td>
                </tr>
            @endforeach
        </table>
    @endif

    @if(!empty($actionText) && !empty($actionUrl))
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 20px 0;">
            <tr>
                <td align="center">
                    <a href="{{ $actionUrl }}" target="_blank" rel="noopener" style="display:inline-block; padding:12px 26px; border-radius:10px; background-color:{{ $tonePalette['btn'] }}; color:{{ $tonePalette['btnText'] }}; font-size:14px; font-weight:700; text-decoration:none; letter-spacing:0.2px;">
                        {{ $actionText }}
                    </a>
                </td>
            </tr>
        </table>
    @endif

    @foreach(($outroLines ?? []) as $line)
        <p style="margin:0 0 10px 0; font-size:13px; line-height:1.6; color:#94a3b8;">
            {{ $line }}
        </p>
    @endforeach

    @if(!empty($actionUrl))
        <div style="margin-top:20px; padding-top:16px; border-top:1px solid #1e2d36;">
            <p style="margin:0 0 6px 0; font-size:12px; line-height:1.5; color:#64748b;">
                Buton çalışmazsa aşağıdaki bağlantıyı tarayıcınıza kopyalayabilirsiniz:
            </p>
            <p style="margin:0; font-size:12px; line-height:1.5; word-break:break-all; color:#38bdf8;">
                <a href="{{ $actionUrl }}" style="color:#38bdf8; text-decoration:underline;">{{ $actionUrl }}</a>
            </p>
        </div>
    @endif
@endsection
