<?php

use App\Http\Controllers\Mobile\MobileActivityController;
use App\Http\Controllers\Mobile\MobileAuthController;
use App\Http\Controllers\Mobile\MobileBusinessController;
use App\Http\Controllers\Mobile\MobileAvailabilityController;
use App\Http\Controllers\Mobile\MobileCalendarController;
use App\Http\Controllers\Mobile\MobileCallingController;
use App\Http\Controllers\Mobile\MobileEmailController;
use App\Http\Controllers\Mobile\MobileNewConversationController;
use App\Http\Controllers\Mobile\MobileOpportunityController;
use App\Http\Controllers\Mobile\MobileVoiceController;
use App\Http\Controllers\Mobile\MobileRealtimeController;
use App\Http\Controllers\Mobile\MobileSnippetsController;
use App\Http\Controllers\Mobile\MobileContactController;
use App\Http\Controllers\Mobile\MobileConversationActionsController;
use App\Http\Controllers\Mobile\MobileConversationController;
use App\Http\Controllers\Mobile\MobileDeviceController;
use App\Http\Middleware\EnsureMobileToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| MotionGrove Mobile API — /api/mobile/v1  (docs/mobile/ARCHITECTURE.md)
|--------------------------------------------------------------------------
| Login is public and throttled. Everything else needs a Sanctum token carrying the `mobile` ability.
| Business routes mirror the web shape: {workspaceUid}/businesses/{businessUid}/...
*/

Route::post('auth/login', [MobileAuthController::class, 'login'])->middleware('throttle:20,1')->name('auth.login');
Route::post('auth/google', [MobileAuthController::class, 'google'])->middleware('throttle:20,1')->name('auth.google');
Route::post('auth/two-factor', [MobileAuthController::class, 'verifyTwoFactor'])->middleware('throttle:20,1')->name('auth.two-factor');
Route::post('auth/two-factor/resend', [MobileAuthController::class, 'resendTwoFactor'])->middleware('throttle:5,1')->name('auth.two-factor.resend');

