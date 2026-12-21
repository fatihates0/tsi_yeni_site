@extends('errors.layout')

@section('code', '429')
@section('badge', 'ÇOK FAZLA İSTEK (429)')
@section('title', 'İstek Limiti Aşıldı')
@section('message', 'Kısa süre içinde çok fazla istek gönderdiniz. Lütfen birkaç saniye bekleyip tekrar deneyin.')

@section('icon')
    <svg viewBox="0 0 24 24">
        <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z" />
    </svg>
@endsection

@section('actions')
    <button type="button" onclick="window.location.reload()" class="btn btn-primary">
        Tekrar Dene
    </button>
    <a href="{{ url('/') }}" class="btn btn-secondary">
        Ana Sayfaya Dön
    </a>
@endsection
