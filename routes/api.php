<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminVipController;
use App\Http\Controllers\Api\AudioRequestController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\ConverterController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StorageTransferController;
use App\Http\Controllers\Api\SupportController;
use Illuminate\Support\Facades\Route;

// Public & User SPA Endpoints
Route::get('/media', [MediaController::class, 'index']);
Route::get('/media/genres', [MediaController::class, 'genres']);
Route::get('/media/track-filters', [MediaController::class, 'trackFilters']);
Route::get('/media/{slugOrId}', [MediaController::class, 'show']);
Route::get('/actors/{name}', [MediaController::class, 'actorProfile']);
Route::get('/downloads/recent', [MediaController::class, 'recentDownloads']);
Route::post('/tracks/{trackId}/download', [MediaController::class, 'downloadTrack']);
Route::get('/tracks/{trackId}/stream', [MediaController::class, 'streamTrack'])->name('tracks.stream');
Route::get('/subtitles/{subtitleId}/stream', [MediaController::class, 'streamSubtitle']);
Route::post('/media/{mediaId}/seasons/{season}/zip', [MediaController::class, 'downloadSeasonZip'])->whereNumber(['mediaId', 'season'])->middleware('throttle:user-writes');
Route::get('/season-archives/{uuid}', [MediaController::class, 'showSeasonArchive'])->whereUuid('uuid')->name('season-archives.show');
Route::get('/season-archives/{uuid}/download', [MediaController::class, 'downloadSeasonArchive'])->whereUuid('uuid')->name('season-archives.download');

Route::get('/favorites', [FavoriteController::class, 'index']);
Route::post('/favorites/{mediaId}/toggle', [FavoriteController::class, 'toggle']);

Route::get('/comments/recent', [CommentController::class, 'recent']);
Route::get('/media/{mediaId}/comments', [CommentController::class, 'index']);
Route::post('/media/{mediaId}/comments', [CommentController::class, 'store'])->middleware('throttle:user-writes');
Route::post('/comments/{commentId}/pin', [CommentController::class, 'togglePin']);
Route::delete('/comments/{commentId}', [CommentController::class, 'destroy']);

Route::get('/converter', [ConverterController::class, 'index']);
Route::post('/converter/session', [ConverterController::class, 'createSession'])->middleware('throttle:user-writes');
Route::get('/converter/session/{uuid}', [ConverterController::class, 'showSession']);
Route::post('/converter', [ConverterController::class, 'store'])->middleware('throttle:user-writes');
Route::get('/converter/{uuidOrId}', [ConverterController::class, 'show']);
Route::get('/converter/{uuidOrId}/download', [ConverterController::class, 'download']);

Route::get('/support', [SupportController::class, 'index']);
Route::get('/support/unread-count', [SupportController::class, 'unreadCount']);
Route::get('/support/tracks/{trackId}', [SupportController::class, 'trackContext'])->whereNumber('trackId');
Route::get('/support/messages/{messageId}/attachment', [SupportController::class, 'downloadAttachment']);
Route::post('/support', [SupportController::class, 'store'])->middleware('throttle:user-writes');
Route::get('/support/{uuid}', [SupportController::class, 'show']);
Route::post('/support/{uuid}/reply', [SupportController::class, 'reply'])->middleware('throttle:user-writes');
Route::post('/support/{uuid}/close', [SupportController::class, 'close']);

Route::get('/audio-requests', [AudioRequestController::class, 'index']);
Route::get('/audio-requests/check', [AudioRequestController::class, 'check']);
Route::post('/audio-requests', [AudioRequestController::class, 'store'])->middleware('throttle:user-writes');

Route::get('/profile', [SettingsController::class, 'profile']);
Route::get('/profile/history', [SettingsController::class, 'history']);
Route::put('/profile', [SettingsController::class, 'updateProfile']);
Route::post('/profile/avatar', [SettingsController::class, 'updateAvatar']);
Route::put('/profile/password', [SettingsController::class, 'updatePassword']);
Route::put('/profile/preferences', [SettingsController::class, 'updatePreferences']);
Route::get('/vip-plans', [SettingsController::class, 'vipPlans']);
Route::get('/settings/site', [SettingsController::class, 'siteSettings']);

Route::get('/notifications', [NotificationController::class, 'index']);
Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->middleware('throttle:user-writes');
Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->whereUuid('id')->middleware('throttle:user-writes');
Route::delete('/notifications', [NotificationController::class, 'destroyAll'])->middleware('throttle:user-writes');
Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->whereUuid('id')->middleware('throttle:user-writes');

