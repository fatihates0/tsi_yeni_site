@extends('errors.layout')

@section('code', '404')
@section('badge', 'SAYFA BULUNAMADI (404)')
@section('title', 'Sayfa Bulunamadı')
@section('message', 'Aradığınız sayfa mevcut değil, taşınmış veya erişime kapalı olabilir.')

@section('icon')
    <svg viewBox="0 0 24 24">
        <path d="m13.5 8.5-5 5" />
        <path d="m8.5 8.5 5 5" />
        <circle cx="11" cy="11" r="8" />
        <path d="m21 21-4.3-4.3" />
    </svg>
@endsection

@section('actions')
    <a href="{{ url('/') }}" class="btn btn-primary">
        <svg viewBox="0 0 24 24">
            <path d="m12 19-7-7 7-7" />
            <path d="M19 12H5" />
        </svg>
        Ana Sayfaya Dön
    </a>
@endsection
