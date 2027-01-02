<?php

use App\Http\Controllers\Api\Admin\AdminAuditLogController;
use App\Http\Controllers\Api\Admin\AdminBulkMailController;
use App\Http\Controllers\Api\Admin\AdminBulkRenameController;
use App\Http\Controllers\Api\Admin\AdminContactMessageController;
use App\Http\Controllers\Api\Admin\AdminInvitationController;
use App\Http\Controllers\Api\Admin\AdminKnowledgeBaseController;
use App\Http\Controllers\Api\Admin\AdminNoticeController;
use App\Http\Controllers\Api\Admin\AdminRbacController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminVipController;
use App\Http\Controllers\Api\AudioRequestController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CommentController;
use App\Http\Controllers\Api\ContactMessageController;
use App\Http\Controllers\Api\ConverterController;
use App\Http\Controllers\Api\DownloadListController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\GatewayAdminController;
use App\Http\Controllers\Api\GatewayCallbackController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\KnowledgeBaseController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StatisticsController;
use App\Http\Controllers\Api\SubtitleConverterController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\TorrentController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\UserListController;
use Illuminate\Support\Facades\Route;

// Public & User SPA Endpoints
Route::get('/media', [MediaController::class, 'index']);
Route::get('/media/genres', [MediaController::class, 'genres']);
Route::get('/media/track-filters', [MediaController::class, 'trackFilters']);
Route::get('/statistics', [StatisticsController::class, 'index']);
Route::get('/media/{slugOrId}', [MediaController::class, 'show']);
Route::get('/actors/{name}', [MediaController::class, 'actorProfile']);
Route::get('/downloads/recent', [MediaController::class, 'recentDownloads']);
Route::post('/tracks/{trackId}/download', [MediaController::class, 'downloadTrack']);
Route::get('/tracks/{trackId}/stream', [MediaController::class, 'streamTrack'])->name('tracks.stream');
Route::get('/subtitles/{subtitleId}/stream', [MediaController::class, 'streamSubtitle']);
Route::get('/media/{mediaId}/seasons/{season}/zip', [MediaController::class, 'streamSeasonZip'])->whereNumber(['mediaId', 'season'])->name('media.seasons.zip.stream');
Route::post('/media/{mediaId}/seasons/{season}/zip', [MediaController::class, 'downloadSeasonZip'])->whereNumber(['mediaId', 'season'])->middleware('throttle:user-writes');

Route::get('/favorites', [FavoriteController::class, 'index']);
Route::post('/favorites/{mediaId}/toggle', [FavoriteController::class, 'toggle']);
Route::post('/media/{mediaId}/like', [MediaController::class, 'toggleLike'])
    ->whereNumber('mediaId')
    ->middleware('throttle:user-writes');

Route::get('/lists', [UserListController::class, 'index']);
Route::post('/lists', [UserListController::class, 'store'])->middleware('throttle:user-writes');
Route::get('/lists/{id}', [UserListController::class, 'show'])->whereNumber('id');
Route::put('/lists/{id}', [UserListController::class, 'update'])->whereNumber('id')->middleware('throttle:user-writes');
Route::delete('/lists/{id}', [UserListController::class, 'destroy'])->whereNumber('id')->middleware('throttle:user-writes');
Route::post('/lists/{id}/items', [UserListController::class, 'addItem'])->whereNumber('id')->middleware('throttle:user-writes');
Route::delete('/lists/{id}/items/{mediaId}', [UserListController::class, 'removeItem'])->whereNumber(['id', 'mediaId'])->middleware('throttle:user-writes');
Route::put('/media/{mediaId}/lists', [UserListController::class, 'syncMediaLists'])->whereNumber('mediaId')->middleware('throttle:user-writes');

Route::get('/download-list', [DownloadListController::class, 'index']);
Route::post('/download-list/items', [DownloadListController::class, 'store'])->middleware('throttle:user-writes');
Route::delete('/download-list/items/{id}', [DownloadListController::class, 'destroy'])->whereNumber('id')->middleware('throttle:user-writes');
Route::delete('/download-list', [DownloadListController::class, 'clear'])->middleware('throttle:user-writes');
Route::post('/download-list/checkout', [DownloadListController::class, 'checkout'])->middleware('throttle:user-writes');
Route::get('/download-list/stream/{userId}/{token}', [DownloadListController::class, 'streamLocal'])
    ->whereNumber('userId')
    ->middleware('signed:relative')
    ->name('download-list.stream');

Route::get('/comments/recent', [CommentController::class, 'recent']);
Route::get('/media/{mediaId}/comments', [CommentController::class, 'index']);
Route::post('/media/{mediaId}/comments', [CommentController::class, 'store'])->middleware('throttle:user-writes');
Route::post('/comments/{commentId}/pin', [CommentController::class, 'togglePin']);
Route::put('/comments/{commentId}', [CommentController::class, 'update'])->middleware('throttle:user-writes');
Route::delete('/comments/{commentId}', [CommentController::class, 'destroy']);

Route::get('/converter', [ConverterController::class, 'index']);
Route::post('/converter/session', [ConverterController::class, 'createSession'])->middleware('throttle:user-writes');
Route::get('/converter/session/{uuid}', [ConverterController::class, 'showSession']);
Route::get('/converter/session/{uuid}/preview', [ConverterController::class, 'previewSession']);
Route::post('/converter', [ConverterController::class, 'store'])->middleware('throttle:user-writes');
Route::delete('/converter/failed', [ConverterController::class, 'clearFailed'])->middleware('throttle:user-writes');
Route::delete('/converter/{uuidOrId}', [ConverterController::class, 'destroyFailed'])->middleware('throttle:user-writes');
Route::get('/converter/{uuidOrId}', [ConverterController::class, 'show']);
Route::get('/converter/{uuidOrId}/download', [ConverterController::class, 'download']);