// Auth Endpoints
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
Route::get('/auth/check-username', [AuthController::class, 'checkUsername'])->middleware('throttle:auth-lookup');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-password-reset');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-password-reset');
Route::post('/auth/email/verification-notification', [AuthController::class, 'sendVerificationEmail'])->middleware('throttle:auth-password-reset');
Route::get('/auth/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
    ->middleware(['signed', 'throttle:auth-lookup'])
    ->name('verification.verify');
Route::post('/auth/logout', [AuthController::class, 'logout']);
Route::get('/auth/me', [AuthController::class, 'me']);

// Admin Panel API Endpoints (Admin Only)
Route::prefix('admin')->middleware('admin')->group(function () {
    Route::get('/dashboard', [AdminController::class, 'dashboard']);
    Route::get('/media', [AdminController::class, 'mediaIndex']);
    Route::post('/media/readiness', [AdminController::class, 'mediaReadiness']);
    Route::post('/media/upload-poster', [AdminController::class, 'mediaUploadPoster']);
    Route::post('/media/reorder', [AdminController::class, 'mediaReorder']);
    Route::post('/media', [AdminController::class, 'mediaStore']);
    Route::put('/media/{id}', [AdminController::class, 'mediaUpdate']);
    Route::post('/media/{id}/bump', [AdminController::class, 'mediaBump']);
    Route::delete('/media/{id}', [AdminController::class, 'mediaDestroy']);
    Route::get('/media/{mediaId}/season-archives', [AdminController::class, 'mediaSeasonArchives'])->whereNumber('mediaId');
    Route::get('/season-archives', [AdminController::class, 'seasonArchivesIndex']);
    Route::post('/season-archives/bulk-delete', [AdminController::class, 'seasonArchiveBulkDestroy']);
    Route::get('/season-archives/{uuid}/download', [AdminController::class, 'seasonArchiveDownload'])->whereUuid('uuid');
    Route::post('/season-archives/{uuid}/cancel', [AdminController::class, 'seasonArchiveCancel'])->whereUuid('uuid');
    Route::delete('/season-archives/{uuid}', [AdminController::class, 'seasonArchiveDestroy'])->whereUuid('uuid');
    Route::post('/media/{mediaId}/tracks/presign', [AdminController::class, 'trackPresign']);
    Route::post('/media/{mediaId}/tracks/complete', [AdminController::class, 'trackComplete']);
    Route::post('/media/{mediaId}/tracks/chunk', [AdminController::class, 'trackChunkUpload']);
    Route::post('/media/{mediaId}/tracks/chunk/finish', [AdminController::class, 'trackChunkFinish']);
    Route::delete('/media/{mediaId}/tracks/chunk/{uploadId}', [AdminController::class, 'trackChunkCancel']);
    Route::post('/media/{mediaId}/tracks', [AdminController::class, 'trackStore']);
    Route::post('/media/{mediaId}/scan-disk', [AdminController::class, 'mediaScanDisk'])->middleware('throttle:user-writes');
    Route::post('/tracks/bulk-delete', [AdminController::class, 'trackBulkDestroy']);
    Route::put('/tracks/{trackId}', [AdminController::class, 'trackUpdate']);
    Route::post('/tracks/{trackId}/subtitles', [AdminController::class, 'trackSubtitleStore']);
    Route::post('/media/{mediaId}/subtitles', [AdminController::class, 'seriesSubtitleStore']);
    Route::delete('/subtitles/{subtitleId}', [AdminController::class, 'trackSubtitleDestroy']);
    Route::post('/tracks/{trackId}/cancel-analysis', [AdminController::class, 'trackCancelAnalysis']);
    Route::delete('/tracks/{trackId}', [AdminController::class, 'trackDestroy']);
    Route::get('/tracks/active-probes', [AdminController::class, 'activeProbes']);

    Route::get('/users', [AdminController::class, 'usersIndex']);
    Route::put('/users/{id}', [AdminController::class, 'userUpdate']);
    Route::post('/users/{id}/ban', [AdminController::class, 'userBan']);
    Route::post('/users/{id}/unban', [AdminController::class, 'userUnban']);
    Route::delete('/users/{id}', [AdminController::class, 'userDestroy']);
    Route::get('/users/{id}/vip', [AdminVipController::class, 'userVipDetail']);
    Route::post('/users/{id}/vip/assign', [AdminVipController::class, 'assignUserVip']);
    Route::post('/users/{id}/vip/extend', [AdminVipController::class, 'extendUserVip']);
    Route::put('/users/{id}/vip/overrides', [AdminVipController::class, 'updateUserOverrides']);
    Route::post('/users/{id}/vip/installment/pay', [AdminVipController::class, 'payUserInstallment']);
    Route::put('/users/{id}/vip/installment', [AdminVipController::class, 'updateUserInstallment']);
    Route::put('/users/{id}/vip/installments/{installmentId}', [AdminVipController::class, 'updateUserInstallmentRow']);

    Route::get('/vip-plans', [AdminVipController::class, 'plansIndex']);
    Route::post('/vip-plans', [AdminVipController::class, 'planStore']);
    Route::put('/vip-plans/{id}', [AdminVipController::class, 'planUpdate']);
    Route::post('/vip-plans/{id}/toggle', [AdminVipController::class, 'planToggleActive']);
    Route::delete('/vip-plans/{id}', [AdminVipController::class, 'planDestroy']);
    Route::get('/vip/codecs', [AdminVipController::class, 'codecsList']);
    Route::get('/vip/overview', [AdminVipController::class, 'overview']);
    Route::get('/vip/history', [AdminVipController::class, 'historyIndex']);
    Route::get('/vip/access-logs', [AdminVipController::class, 'accessLogsIndex']);
    Route::get('/vip/installments', [AdminVipController::class, 'installmentsIndex']);

    Route::get('/requests', [AdminController::class, 'requestsIndex']);
    Route::get('/requests/{uuid}', [AdminController::class, 'requestShow']);
    Route::put('/requests/{uuid}', [AdminController::class, 'requestUpdate']);
    Route::post('/requests/{uuid}/reply', [AdminController::class, 'requestReply']);
    Route::delete('/requests/{uuid}', [AdminController::class, 'requestDestroy']);

    Route::get('/audio-requests', [AudioRequestController::class, 'adminIndex']);
    Route::get('/audio-requests/new-count', [AudioRequestController::class, 'adminNewCount']);
    Route::post('/audio-requests/bulk-status', [AudioRequestController::class, 'adminBulkStatus']);
    Route::put('/audio-requests/{id}', [AudioRequestController::class, 'adminUpdate']);
    Route::post('/audio-requests/{id}/fulfill', [AudioRequestController::class, 'adminFulfill']);
    Route::delete('/audio-requests/{id}', [AudioRequestController::class, 'adminDestroy']);

    Route::get('/jobs', [AdminController::class, 'jobsIndex']);
    Route::post('/jobs/{id}/retry', [AdminController::class, 'jobRetry'])->middleware('throttle:user-writes');
    Route::post('/tracks/{trackId}/retry-analysis', [AdminController::class, 'retryTrackAnalysis'])->middleware('throttle:user-writes');
    Route::get('/storage-audit', [AdminController::class, 'storageAudit']);
    Route::post('/storage-audit', [AdminController::class, 'startStorageAudit'])->middleware('throttle:user-writes');
    Route::post('/jobs/{id}/stop', [AdminController::class, 'jobStop']);
    Route::delete('/jobs/{id}', [AdminController::class, 'jobDestroy']);
    Route::post('/imdb/fetch', [AdminController::class, 'fetchImdb']);
    Route::post('/imdb/refresh-ratings', [AdminController::class, 'refreshImdbRatings']);
    Route::get('/imdb/refresh-status', [AdminController::class, 'refreshImdbRatingsStatus']);

    Route::get('/storage-transfers', [StorageTransferController::class, 'index']);
    Route::post('/storage-transfers', [StorageTransferController::class, 'store'])->middleware('throttle:user-writes');
    Route::get('/storage-transfers/{transfer}/files', [StorageTransferController::class, 'files'])->whereNumber('transfer');
    Route::post('/storage-transfers/{transfer}/retry', [StorageTransferController::class, 'retry'])->whereNumber('transfer')->middleware('throttle:user-writes');

    Route::get('/storage-servers', [AdminController::class, 'storageServersIndex']);
    Route::post('/storage-servers', [AdminController::class, 'storageServerStore']);
    Route::put('/storage-servers/{id}', [AdminController::class, 'storageServerUpdate']);
    Route::delete('/storage-servers/{id}', [AdminController::class, 'storageServerDestroy']);
    Route::post('/storage-servers/{id}/test', [AdminController::class, 'storageServerTest']);
    Route::post('/storage-servers/{id}/cors', [AdminController::class, 'storageServerConfigureCors']);

    Route::get('/system/status', [AdminController::class, 'systemStatus']);
    Route::post('/system/install-ffprobe', [AdminController::class, 'systemInstallFfprobe']);
    Route::get('/system/export', [AdminController::class, 'systemExport']);
    Route::post('/system/import', [AdminController::class, 'systemImport']);
    Route::put('/system/site-settings', [AdminController::class, 'updateSiteSettings']);

    Route::get('/audio-sources', [AdminController::class, 'audioSourcesIndex']);
    Route::post('/audio-sources', [AdminController::class, 'audioSourceStore']);
    Route::put('/audio-sources/{id}', [AdminController::class, 'audioSourceUpdate']);
    Route::delete('/audio-sources/{id}', [AdminController::class, 'audioSourceDestroy']);

    Route::get('/fps-profiles', [AdminController::class, 'fpsProfilesIndex']);
    Route::post('/fps-profiles', [AdminController::class, 'fpsProfileStore']);
    Route::put('/fps-profiles/{id}', [AdminController::class, 'fpsProfileUpdate']);
    Route::delete('/fps-profiles/{id}', [AdminController::class, 'fpsProfileDestroy']);

    Route::get('/audio-editions', [AdminController::class, 'audioEditionsIndex']);
    Route::post('/audio-editions', [AdminController::class, 'audioEditionStore']);
    Route::put('/audio-editions/{id}', [AdminController::class, 'audioEditionUpdate']);
    Route::delete('/audio-editions/{id}', [AdminController::class, 'audioEditionDestroy']);

    Route::get('/audio-codecs', [AdminController::class, 'audioCodecsIndex']);
    Route::post('/audio-codecs', [AdminController::class, 'audioCodecStore']);
    Route::put('/audio-codecs/{id}', [AdminController::class, 'audioCodecUpdate']);
    Route::delete('/audio-codecs/{id}', [AdminController::class, 'audioCodecDestroy']);
});
