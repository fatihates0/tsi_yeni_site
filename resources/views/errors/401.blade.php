@extends('errors.layout')

@section('code', '401')
@section('badge', 'OTURUM GEREKLİ (401)')
@section('title', 'Giriş Yapmanız Gerekiyor')
@section('message', 'Bu sayfayı görüntülemek için hesabınıza giriş yapmanız gerekmektedir.')

@section('icon')
    <svg viewBox="0 0 24 24">
        <rect width="18" height="11" x="3" y="11" rx="2" ry="2" />
        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
    </svg>
@endsection

@section('actions')
    <a href="{{ url('/login') }}" class="btn btn-primary">
        Giriş Yap
    </a>
    <a href="{{ url('/') }}" class="btn btn-secondary">
        Ana Sayfaya Dön
    </a>
@endsection