Route::get('/subtitle-converter', [SubtitleConverterController::class, 'index']);
Route::post('/subtitle-converter/session', [SubtitleConverterController::class, 'createSession'])->middleware('throttle:user-writes');
Route::get('/subtitle-converter/session/{uuid}', [SubtitleConverterController::class, 'showSession']);
Route::post('/subtitle-converter', [SubtitleConverterController::class, 'store'])->middleware('throttle:user-writes');
Route::post('/subtitle-converter/{uuidOrId}/cancel', [SubtitleConverterController::class, 'cancel'])->middleware('throttle:user-writes');
Route::delete('/subtitle-converter/failed', [SubtitleConverterController::class, 'clearFailed'])->middleware('throttle:user-writes');
Route::delete('/subtitle-converter/{uuidOrId}', [SubtitleConverterController::class, 'destroyFailed'])->middleware('throttle:user-writes');
Route::get('/subtitle-converter/{uuidOrId}/download', [SubtitleConverterController::class, 'download']);

Route::get('/torrents/search', [TorrentController::class, 'search']);
Route::post('/torrents/request', [TorrentController::class, 'requestDownload'])->middleware('throttle:user-writes');
Route::get('/torrents/active-count', [TorrentController::class, 'activeCount']);
Route::get('/torrents/my', [TorrentController::class, 'myTorrents']);
Route::post('/torrents/{uuid}/download', [TorrentController::class, 'downloadUrl'])->middleware('throttle:user-writes');
Route::get('/torrents/{uuid}/audio-preview', [TorrentController::class, 'audioPreview']);
Route::delete('/torrents/{uuid}', [TorrentController::class, 'destroy'])->middleware('throttle:user-writes');

Route::get('/support', [SupportController::class, 'index']);
Route::get('/support/unread-count', [SupportController::class, 'unreadCount']);
Route::get('/support/tracks/{trackId}', [SupportController::class, 'trackContext'])->whereNumber('trackId');
Route::get('/support/messages/{messageId}/attachment', [SupportController::class, 'downloadAttachment']);
Route::post('/support', [SupportController::class, 'store'])->middleware('throttle:user-writes');
Route::get('/support/{uuid}', [SupportController::class, 'show']);
Route::post('/support/{uuid}/reply', [SupportController::class, 'reply'])->middleware('throttle:user-writes');
Route::post('/support/{uuid}/close', [SupportController::class, 'close']);

// Knowledge Base (Bilgi Bankası)
Route::get('/knowledge-base', [KnowledgeBaseController::class, 'index']);
Route::get('/knowledge-base/attachments/{attachment}/download', [KnowledgeBaseController::class, 'downloadAttachment'])->whereNumber('attachment');
Route::get('/knowledge-base/{slug}', [KnowledgeBaseController::class, 'show']);
Route::post('/knowledge-base/{slug}/helpful', [KnowledgeBaseController::class, 'helpful'])->middleware('throttle:user-writes');

Route::get('/audio-requests', [AudioRequestController::class, 'index']);
Route::get('/audio-requests/check', [AudioRequestController::class, 'check']);
Route::post('/audio-requests', [AudioRequestController::class, 'store'])->middleware('throttle:user-writes');

Route::get('/profile', [SettingsController::class, 'profile']);
Route::get('/profile/history', [SettingsController::class, 'history']);
Route::put('/profile', [SettingsController::class, 'updateProfile']);
Route::post('/profile/email-change/resend', [SettingsController::class, 'resendEmailChange'])->middleware('throttle:user-writes');
Route::get('/profile/email-change/confirm/{id}/{token}', [SettingsController::class, 'confirmEmailChange'])
    ->middleware(['signed', 'throttle:auth-lookup'])
    ->name('profile.email-change.confirm');
