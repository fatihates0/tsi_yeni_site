@extends('errors.layout')

@section('code', '403')
@section('badge', 'YETKİSİZ ERİŞİM (403)')
@section('title', 'Yetkisiz Erişim')
@section('message', 'Bu sayfayı veya işlemi görüntülemek için gerekli yetkiye sahip değilsiniz.')

@section('icon')
    <svg viewBox="0 0 24 24">
        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10" />
        <path d="M12 8v4" />
        <path d="M12 16h.01" />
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
