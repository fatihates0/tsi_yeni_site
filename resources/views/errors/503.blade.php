@extends('errors.layout')

@section('code', '503')
@section('badge', 'BAKIM ÇALIŞMASI (503)')
@section('title', 'Kısa Bir Bakımdayız')
@section('message', 'Sistemimizi iyileştirmek için planlı bir bakım çalışması yapıyoruz. Çok kısa süre içinde tekrar yayında olacağız.')

@section('icon')
    <svg viewBox="0 0 24 24">
        <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z" />
    </svg>
@endsection

@section('meta')
    Durum: <strong>Hizmet geçici olarak duraklatıldı</strong>
@endsection

@section('actions')
    <button type="button" onclick="window.location.reload()" class="btn btn-primary">
        <svg viewBox="0 0 24 24">
            <path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8" />
            <path d="M21 3v5h-5" />
        </svg>
        Tekrar Dene
    </button>
@endsection
