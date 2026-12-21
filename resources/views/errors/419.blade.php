@extends('errors.layout')

@section('code', '419')
@section('badge', 'OTURUM SÜRESİ DOLDU (419)')
@section('title', 'Oturum Süresi Doldu')
@section('message', 'Güvenlik nedeniyle sayfa oturumunuzun süresi doldu. Sayfayı yenileyip işleminizi tekrar deneyebilirsiniz.')

@section('icon')
    <svg viewBox="0 0 24 24">
        <circle cx="12" cy="12" r="10" />
        <polyline points="12 6 12 12 16 14" />
    </svg>
@endsection

@section('actions')
    <button type="button" onclick="window.location.reload()" class="btn btn-primary">
        <svg viewBox="0 0 24 24">
            <path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8" />
            <path d="M21 3v5h-5" />
        </svg>
        Sayfayı Yenile
    </button>
    <a href="{{ url('/') }}" class="btn btn-secondary">
        Ana Sayfaya Dön
    </a>
@endsection
