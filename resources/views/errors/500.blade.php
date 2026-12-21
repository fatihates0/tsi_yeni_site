@extends('errors.layout')

@section('code', '500')
@section('badge', 'SUNUCU HATASI (500)')
@section('title', 'Beklenmeyen Bir Hata Oluştu')
@section('message', 'İsteğiniz işlenirken sunucu tarafında geçici bir sorun yaşandı. Lütfen biraz sonra tekrar deneyin.')

@section('icon')
    <svg viewBox="0 0 24 24">
        <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
        <path d="M12 9v4" />
        <path d="M12 17h.01" />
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
    <button type="button" onclick="window.location.reload()" class="btn btn-secondary">
        Sayfayı Yenile
    </button>
@endsection
