<?php

use App\Http\Controllers\SeoController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/robots.txt', [SeoController::class, 'robots']);
Route::get('/sitemap.xml', [SeoController::class, 'sitemapIndex']);
Route::get('/sitemap-static.xml', [SeoController::class, 'sitemapStatic']);
Route::get('/sitemap-media.xml', [SeoController::class, 'sitemapMedia']);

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

Route::get('/kb-media/{folder}/{filename}', function (string $folder, string $filename) {
    if (! in_array($folder, ['images', 'videos'], true)) {
        abort(404);
    }

    $safe = basename($filename);
    $path = "kb/{$folder}/{$safe}";
    $disk = Storage::disk('public');

    if (! $disk->exists($path)) {
        abort(404);
    }

    return response()->file($disk->path($path), [
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->where('filename', '[A-Za-z0-9._-]+');

Route::get('/storage/avatars/{filename}', function (string $filename) {
    $safe = basename($filename);
    $path = "avatars/{$safe}";
    $disk = Storage::disk('public');

    if (! $disk->exists($path)) {
        abort(404);
    }

    return $disk->response($path, null, [
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->where('filename', '[A-Za-z0-9._-]+');

Route::get('/storage/branding/{filename}', function (string $filename) {
    $safe = basename($filename);
    $path = "branding/{$safe}";
    $disk = Storage::disk('public');

    if (! $disk->exists($path)) {
        abort(404);
    }

    return $disk->response($path, null, [
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->where('filename', '[A-Za-z0-9._-]+');

Route::get('/admin/{any?}', function (Request $request, SeoController $seoController) {
    $user = $request->user();

    if (! $user || ! $user->isAdmin()) {
        abort(404);
    }

    return app()->call([$seoController, 'spa']);
})->where('any', '.*');

Route::get('/{any?}', [SeoController::class, 'spa'])->where('any', '.*');
