<?php

use App\Http\Controllers\Owner\OwnerActionController;
use App\Http\Controllers\Owner\OwnerAnnouncementController;
use App\Http\Controllers\Owner\OwnerAuthController;
use App\Http\Controllers\Owner\OwnerDashboardController;
use App\Http\Controllers\Owner\OwnerNotificationController;
use App\Http\Middleware\OwnerAppGate;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| MotionGrove Owner API — /api/owner/v1   (docs/owner-app/README.md)
|--------------------------------------------------------------------------
| Private platform-owner surface. Every route is behind OwnerAppGate; only enrollment and refresh are reachable
| without a live owner session, and neither accepts a Sanctum token or a web session.
*/

Route::middleware(OwnerAppGate::class . ':public')->group(function () {
    Route::post('auth/enroll', [OwnerAuthController::class, 'enroll'])->middleware('throttle:owner-auth')->name('auth.enroll');
    Route::post('auth/refresh', [OwnerAuthController::class, 'refresh'])->middleware('throttle:owner-refresh')->name('auth.refresh');
});

Route::middleware([OwnerAppGate::class, 'throttle:owner-api'])->group(function () {
    Route::post('auth/logout', [OwnerAuthController::class, 'logout'])->name('auth.logout');
    Route::post('auth/step-up', [OwnerAuthController::class, 'stepUp'])->middleware('throttle:owner-auth')->name('auth.step-up');
    Route::get('devices', [OwnerAuthController::class, 'devices'])->name('devices.index');
    Route::delete('devices/{uid}', [OwnerAuthController::class, 'revoke'])->name('devices.revoke');

    Route::get('overview', [OwnerDashboardController::class, 'overview'])->name('overview');
    Route::get('records/{metric}', [OwnerDashboardController::class, 'records'])->name('records');
    Route::get('accounts', [OwnerDashboardController::class, 'accounts'])->name('accounts.index');
    Route::get('accounts/{uid}', [OwnerDashboardController::class, 'account'])->name('accounts.show');
    Route::get('users', [OwnerDashboardController::class, 'users'])->name('users.index');
    Route::get('accounts/{uid}/plan-preview', [OwnerDashboardController::class, 'planPreview'])->name('plan-preview');
    Route::get('insights', [OwnerDashboardController::class, 'insights'])->name('insights');
    Route::get('health', [OwnerDashboardController::class, 'health'])->name('health');
    Route::get('notifications', [OwnerNotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read', [OwnerNotificationController::class, 'read'])->name('notifications.read');
    Route::get('notification-settings', [OwnerNotificationController::class, 'settings'])->name('notification-settings.show');
    Route::put('notification-settings', [OwnerNotificationController::class, 'update'])->name('notification-settings.update');
    Route::put('push-token', [OwnerNotificationController::class, 'pushToken'])->name('push-token');
    Route::get('audit', [OwnerDashboardController::class, 'audit'])->name('audit');

    Route::get('actions', [OwnerActionController::class, 'index'])->name('actions.index');
    Route::post('actions/{key}/preview', [OwnerActionController::class, 'preview'])->name('actions.preview');
    Route::post('actions/{key}/execute', [OwnerActionController::class, 'execute'])->name('actions.execute');
    Route::post('ai/requests', [OwnerActionController::class, 'ask'])->name('ai.requests');
    Route::post('ai/proposals/{uid}/confirm', [OwnerActionController::class, 'confirmProposal'])->name('ai.proposals.confirm');

    Route::get('announcements', [OwnerAnnouncementController::class, 'index'])->name('announcements.index');
    Route::post('announcements', [OwnerAnnouncementController::class, 'store'])->name('announcements.store');
    Route::post('announcements/audience', [OwnerAnnouncementController::class, 'audience'])->name('announcements.audience');
    Route::get('announcements/{uid}', [OwnerAnnouncementController::class, 'show'])->name('announcements.show');
    Route::put('announcements/{uid}', [OwnerAnnouncementController::class, 'update'])->name('announcements.update');
});
