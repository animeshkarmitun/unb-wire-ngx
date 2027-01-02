<?php

use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\ClientFeedController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\PortalAuthController;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\PortalFtpController;
use App\Http\Controllers\Api\PortalNotificationController;
use App\Http\Controllers\Api\PortalProfileController;
use App\Http\Controllers\MediaFileController;
use App\Http\Controllers\TusController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/portal')->group(function () {
    Route::post('/login', [PortalAuthController::class, 'login'])->middleware('throttle:portal-login');
    Route::post('/forgot-password', [PortalAuthController::class, 'forgotPassword'])->middleware('throttle:portal-forgot-pw');
    Route::post('/reset-password', [PortalAuthController::class, 'resetPassword'])->middleware('throttle:portal-reset-pw');
});

Route::prefix('v1/portal')->middleware('resolve.client:required')->group(function () {
    Route::get('/context', [PortalController::class, 'context'])->middleware('throttle:portal-session');
});

Route::prefix('v1/portal')->middleware('resolve.client:required,feed:read')->group(function () {
    Route::post('/search-token', [PortalController::class, 'searchToken'])->middleware('throttle:portal-search-token');
    Route::get('/feed', [PortalController::class, 'feed'])->middleware('throttle:portal-feed');
    Route::get('/media', [PortalController::class, 'media'])->middleware('throttle:portal-feed');
    Route::get('/story/{publicId}', [PortalController::class, 'show'])->middleware('throttle:portal-story');
});

Route::prefix('v1/portal')->middleware(['portal.session', 'throttle:portal-session'])->group(function () {
    Route::post('/logout', [PortalAuthController::class, 'logout']);
    Route::get('/profile', [PortalProfileController::class, 'show']);
    Route::patch('/profile', [PortalProfileController::class, 'update']);
    Route::patch('/password', [PortalProfileController::class, 'updatePassword']);

    // COS-FTP-MGMT: client-managed FTP channel (client admin user only)
    Route::get('/ftp', [PortalFtpController::class, 'show']);
    Route::put('/ftp', [PortalFtpController::class, 'update']);
    Route::post('/ftp/test', [PortalFtpController::class, 'test']);
    Route::post('/ftp/pause', [PortalFtpController::class, 'pause']);
    Route::post('/ftp/resume', [PortalFtpController::class, 'resume']);
    Route::delete('/ftp', [PortalFtpController::class, 'destroy']);

    // Notifications
    Route::get('/notifications', [PortalNotificationController::class, 'index']);
    Route::patch('/notifications/{id}/read', [PortalNotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [PortalNotificationController::class, 'markAllRead']);
    Route::delete('/notifications/{id}', [PortalNotificationController::class, 'destroy']);
    Route::delete('/notifications', [PortalNotificationController::class, 'destroyAll']);
});

Route::prefix('v1')->group(function () {
    Route::get('/feed', [ClientFeedController::class, 'index'])->middleware(['client.api:feed:read', 'throttle:client-feed']);
    Route::get('/media/{asset}/file', [MediaFileController::class, 'client'])->middleware(['signed', 'throttle:media-download'])->name('media.file');
    Route::get('/media/{id}/download', [MediaController::class, 'clientPresigned'])->middleware(['resolve.client:required', 'throttle:media-download']);
    Route::post('/media/export', [MediaController::class, 'export'])->middleware(['resolve.client:required', 'throttle:client-feed']);
    Route::get('/story/{publicId}/download', [PortalController::class, 'download'])->middleware(['resolve.client:required,feed:read', 'throttle:media-download']);
    Route::get('/portal/story/{publicId}/download', [PortalController::class, 'download'])->middleware(['resolve.client:required,feed:read', 'throttle:media-download']);
});

Route::middleware(['auth', 'active.staff', 'throttle:staff-upload'])->group(function () {
    Route::post('/uploads', [TusController::class, 'create']);
    Route::patch('/uploads/{id}', [TusController::class, 'patch']);
    Route::match(['head'], '/uploads/{id}', [TusController::class, 'head']);
    Route::get('/media/{id}/presigned', [MediaController::class, 'presigned'])->middleware('rbac:media,view');
});

Route::middleware(['auth:sanctum', 'active.staff'])->post('/ai/{kind}', [AiController::class, 'assist'])->middleware('throttle:ai-assist');