Route::middleware(['auth:sanctum', EnsureMobileToken::class])->group(function () {
    Route::post('auth/logout', [MobileAuthController::class, 'logout'])->name('auth.logout');
    Route::post('auth/refresh', [MobileAuthController::class, 'refresh'])->middleware('throttle:mobile-write')->name('auth.refresh');

    Route::get('businesses', [MobileBusinessController::class, 'index'])->middleware('throttle:mobile-read')->name('businesses.index');

    Route::get('realtime/config', [MobileRealtimeController::class, 'config'])->middleware('throttle:mobile-read')->name('realtime.config');
    Route::post('broadcasting/auth', [MobileRealtimeController::class, 'auth'])->middleware('throttle:mobile-read')->name('realtime.auth');

    Route::put('devices/current', [MobileDeviceController::class, 'register'])->middleware('throttle:mobile-write')->name('devices.register');
    Route::delete('devices/current', [MobileDeviceController::class, 'unregister'])->name('devices.unregister');
    Route::put('devices/current/calls', [MobileDeviceController::class, 'registerCalls'])->middleware('throttle:mobile-write')->name('devices.calls.register');
    Route::delete('devices/current/calls', [MobileDeviceController::class, 'unregisterCalls'])->name('devices.calls.unregister');

    Route::prefix('workspaces/{workspaceUid}/businesses/{businessUid}')->middleware('throttle:mobile-read')->group(function () {
        Route::get('conversations', [MobileConversationController::class, 'index'])->name('conversations.index');
        Route::get('conversations/{uid}', [MobileConversationController::class, 'show'])->name('conversations.show');
        Route::post('conversations/{uid}/read', [MobileConversationController::class, 'read'])->name('conversations.read');
        Route::post('conversations/{uid}/reply', [MobileConversationController::class, 'reply'])->middleware('throttle:mobile-write')->name('conversations.reply');
        Route::post('conversations/{uid}/retry', [MobileConversationController::class, 'retry'])->middleware('throttle:mobile-write')->name('conversations.retry');
        // Email & SMS snippets: the same records and rules as the website's Settings → Email & SMS snippets (chat_box).
        Route::get('snippets', [MobileSnippetsController::class, 'index'])->middleware('throttle:mobile-read')->name('snippets.index');
        Route::post('snippets', [MobileSnippetsController::class, 'store'])->middleware('throttle:mobile-write')->name('snippets.store');
        Route::get('snippets/{uid}', [MobileSnippetsController::class, 'show'])->middleware('throttle:mobile-read')->name('snippets.show');
        Route::put('snippets/{uid}', [MobileSnippetsController::class, 'update'])->middleware('throttle:mobile-write')->name('snippets.update');
        Route::get('conversations/{uid}/snippets', [MobileSnippetsController::class, 'forConversation'])->middleware('throttle:mobile-read')->name('conversations.snippets');
        Route::post('conversations/{uid}/snippets/{snippetUid}/render', [MobileSnippetsController::class, 'render'])->middleware('throttle:mobile-read')->name('conversations.snippets.render');
        Route::post('conversations/{uid}/notes', [MobileConversationActionsController::class, 'storeNote'])->middleware('throttle:mobile-write')->name('conversations.notes');
        Route::post('conversations/{uid}/assign', [MobileConversationActionsController::class, 'assign'])->middleware('throttle:mobile-write')->name('conversations.assign');
        Route::post('conversations/{uid}/unread', [MobileConversationActionsController::class, 'unread'])->name('conversations.unread');
        Route::post('conversations/{uid}/close', [MobileConversationActionsController::class, 'close'])->name('conversations.close');
        Route::post('conversations/{uid}/reopen', [MobileConversationActionsController::class, 'reopen'])->name('conversations.reopen');
        Route::post('conversations', [MobileNewConversationController::class, 'store'])->middleware('throttle:mobile-write')->name('conversations.store');
        Route::get('contacts', [MobileNewConversationController::class, 'contacts'])->name('contacts.index');
        Route::get('locations', [MobileNewConversationController::class, 'locations'])->name('locations');
        Route::get('senders', [MobileNewConversationController::class, 'senders'])->name('senders');
        Route::get('email/threads', [MobileEmailController::class, 'threads'])->name('email.threads');
        Route::get('email/threads/{key}', [MobileEmailController::class, 'thread'])->where('key', '[^/]+')->name('email.thread');
        Route::post('email/messages/{messageUid}/reply', [MobileEmailController::class, 'reply'])->middleware('throttle:mobile-write')->name('email.reply');
        Route::post('email/messages/{messageUid}/forward', [MobileEmailController::class, 'forward'])->middleware('throttle:mobile-write')->name('email.forward');
        Route::post('email/threads/{key}/unread', [MobileEmailController::class, 'unread'])->where('key', '[^/]+')->name('email.unread');
        Route::post('email/threads/{key}/archive', [MobileEmailController::class, 'archive'])->where('key', '[^/]+')->name('email.archive');
        Route::get('activity', [MobileActivityController::class, 'index'])->name('activity.index');
        Route::post('activity/read', [MobileActivityController::class, 'read'])->name('activity.read');
        Route::match(['get', 'put'], 'notification-preferences', [MobileActivityController::class, 'preferences'])->name('notification-preferences');
        Route::get('calendar/locations', [MobileCalendarController::class, 'locations'])->name('calendar.locations');
        Route::get('calendar/appointments', [MobileCalendarController::class, 'appointments'])->name('calendar.appointments');
        Route::get('calendar/availability', [MobileAvailabilityController::class, 'show'])->name('calendar.availability');
        Route::put('calendar/availability/week', [MobileAvailabilityController::class, 'updateWeek'])->middleware('throttle:mobile-write')->name('calendar.availability.week');
        Route::get('calendar/availability/days', [MobileAvailabilityController::class, 'days'])->name('calendar.availability.days');
        Route::put('calendar/availability/days/{date}', [MobileAvailabilityController::class, 'setDay'])->middleware('throttle:mobile-write')->name('calendar.availability.day.set');
        Route::delete('calendar/availability/days/{date}', [MobileAvailabilityController::class, 'resetDay'])->middleware('throttle:mobile-write')->name('calendar.availability.day.reset');
        Route::post('calendar/availability/time-off', [MobileAvailabilityController::class, 'storeTimeOff'])->middleware('throttle:mobile-write')->name('calendar.availability.timeoff.store');
        Route::delete('calendar/availability/time-off/{id}', [MobileAvailabilityController::class, 'destroyTimeOff'])->whereNumber('id')->middleware('throttle:mobile-write')->name('calendar.availability.timeoff.destroy');
        Route::prefix('calendar/locations/{locationUid}')->group(function () {
            Route::get('booking-types', [MobileCalendarController::class, 'bookingTypes'])->name('calendar.booking-types');
            Route::get('contacts', [MobileCalendarController::class, 'contacts'])->name('calendar.contacts');
            Route::post('contacts', [MobileCalendarController::class, 'storeContact'])->middleware('throttle:mobile-write')->name('calendar.contacts.store');
            Route::get('slots', [MobileCalendarController::class, 'slots'])->name('calendar.slots');
            Route::post('appointments', [MobileCalendarController::class, 'store'])->middleware('throttle:mobile-write')->name('calendar.store');
            Route::get('appointments/{appointmentUid}', [MobileCalendarController::class, 'show'])->name('calendar.show');
            Route::post('appointments/{appointmentUid}/reschedule', [MobileCalendarController::class, 'reschedule'])->middleware('throttle:mobile-write')->name('calendar.reschedule');
            Route::post('appointments/{appointmentUid}/cancel', [MobileCalendarController::class, 'cancel'])->middleware('throttle:mobile-write')->name('calendar.cancel');
            Route::post('appointments/{appointmentUid}/complete', [MobileCalendarController::class, 'complete'])->middleware('throttle:mobile-write')->name('calendar.complete');
            Route::post('appointments/{appointmentUid}/no-show', [MobileCalendarController::class, 'noShow'])->middleware('throttle:mobile-write')->name('calendar.no-show');
        });
        Route::prefix('opportunities')->group(function () {
            Route::get('pipelines', [MobileOpportunityController::class, 'pipelines'])->name('opportunities.pipelines');
            Route::get('/', [MobileOpportunityController::class, 'index'])->name('opportunities.index');
            Route::post('/', [MobileOpportunityController::class, 'store'])->middleware('throttle:mobile-write')->name('opportunities.store');
            Route::get('{opportunityUid}', [MobileOpportunityController::class, 'show'])->name('opportunities.show');
            Route::post('{opportunityUid}', [MobileOpportunityController::class, 'update'])->middleware('throttle:mobile-read')->name('opportunities.update');
            Route::post('{opportunityUid}/move', [MobileOpportunityController::class, 'move'])->middleware('throttle:mobile-read')->name('opportunities.move');
            Route::post('{opportunityUid}/won', [MobileOpportunityController::class, 'won'])->middleware('throttle:mobile-write')->name('opportunities.won');
            Route::post('{opportunityUid}/lost', [MobileOpportunityController::class, 'lost'])->middleware('throttle:mobile-write')->name('opportunities.lost');
            Route::post('{opportunityUid}/reopen', [MobileOpportunityController::class, 'reopen'])->middleware('throttle:mobile-write')->name('opportunities.reopen');
        });
        Route::get('team', [MobileConversationActionsController::class, 'team'])->name('team');
        Route::get('templates', [MobileConversationActionsController::class, 'templates'])->name('templates');
        Route::get('contacts/{uid}', [MobileContactController::class, 'show'])->name('contacts.show');
        Route::post('contacts', [MobileContactController::class, 'store'])->middleware('throttle:mobile-write')->name('contacts.store');
        Route::post('calls/session', [MobileVoiceController::class, 'session'])->middleware('throttle:mobile-write')->name('calls.session');
        Route::post('calls/presence', [MobileVoiceController::class, 'presence'])->middleware('throttle:mobile-read')->name('calls.presence');
        Route::get('calls/incoming', [MobileVoiceController::class, 'incoming'])->name('calls.incoming');
        Route::post('calls', [MobileVoiceController::class, 'store'])->middleware('throttle:mobile-write')->name('calls.store');
        Route::get('calls/context', [MobileVoiceController::class, 'context'])->name('calls.context');
        Route::post('calls/context/notes', [MobileVoiceController::class, 'addContextNote'])->middleware('throttle:mobile-write')->name('calls.context.notes');
        Route::get('calls/invites', [MobileVoiceController::class, 'invites'])->name('calls.invites');
        Route::get('calls/invites/{inviteUid}', [MobileVoiceController::class, 'invite'])->name('calls.invite');
        Route::post('calls/invites/{inviteUid}/accept', [MobileVoiceController::class, 'acceptInvite'])->middleware('throttle:mobile-write')->name('calls.invite.accept');
        Route::post('calls/invites/{inviteUid}/decline', [MobileVoiceController::class, 'declineInvite'])->middleware('throttle:mobile-write')->name('calls.invite.decline');
        Route::post('calls/{callUid}/answer', [MobileVoiceController::class, 'answer'])->middleware('throttle:mobile-read')->name('calls.answer');
        Route::post('calls/{callUid}/decline', [MobileVoiceController::class, 'decline'])->middleware('throttle:mobile-read')->name('calls.decline');
        Route::post('calls/{callUid}/hangup', [MobileVoiceController::class, 'hangup'])->middleware('throttle:mobile-read')->name('calls.hangup');
        Route::get('calls', [MobileCallingController::class, 'history'])->name('calls.history');
        Route::get('calls/numbers', [MobileCallingController::class, 'numbers'])->name('calls.numbers');
        Route::get('calls/capability', [MobileCallingController::class, 'capability'])->name('calls.capability');
        Route::get('calls/{callUid}', [MobileCallingController::class, 'show'])->name('calls.show');
    });
});
