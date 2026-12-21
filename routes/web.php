<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/taxonomy-media/{folder}/{filename}', function (string $folder, string $filename) {
    if (! in_array($folder, ['audio_sources', 'fps_profiles', 'audio_editions', 'audio_codecs', 'posters'], true)) {
        abort(404);
    }

    $safe = basename($filename);
    $path = "{$folder}/{$safe}";
    $disk = Storage::disk('public');

    if (! $disk->exists($path)) {
        abort(404);
    }

    return $disk->response($path, null, [
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->where('filename', '[A-Za-z0-9._-]+');

Route::get('/admin/{any?}', function (Request $request) {
    $user = $request->user();

    if (! $user || ! $user->isAdmin()) {
        abort(404);
    }

    return view('app');
})->where('any', '.*');

Route::get('/{any?}', function () {
    return view('app');
})->where('any', '.*');