Route::post('/profile/avatar', [SettingsController::class, 'updateAvatar']);
Route::put('/profile/password', [SettingsController::class, 'updatePassword']);
Route::put('/profile/preferences', [SettingsController::class, 'updatePreferences']);
Route::get('/profile/two-factor', [TwoFactorController::class, 'status']);
Route::post('/profile/two-factor/setup', [TwoFactorController::class, 'setup'])->middleware('throttle:user-writes');
Route::post('/profile/two-factor/resend', [TwoFactorController::class, 'resendSetupCode'])->middleware('throttle:auth-password-reset');
Route::post('/profile/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:auth-login');
Route::post('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->middleware('throttle:auth-login');
Route::post('/profile/two-factor/recovery-codes/regenerate', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:user-writes');
Route::post('/profile/two-factor/disable-code', [TwoFactorController::class, 'sendDisableCode'])->middleware('throttle:auth-password-reset');
Route::delete('/profile/two-factor', [TwoFactorController::class, 'destroy'])->middleware('throttle:user-writes');
Route::get('/vip-plans', [SettingsController::class, 'vipPlans']);
Route::get('/settings/site', [SettingsController::class, 'siteSettings']);
Route::post('/contact', [ContactMessageController::class, 'store'])->middleware('throttle:auth-register');

// Site Notices (XenForo-style)
Route::get('/notices/active', [NoticeController::class, 'active']);
Route::post('/notices/{id}/view', [NoticeController::class, 'recordView'])->whereNumber('id')->middleware('throttle:user-writes');
Route::post('/notices/{id}/dismiss', [NoticeController::class, 'dismiss'])->whereNumber('id')->middleware('throttle:user-writes');

Route::get('/notifications', [NotificationController::class, 'index']);
Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->middleware('throttle:user-writes');
Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->whereUuid('id')->middleware('throttle:user-writes');
Route::delete('/notifications', [NotificationController::class, 'destroyAll'])->middleware('throttle:user-writes');
Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->whereUuid('id')->middleware('throttle:user-writes');

// User Invitations
Route::get('/invitations', [InvitationController::class, 'index']);
Route::post('/invitations', [InvitationController::class, 'store'])->middleware('throttle:user-writes');
Route::post('/invitations/{id}/revoke', [InvitationController::class, 'revoke'])->whereNumber('id')->middleware('throttle:user-writes');

// Auth Endpoints
Route::get('/auth/registration-policy', [AuthController::class, 'registrationPolicy'])->middleware('throttle:auth-lookup');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
Route::post('/auth/two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])->middleware('throttle:auth-login');
Route::post('/auth/two-factor-challenge/resend', [AuthController::class, 'resendTwoFactorChallenge'])->middleware('throttle:auth-password-reset');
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

// Go Gateway S2S & Callback Endpoints (CSRF-exempt; HMAC-verified except /register)
Route::prefix('gateway/v1')->group(function () {
    Route::post('/register', [GatewayCallbackController::class, 'register']);

    Route::middleware('gateway.signature')->group(function () {
        Route::post('/heartbeat', [GatewayCallbackController::class, 'heartbeat']);
        Route::post('/telemetry', [GatewayCallbackController::class, 'telemetry']);
        Route::post('/callbacks/analysis', [GatewayCallbackController::class, 'analysisCallback']);
        Route::post('/callbacks/convert', [GatewayCallbackController::class, 'convertCallback']);
        Route::post('/callbacks/upload', [GatewayCallbackController::class, 'uploadCallback']);
        Route::post('/callbacks/transfer', [GatewayCallbackController::class, 'transferCallback']);
        Route::post('/callbacks/torrent', [GatewayCallbackController::class, 'torrentCallback']);
    });
});

// Admin Panel API Endpoints (Admin Only + Fine-Grained RBAC)
Route::prefix('admin')->middleware('admin')->group(function () {
    Route::get('/dashboard', [AdminController::class, 'dashboard'])->middleware('permission:dashboard.view');
    Route::get('/media', [AdminController::class, 'mediaIndex'])->middleware('permission:media.view');
    Route::get('/media/filter-options', [AdminController::class, 'mediaFilterOptions'])->middleware('permission:media.view');
    Route::get('/media/{id}', [AdminController::class, 'mediaShow'])->whereNumber('id')->middleware('permission:media.view');
    Route::post('/media/readiness', [AdminController::class, 'mediaReadiness'])->middleware('permission:media.view');
    Route::post('/media/upload-poster', [AdminController::class, 'mediaUploadPoster'])->middleware('permission:media.create|media.edit');
    Route::post('/media/reorder', [AdminController::class, 'mediaReorder'])->middleware('permission:media.edit');
    Route::post('/media', [AdminController::class, 'mediaStore'])->middleware('permission:media.create');
    Route::put('/media/{id}', [AdminController::class, 'mediaUpdate'])->middleware('permission:media.edit');
    Route::post('/media/{id}/bump', [AdminController::class, 'mediaBump'])->middleware('permission:media.bump');
    Route::post('/media/bulk-delete', [AdminController::class, 'mediaBulkDestroy'])->middleware('permission:media.delete');
    Route::delete('/media/{id}', [AdminController::class, 'mediaDestroy'])->middleware('permission:media.delete');
    Route::post('/media/{mediaId}/tracks/presign', [AdminController::class, 'trackPresign'])->middleware('permission:media.tracks.manage');
    Route::post('/media/{mediaId}/tracks/complete', [AdminController::class, 'trackComplete'])->middleware('permission:media.tracks.manage');
    Route::post('/media/{mediaId}/tracks/chunk', [AdminController::class, 'trackChunkUpload'])->middleware('permission:media.tracks.manage');
    Route::post('/media/{mediaId}/tracks/chunk/finish', [AdminController::class, 'trackChunkFinish'])->middleware('permission:media.tracks.manage');
    Route::delete('/media/{mediaId}/tracks/chunk/{uploadId}', [AdminController::class, 'trackChunkCancel'])->middleware('permission:media.tracks.manage');
    Route::post('/media/{mediaId}/tracks', [AdminController::class, 'trackStore'])->middleware('permission:media.tracks.manage');
    Route::post('/media/{mediaId}/scan-disk', [AdminController::class, 'mediaScanDisk'])->middleware(['throttle:user-writes', 'permission:media.scan_disk']);
    Route::post('/tracks/bulk-delete', [AdminController::class, 'trackBulkDestroy'])->middleware('permission:media.tracks.manage');
    Route::post('/tracks/bulk-convert-options', [AdminController::class, 'trackBulkConvertOptions'])->middleware('permission:media.tracks.manage');
    Route::post('/tracks/bulk-convert', [AdminController::class, 'trackBulkConvertStore'])->middleware('permission:media.tracks.manage');
    Route::put('/tracks/{trackId}', [AdminController::class, 'trackUpdate'])->middleware('permission:media.tracks.manage');
    Route::get('/tracks/{trackId}/convert-options', [AdminController::class, 'trackConvertOptions'])->whereNumber('trackId')->middleware('permission:media.tracks.manage');
    Route::post('/tracks/{trackId}/convert', [AdminController::class, 'trackConvertStore'])->whereNumber('trackId')->middleware('permission:media.tracks.manage');
    Route::get('/convert-jobs/{uuid}', [AdminController::class, 'trackConvertJobShow'])->whereUuid('uuid')->middleware('permission:media.tracks.manage');
    Route::post('/convert-jobs/{uuid}/cancel', [AdminController::class, 'trackConvertJobCancel'])->whereUuid('uuid')->middleware('permission:media.tracks.manage|jobs.stop');
    Route::post('/tracks/{trackId}/subtitles', [AdminController::class, 'trackSubtitleStore'])->middleware('permission:media.subtitles.manage');
    Route::post('/media/{mediaId}/subtitles', [AdminController::class, 'seriesSubtitleStore'])->middleware('permission:media.subtitles.manage');
    Route::delete('/subtitles/{subtitleId}', [AdminController::class, 'trackSubtitleDestroy'])->middleware('permission:media.subtitles.manage');
    Route::post('/tracks/{trackId}/cancel-analysis', [AdminController::class, 'trackCancelAnalysis'])->middleware('permission:media.tracks.manage|jobs.stop');
    Route::delete('/tracks/{trackId}', [AdminController::class, 'trackDestroy'])->middleware('permission:media.tracks.manage');
    Route::get('/tracks/active-probes', [AdminController::class, 'activeProbes'])->middleware('permission:media.view|jobs.view');

    Route::get('/users', [AdminController::class, 'usersIndex'])->middleware('permission:users.view|rbac.admins.create');
    Route::post('/users', [AdminController::class, 'userStore'])->middleware('permission:users.edit');
    Route::get('/users/force-password-reset/stats', [AdminController::class, 'forcePasswordResetStats'])->middleware('permission:users.edit|settings.system_tools');
    Route::post('/users/force-password-reset', [AdminController::class, 'forcePasswordResetAll'])->middleware(['throttle:user-writes', 'permission:users.edit|settings.system_tools']);
    Route::get('/users/{id}', [AdminController::class, 'userShow'])->whereNumber('id')->middleware('permission:users.view|rbac.admins.create');
    Route::get('/users/{id}/downloads', [AdminController::class, 'userDownloads'])->whereNumber('id')->middleware('permission:users.view|rbac.admins.create');
    Route::get('/downloads', [AdminController::class, 'downloadsIndex'])->middleware('permission:users.view|gateways.traffic.view');
    Route::get('/torrents', [TorrentController::class, 'adminIndex'])->middleware('permission:users.view|gateways.traffic.view');
    Route::post('/torrents/{uuid}/cancel', [TorrentController::class, 'adminCancel'])->middleware('permission:users.view|gateways.traffic.view');
    Route::delete('/torrents/{uuid}', [TorrentController::class, 'adminDestroy'])->middleware('permission:users.view|gateways.traffic.view');
    Route::get('/users/{id}/audit-logs', [AdminAuditLogController::class, 'userLogs'])->whereNumber('id')->middleware('permission:users.view|audit_logs.view');
    Route::put('/users/{id}', [AdminController::class, 'userUpdate'])->middleware('permission:users.edit');
    Route::post('/users/{id}/ban', [AdminController::class, 'userBan'])->middleware('permission:users.ban');
    Route::post('/users/{id}/unban', [AdminController::class, 'userUnban'])->middleware('permission:users.ban');
    Route::post('/users/{id}/reset-two-factor', [AdminController::class, 'resetUserTwoFactor'])->whereNumber('id')->middleware('permission:users.edit');
    Route::delete('/users/{id}', [AdminController::class, 'userDestroy'])->middleware('permission:users.delete');
    Route::get('/users/{id}/vip', [AdminVipController::class, 'userVipDetail'])->middleware('permission:vip.view|users.view');
    Route::post('/users/{id}/vip/assign', [AdminVipController::class, 'assignUserVip'])->middleware('permission:vip.users.assign');
    Route::post('/users/{id}/vip/extend', [AdminVipController::class, 'extendUserVip'])->middleware('permission:vip.users.assign');
    Route::post('/users/{id}/vip/reset-quotas', [AdminVipController::class, 'resetUserQuotas'])->middleware('permission:vip.users.assign|vip.users.overrides');
    Route::put('/users/{id}/vip/overrides', [AdminVipController::class, 'updateUserOverrides'])->middleware('permission:vip.users.overrides');
    Route::post('/users/{id}/vip/installment/pay', [AdminVipController::class, 'payUserInstallment'])->middleware('permission:vip.installments.manage');
    Route::put('/users/{id}/vip/installment', [AdminVipController::class, 'updateUserInstallment'])->middleware('permission:vip.installments.manage');
    Route::put('/users/{id}/vip/installments/{installmentId}', [AdminVipController::class, 'updateUserInstallmentRow'])->middleware('permission:vip.installments.manage');

    Route::get('/vip-plans', [AdminVipController::class, 'plansIndex'])->middleware('permission:vip.view');
    Route::get('/vip-plans/{id}/users', [AdminVipController::class, 'planUsers'])->middleware('permission:vip.view');
    Route::post('/vip-plans', [AdminVipController::class, 'planStore'])->middleware('permission:vip.plans.manage');
    Route::put('/vip-plans/{id}', [AdminVipController::class, 'planUpdate'])->middleware('permission:vip.plans.manage');
    Route::post('/vip-plans/{id}/toggle', [AdminVipController::class, 'planToggleActive'])->middleware('permission:vip.plans.manage');
    Route::delete('/vip-plans/{id}', [AdminVipController::class, 'planDestroy'])->middleware('permission:vip.plans.manage');
    Route::get('/vip/codecs', [AdminVipController::class, 'codecsList'])->middleware('permission:vip.view');
    Route::get('/vip/overview', [AdminVipController::class, 'overview'])->middleware('permission:vip.view');
    Route::get('/vip/history', [AdminVipController::class, 'historyIndex'])->middleware('permission:vip.logs.view');
    Route::get('/vip/access-logs', [AdminVipController::class, 'accessLogsIndex'])->middleware('permission:vip.logs.view');
    Route::get('/vip/installments', [AdminVipController::class, 'installmentsIndex'])->middleware('permission:vip.view|vip.installments.manage');

    Route::get('/requests', [AdminController::class, 'requestsIndex'])->middleware('permission:support.view');
    Route::get('/requests/{uuid}', [AdminController::class, 'requestShow'])->middleware('permission:support.view');
    Route::post('/requests/{uuid}/unread', [AdminController::class, 'requestMarkUnread'])->middleware('permission:support.view');
    Route::put('/requests/{uuid}', [AdminController::class, 'requestUpdate'])->middleware('permission:support.edit');
    Route::post('/requests/{uuid}/reply', [AdminController::class, 'requestReply'])->middleware('permission:support.reply');
    Route::delete('/requests/{uuid}', [AdminController::class, 'requestDestroy'])->middleware('permission:support.delete');

    // Contact Messages (Ziyaretçi İletişim Formu)
    Route::get('/contact-messages', [AdminContactMessageController::class, 'index'])->middleware('permission:contact_messages.view');
    Route::get('/contact-messages/unread-count', [AdminContactMessageController::class, 'unreadCount'])->middleware('permission:contact_messages.view');
    Route::get('/contact-messages/{id}', [AdminContactMessageController::class, 'show'])->whereNumber('id')->middleware('permission:contact_messages.view');
    Route::put('/contact-messages/{id}', [AdminContactMessageController::class, 'update'])->whereNumber('id')->middleware('permission:contact_messages.manage');
    Route::delete('/contact-messages/{id}', [AdminContactMessageController::class, 'destroy'])->whereNumber('id')->middleware('permission:contact_messages.delete');

    // Knowledge Base (Bilgi Bankası) Management
    Route::get('/knowledge-base', [AdminKnowledgeBaseController::class, 'index'])->middleware('permission:knowledge_base.view');
    Route::get('/knowledge-base/articles/{article}', [AdminKnowledgeBaseController::class, 'showArticle'])->whereNumber('article')->middleware('permission:knowledge_base.view');
    Route::post('/knowledge-base/articles', [AdminKnowledgeBaseController::class, 'storeArticle'])->middleware('permission:knowledge_base.create');
    Route::put('/knowledge-base/articles/{article}', [AdminKnowledgeBaseController::class, 'updateArticle'])->whereNumber('article')->middleware('permission:knowledge_base.edit');
    Route::delete('/knowledge-base/articles/{article}', [AdminKnowledgeBaseController::class, 'destroyArticle'])->whereNumber('article')->middleware('permission:knowledge_base.delete');
    Route::post('/knowledge-base/media', [AdminKnowledgeBaseController::class, 'uploadMedia'])->middleware('permission:knowledge_base.create|knowledge_base.edit');
    Route::post('/knowledge-base/articles/{article}/attachments', [AdminKnowledgeBaseController::class, 'uploadAttachment'])->whereNumber('article')->middleware('permission:knowledge_base.create|knowledge_base.edit');
    Route::delete('/knowledge-base/attachments/{attachment}', [AdminKnowledgeBaseController::class, 'destroyAttachment'])->whereNumber('attachment')->middleware('permission:knowledge_base.delete');
    Route::post('/knowledge-base/categories', [AdminKnowledgeBaseController::class, 'storeCategory'])->middleware('permission:knowledge_base.create');
    Route::put('/knowledge-base/categories/{category}', [AdminKnowledgeBaseController::class, 'updateCategory'])->whereNumber('category')->middleware('permission:knowledge_base.edit');
    Route::delete('/knowledge-base/categories/{category}', [AdminKnowledgeBaseController::class, 'destroyCategory'])->whereNumber('category')->middleware('permission:knowledge_base.delete');

    Route::get('/audio-requests', [AudioRequestController::class, 'adminIndex'])->middleware('permission:audio_requests.view');
    Route::get('/audio-requests/new-count', [AudioRequestController::class, 'adminNewCount'])->middleware('permission:audio_requests.view');
    Route::post('/audio-requests/bulk-status', [AudioRequestController::class, 'adminBulkStatus'])->middleware('permission:audio_requests.approve');
    Route::put('/audio-requests/{id}', [AudioRequestController::class, 'adminUpdate'])->middleware('permission:audio_requests.edit');
    Route::post('/audio-requests/{id}/fulfill', [AudioRequestController::class, 'adminFulfill'])->middleware('permission:audio_requests.approve');
    Route::delete('/audio-requests/{id}', [AudioRequestController::class, 'adminDestroy'])->middleware('permission:audio_requests.delete');

    Route::get('/jobs', [AdminController::class, 'jobsIndex'])->middleware('permission:jobs.view');
    Route::get('/analysis-queue', [AdminController::class, 'analysisQueueIndex'])->middleware('permission:jobs.view');
    Route::post('/jobs/{id}/retry', [AdminController::class, 'jobRetry'])->middleware(['throttle:user-writes', 'permission:jobs.retry']);
    Route::post('/tracks/{trackId}/retry-analysis', [AdminController::class, 'retryTrackAnalysis'])->middleware(['throttle:user-writes', 'permission:jobs.retry|media.tracks.manage']);
    Route::post('/tracks/bulk-retry-analysis', [AdminController::class, 'bulkRetryTrackAnalysis'])->middleware(['throttle:user-writes', 'permission:jobs.retry|media.tracks.manage']);
    Route::get('/tracks/extension-stats', [AdminController::class, 'trackExtensionStats'])->middleware('permission:jobs.view');
    Route::post('/tracks/reanalyze-by-extension', [AdminController::class, 'reanalyzeTracksByExtension'])->middleware(['throttle:user-writes', 'permission:jobs.retry|media.tracks.manage']);
    Route::post('/tracks/bulk-cancel-analysis', [AdminController::class, 'bulkCancelTrackAnalysis'])->middleware(['throttle:user-writes', 'permission:media.tracks.manage|jobs.stop']);
    Route::post('/tracks/bulk-dismiss-analysis', [AdminController::class, 'bulkDismissTrackAnalysis'])->middleware(['throttle:user-writes', 'permission:jobs.retry|media.tracks.manage']);
    Route::get('/storage-audit', [AdminController::class, 'storageAudit'])->middleware('permission:jobs.storage_audit');
    Route::post('/storage-audit', [AdminController::class, 'startStorageAudit'])->middleware(['throttle:user-writes', 'permission:jobs.storage_audit']);
    Route::post('/jobs/{id}/stop', [AdminController::class, 'jobStop'])->middleware('permission:jobs.stop');
    Route::post('/jobs/bulk-delete', [AdminController::class, 'jobsBulkDestroy'])->middleware('permission:jobs.delete');
    Route::delete('/jobs/{id}', [AdminController::class, 'jobDestroy'])->middleware('permission:jobs.delete');
    Route::post('/subtitle-jobs/bulk-delete', [AdminController::class, 'subtitleJobsBulkDestroy'])->middleware('permission:jobs.delete');
    Route::delete('/subtitle-jobs/{id}', [AdminController::class, 'subtitleJobDestroy'])->middleware('permission:jobs.delete');
    Route::post('/imdb/fetch', [AdminController::class, 'fetchImdb'])->middleware('permission:media.imdb.sync');
    Route::post('/imdb/refresh-ratings', [AdminController::class, 'refreshImdbRatings'])->middleware('permission:media.imdb.sync');
    Route::get('/imdb/refresh-status', [AdminController::class, 'refreshImdbRatingsStatus'])->middleware('permission:media.imdb.sync');

    Route::get('/system/status', [AdminController::class, 'systemStatus'])->middleware('permission:settings.view');
    Route::post('/system/test-resend', [AdminController::class, 'testResend'])->middleware(['throttle:user-writes', 'permission:settings.view|settings.edit|settings.system_tools']);
    Route::get('/system/two-factor-meta', [AdminController::class, 'twoFactorMeta'])->middleware('permission:settings.view|settings.edit');
    Route::post('/system/install-ffprobe', [AdminController::class, 'systemInstallFfprobe'])->middleware('permission:settings.system_tools');
    Route::post('/system/install-subtitle-tools', [AdminController::class, 'systemInstallSubtitleTools'])->middleware('permission:settings.system_tools');
    Route::get('/system/export', [AdminController::class, 'systemExport'])->middleware('permission:settings.system_tools');
    Route::post('/system/import', [AdminController::class, 'systemImport'])->middleware('permission:settings.system_tools');
    Route::post('/system/reset-media', [AdminController::class, 'systemResetMedia'])->middleware(['throttle:user-writes', 'permission:settings.system_tools']);
    Route::put('/system/site-settings', [AdminController::class, 'updateSiteSettings'])->middleware('permission:settings.edit');
    Route::post('/system/site-logo', [AdminController::class, 'uploadSiteLogo'])->middleware('permission:settings.edit');
    Route::delete('/system/site-logo', [AdminController::class, 'resetSiteLogo'])->middleware('permission:settings.edit');
    Route::post('/system/site-favicon', [AdminController::class, 'uploadSiteFavicon'])->middleware('permission:settings.edit');
    Route::delete('/system/site-favicon', [AdminController::class, 'resetSiteFavicon'])->middleware('permission:settings.edit');

    Route::get('/audio-sources', [AdminController::class, 'audioSourcesIndex'])->middleware('permission:sources.view');
    Route::post('/audio-sources', [AdminController::class, 'audioSourceStore'])->middleware('permission:sources.create');
    Route::put('/audio-sources/{id}', [AdminController::class, 'audioSourceUpdate'])->middleware('permission:sources.edit');
    Route::delete('/audio-sources/{id}', [AdminController::class, 'audioSourceDestroy'])->middleware('permission:sources.delete');

    Route::get('/fps-profiles', [AdminController::class, 'fpsProfilesIndex'])->middleware('permission:sources.view');
    Route::post('/fps-profiles', [AdminController::class, 'fpsProfileStore'])->middleware('permission:sources.create');
    Route::put('/fps-profiles/{id}', [AdminController::class, 'fpsProfileUpdate'])->middleware('permission:sources.edit');
    Route::delete('/fps-profiles/{id}', [AdminController::class, 'fpsProfileDestroy'])->middleware('permission:sources.delete');

    Route::get('/audio-editions', [AdminController::class, 'audioEditionsIndex'])->middleware('permission:sources.view');
    Route::post('/audio-editions', [AdminController::class, 'audioEditionStore'])->middleware('permission:sources.create');
    Route::post('/audio-editions/{id}/preview-impact', [AdminController::class, 'audioEditionPreviewImpact'])->whereNumber('id')->middleware('permission:sources.edit');
    Route::put('/audio-editions/{id}', [AdminController::class, 'audioEditionUpdate'])->middleware('permission:sources.edit');
    Route::delete('/audio-editions/{id}', [AdminController::class, 'audioEditionDestroy'])->middleware('permission:sources.delete');

    Route::get('/audio-codecs', [AdminController::class, 'audioCodecsIndex'])->middleware('permission:sources.view');
    Route::post('/audio-codecs', [AdminController::class, 'audioCodecStore'])->middleware('permission:sources.create');
    Route::put('/audio-codecs/{id}', [AdminController::class, 'audioCodecUpdate'])->middleware('permission:sources.edit');
    Route::delete('/audio-codecs/{id}', [AdminController::class, 'audioCodecDestroy'])->middleware('permission:sources.delete');

    Route::get('/source-releases', [AdminController::class, 'sourceReleasesIndex'])->middleware('permission:sources.view');
    Route::post('/source-releases', [AdminController::class, 'sourceReleaseStore'])->middleware('permission:sources.create');
    Route::put('/source-releases/{id}', [AdminController::class, 'sourceReleaseUpdate'])->middleware('permission:sources.edit');
    Route::delete('/source-releases/{id}', [AdminController::class, 'sourceReleaseDestroy'])->middleware('permission:sources.delete');

    // RBAC Management
    Route::get('/rbac/catalog', [AdminRbacController::class, 'catalog'])->middleware('permission:rbac.roles.view|rbac.admins.view');
    Route::get('/rbac/roles', [AdminRbacController::class, 'roles'])->middleware('permission:rbac.roles.view|rbac.admins.view|rbac.admins.create|rbac.admins.edit');
    Route::post('/rbac/roles', [AdminRbacController::class, 'storeRole'])->middleware('permission:rbac.roles.create');
    Route::put('/rbac/roles/{id}', [AdminRbacController::class, 'updateRole'])->whereNumber('id')->middleware('permission:rbac.roles.edit');
    Route::delete('/rbac/roles/{id}', [AdminRbacController::class, 'destroyRole'])->whereNumber('id')->middleware('permission:rbac.roles.delete');

    Route::get('/rbac/admins', [AdminRbacController::class, 'admins'])->middleware('permission:rbac.admins.view');
    Route::get('/rbac/users-lookup', [AdminRbacController::class, 'usersLookup'])->middleware('permission:rbac.admins.create');
    Route::post('/rbac/admins', [AdminRbacController::class, 'storeAdmin'])->middleware('permission:rbac.admins.create');
    Route::put('/rbac/admins/{id}', [AdminRbacController::class, 'updateAdmin'])->whereNumber('id')->middleware('permission:rbac.admins.edit');
    Route::post('/rbac/admins/{id}/toggle-status', [AdminRbacController::class, 'toggleAdminStatus'])->whereNumber('id')->middleware('permission:rbac.admins.suspend');
    Route::delete('/rbac/admins/{id}', [AdminRbacController::class, 'destroyAdmin'])->whereNumber('id')->middleware('permission:rbac.admins.delete');
    Route::get('/rbac/admins/{id}/permissions', [AdminRbacController::class, 'adminPermissions'])->whereNumber('id')->middleware('permission:rbac.admins.view|rbac.admins.edit');
    Route::put('/rbac/admins/{id}/permissions', [AdminRbacController::class, 'updateAdminPermissions'])->whereNumber('id')->middleware('permission:rbac.admins.edit');

    // Go Gateway Servers & Traffic Management
    Route::get('/gateways/alerts', [GatewayAdminController::class, 'alerts'])->middleware('permission:gateways.view');
    Route::post('/gateways/alerts/{alertId}/acknowledge', [GatewayAdminController::class, 'acknowledgeAlert'])->whereNumber('alertId')->middleware('permission:gateways.manage');
    Route::post('/gateways/upload-token', [GatewayAdminController::class, 'issueUploadToken'])->middleware('permission:gateways.manage|media.tracks.manage');
    Route::post('/gateways/transfer', [GatewayAdminController::class, 'transfer'])->middleware('permission:gateways.manage');

    Route::get('/gateways', [GatewayAdminController::class, 'index'])->middleware('permission:gateways.view');
    Route::post('/gateways', [GatewayAdminController::class, 'store'])->middleware('permission:gateways.manage');
    Route::put('/gateways/{id}', [GatewayAdminController::class, 'update'])->whereNumber('id')->middleware('permission:gateways.manage');
    Route::delete('/gateways/{id}', [GatewayAdminController::class, 'destroy'])->whereNumber('id')->middleware('permission:gateways.manage');
    Route::post('/gateways/{id}/status', [GatewayAdminController::class, 'updateStatus'])->whereNumber('id')->middleware('permission:gateways.manage');
    Route::post('/gateways/{id}/registration-token', [GatewayAdminController::class, 'generateRegistrationToken'])->whereNumber('id')->middleware('permission:gateways.manage');
    Route::post('/gateways/{id}/rotate-keys', [GatewayAdminController::class, 'rotateKeys'])->whereNumber('id')->middleware('permission:gateways.manage');
    Route::post('/gateways/{id}/revoke-keys', [GatewayAdminController::class, 'revokeKeys'])->whereNumber('id')->middleware('permission:gateways.manage');
    Route::post('/gateways/{id}/test', [GatewayAdminController::class, 'testConnection'])->whereNumber('id')->middleware('permission:gateways.test');

    Route::get('/traffic/summary', [GatewayAdminController::class, 'trafficSummary'])->middleware('permission:gateways.traffic.view');
    Route::get('/traffic/stats', [GatewayAdminController::class, 'trafficStats'])->middleware('permission:gateways.traffic.view');
    Route::get('/traffic/downloads', [GatewayAdminController::class, 'activeDownloads'])->middleware('permission:gateways.traffic.view');
    Route::post('/traffic/downloads/{id}/terminate', [GatewayAdminController::class, 'terminateDownload'])->middleware('permission:gateways.traffic.manage');
    Route::post('/traffic/users/{userId}/revoke', [GatewayAdminController::class, 'revokeUserDownloads'])->whereNumber('userId')->middleware('permission:gateways.traffic.manage');
    Route::post('/traffic/users/{userId}/speed-override', [GatewayAdminController::class, 'setUserSpeedOverride'])->whereNumber('userId')->middleware('permission:gateways.traffic.manage');

    // Audit Logs
    Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->middleware('permission:audit_logs.view');
    Route::get('/audit-logs/filters', [AdminAuditLogController::class, 'filters'])->middleware('permission:audit_logs.view');

    // Invitation System Management
    Route::get('/invitations', [AdminInvitationController::class, 'index'])->middleware('permission:invitations.view');
    Route::get('/invitations/reports', [AdminInvitationController::class, 'reports'])->middleware('permission:invitations.view');
    Route::get('/invitations/export', [AdminInvitationController::class, 'export'])->middleware('permission:invitations.export');
    Route::get('/invitations/users/{userId}/profile', [AdminInvitationController::class, 'userProfile'])->whereNumber('userId')->middleware('permission:invitations.balance.manage|invitations.view|invitations.tree.view');
    Route::get('/invitations/settings', [AdminInvitationController::class, 'settings'])->middleware('permission:invitations.settings.manage');
    Route::put('/invitations/settings', [AdminInvitationController::class, 'updateSettings'])->middleware('permission:invitations.settings.manage');
    Route::get('/invitations/rules', [AdminInvitationController::class, 'rulesIndex'])->middleware('permission:invitations.settings.manage');
    Route::post('/invitations/rules', [AdminInvitationController::class, 'ruleStore'])->middleware('permission:invitations.settings.manage');
    Route::put('/invitations/rules/{id}', [AdminInvitationController::class, 'ruleUpdate'])->whereNumber('id')->middleware('permission:invitations.settings.manage');
    Route::delete('/invitations/rules/{id}', [AdminInvitationController::class, 'ruleDestroy'])->whereNumber('id')->middleware('permission:invitations.settings.manage');
    Route::get('/invitations/logs', [AdminInvitationController::class, 'logs'])->middleware('permission:invitations.logs.view');
    Route::post('/invitations', [AdminInvitationController::class, 'store'])->middleware('permission:invitations.create');
    Route::get('/invitations/{id}', [AdminInvitationController::class, 'show'])->whereNumber('id')->middleware('permission:invitations.view');
    Route::post('/invitations/{id}/revoke', [AdminInvitationController::class, 'revoke'])->whereNumber('id')->middleware('permission:invitations.revoke');
    Route::post('/invitations/users/{userId}/balance', [AdminInvitationController::class, 'manageUserBalance'])->whereNumber('userId')->middleware('permission:invitations.balance.manage');
    Route::post('/invitations/bulk-grant', [AdminInvitationController::class, 'bulkGrant'])->middleware('permission:invitations.bulk.manage');
    Route::post('/invitations/bulk-reset', [AdminInvitationController::class, 'bulkReset'])->middleware('permission:invitations.bulk.manage');
    Route::post('/invitations/pending-users/{userId}/approve', [AdminInvitationController::class, 'approveUser'])->whereNumber('userId')->middleware('permission:invitations.balance.manage|users.edit');
    Route::post('/invitations/pending-users/{userId}/reject', [AdminInvitationController::class, 'rejectUser'])->whereNumber('userId')->middleware('permission:invitations.balance.manage|users.edit');

    // Site Notices (XenForo-style)
    Route::get('/notices/meta', [AdminNoticeController::class, 'meta'])->middleware('permission:notices.view|notices.manage');
    Route::get('/notices', [AdminNoticeController::class, 'index'])->middleware('permission:notices.view|notices.manage');
    Route::post('/notices', [AdminNoticeController::class, 'store'])->middleware('permission:notices.manage');
    Route::put('/notices/{id}', [AdminNoticeController::class, 'update'])->whereNumber('id')->middleware('permission:notices.manage');
    Route::post('/notices/{id}/toggle', [AdminNoticeController::class, 'toggle'])->whereNumber('id')->middleware('permission:notices.manage');
    Route::post('/notices/{id}/reset-dismissals', [AdminNoticeController::class, 'resetDismissals'])->whereNumber('id')->middleware('permission:notices.manage');
    Route::delete('/notices/{id}', [AdminNoticeController::class, 'destroy'])->whereNumber('id')->middleware('permission:notices.manage');

    // Bulk Mail (Queue & History)
    Route::get('/bulk-mail/meta', [AdminBulkMailController::class, 'meta'])->middleware('permission:mail.view|mail.send');
    Route::get('/bulk-mail/users', [AdminBulkMailController::class, 'searchUsers'])->middleware('permission:mail.send');
    Route::post('/bulk-mail/preview', [AdminBulkMailController::class, 'preview'])->middleware('permission:mail.send');
    Route::get('/bulk-mail/queue', [AdminBulkMailController::class, 'queue'])->middleware('permission:mail.view');
    Route::get('/bulk-mail/campaigns', [AdminBulkMailController::class, 'campaigns'])->middleware('permission:mail.view');
    Route::post('/bulk-mail/campaigns', [AdminBulkMailController::class, 'store'])->middleware(['throttle:user-writes', 'permission:mail.send']);
    Route::get('/bulk-mail/campaigns/{id}', [AdminBulkMailController::class, 'show'])->whereNumber('id')->middleware('permission:mail.view');
    Route::post('/bulk-mail/campaigns/{id}/cancel', [AdminBulkMailController::class, 'cancel'])->whereNumber('id')->middleware('permission:mail.send');
    Route::post('/bulk-mail/campaigns/{id}/retry-failed', [AdminBulkMailController::class, 'retryFailed'])->whereNumber('id')->middleware('permission:mail.send');

    // Bulk File Rename
    Route::post('/bulk-rename/preview', [AdminBulkRenameController::class, 'preview'])->middleware('permission:media.tracks.manage|sources.edit');
    Route::post('/bulk-rename/execute', [AdminBulkRenameController::class, 'execute'])->middleware(['throttle:user-writes', 'permission:media.tracks.manage|sources.edit']);
    Route::get('/bulk-rename/batches', [AdminBulkRenameController::class, 'batches'])->middleware('permission:media.tracks.manage|sources.edit');
    Route::get('/bulk-rename/batches/{id}', [AdminBulkRenameController::class, 'show'])->whereNumber('id')->middleware('permission:media.tracks.manage|sources.edit');
    Route::post('/bulk-rename/batches/{id}/retry-failed', [AdminBulkRenameController::class, 'retryFailed'])->whereNumber('id')->middleware(['throttle:user-writes', 'permission:media.tracks.manage|sources.edit']);
});
