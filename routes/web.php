<?php

use App\Http\Middleware\RedirectRestrictedUser;
use Hafezalkotob\CheftRsvp\Http\Controllers\AdminController;
use Hafezalkotob\CheftRsvp\Http\Controllers\AdmissionExceptionController;
use Hafezalkotob\CheftRsvp\Http\Controllers\EventEntryController;
use Hafezalkotob\CheftRsvp\Http\Controllers\EventOperatorController;
use Hafezalkotob\CheftRsvp\Http\Controllers\GuestController;
use Hafezalkotob\CheftRsvp\Http\Controllers\InvitationBatchController;
use Hafezalkotob\CheftRsvp\Http\Controllers\InvitationDispatchController;
use Hafezalkotob\CheftRsvp\Http\Controllers\NotificationController;
use Hafezalkotob\CheftRsvp\Http\Controllers\ReceptionController;
use Hafezalkotob\CheftRsvp\Http\Controllers\SettingsController;
use Hafezalkotob\CheftRsvp\Http\Controllers\VisitReportController;
use Hafezalkotob\CheftRsvp\Http\Middleware\GuestValidationErrors;
use Hafezalkotob\CheftRsvp\Http\Middleware\PrivateResponse;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', PrivateResponse::class])->name('rsvp.')->group(function () {
    Route::get('/rsvp/catalog/{event}', [EventEntryController::class, 'catalog'])->name('guest.catalog');
    Route::get('/rsvp/events/{event}', [EventEntryController::class, 'show'])->name('event.show');
    Route::post('/rsvp/events/{event}/login', [EventEntryController::class, 'login'])->middleware('throttle:10,1')->name('event.login');
    Route::prefix('i/{token}')->where(['token' => '[a-zA-Z0-9]{12}'])->name('guest.')->group(function () {
        Route::get('/', [GuestController::class, 'show'])->name('show');
        Route::get('/qr', [GuestController::class, 'qr'])->name('qr');
        Route::post('/login', [GuestController::class, 'login'])->middleware('throttle:10,1')->name('login');
        Route::post('/companions', [GuestController::class, 'companions'])->middleware('throttle:20,1')->name('companions');
        Route::post('/reserve', [GuestController::class, 'reserve'])->middleware('throttle:15,1')->name('reserve');
        Route::post('/cancel', [GuestController::class, 'cancel'])->middleware('throttle:15,1')->name('cancel');
    });
    Route::middleware(['auth', RedirectRestrictedUser::class])->group(function () {
        Route::post('/rsvp/events/{event}/join', [EventEntryController::class, 'join'])->middleware('throttle:10,1')->name('event.join');
        Route::middleware('can:profile.access')->group(function () {
            Route::get('/rsvp', [GuestController::class, 'mine'])->name('mine');
            Route::get('/panel/rsvp/invitations', fn () => redirect()->route('rsvp.mine'))->name('legacy.panel.mine');
            Route::post('/panel/rsvp/invitations/{invitation}/open', [GuestController::class, 'open'])->name('mine.open');
            // Keep saved links and previously rendered forms on the same ownership checks.
            Route::get('/my-account/rsvp', fn () => redirect()->route('rsvp.mine'))->name('legacy.mine');
            Route::post('/my-account/rsvp/{invitation}', [GuestController::class, 'open'])->name('legacy.mine.open');
        });
        Route::put('/panel/settings/rsvp', [SettingsController::class, 'update'])->middleware(['can:settings.rsvp.update', 'can:access.manage'])->name('settings.update');
        Route::prefix('panel/rsvp')->name('admin.')->group(function () {
            Route::get('/events/{event}/operators', [EventOperatorController::class, 'index'])->middleware('can:rsvp.manage')->name('operators.index');
            Route::post('/events/{event}/operators', [EventOperatorController::class, 'store'])->middleware(['can:rsvp.manage', 'throttle:60,1'])->name('operators.store');
            Route::delete('/events/{event}/operators/{operator}', [EventOperatorController::class, 'destroy'])->whereNumber('operator')->middleware(['can:rsvp.manage', 'throttle:60,1'])->name('operators.destroy');
            Route::get('/events/{event}/invitation-plan', [InvitationDispatchController::class, 'plan'])->middleware('can:rsvp.manage')->name('invitation.plan');
            Route::put('/events/{event}/invitation-plan', [InvitationDispatchController::class, 'savePlan'])->middleware('can:rsvp.manage')->name('invitation.plan.save');

            Route::get('/events/{event}/guests/{invitation}/history', [InvitationDispatchController::class, 'history'])->middleware('can:rsvp.workspace')->name('invitation.history');
            Route::post('/events/{event}/notifications', [NotificationController::class, 'store'])->middleware(['can:rsvp.invite', 'can:users.view', GuestValidationErrors::class, 'throttle:10,1'])->name('notifications.store');
            Route::middleware(['can:rsvp.invite', 'can:users.view'])->group(function (): void {
                Route::post('/events/{event}/guests/{invitation}/messages/{message}/resend', [InvitationDispatchController::class, 'resend'])->middleware('throttle:20,1')->name('invitation.message.resend');
                Route::post('/events/{event}/guests/{invitation}/messages/{message}/sync', [InvitationDispatchController::class, 'sync'])->middleware('throttle:20,1')->name('invitation.sync');
            });
            Route::middleware(['can:rsvp.invite', 'can:users.view', GuestValidationErrors::class])->group(function (): void {
                Route::post('/events/{event}/dispatch/batches', [InvitationBatchController::class, 'start'])->middleware('throttle:10,1,rsvp-dispatch-start')->name('invitation.batch.start');
                Route::post('/events/{event}/dispatch/batches/process', [InvitationBatchController::class, 'process'])->middleware('throttle:120,1,rsvp-dispatch-batch')->name('invitation.batch');
            });
            Route::get('/events/{event}/dispatch', [InvitationDispatchController::class, 'preview'])->middleware(['can:rsvp.invite', 'can:users.view'])->name('invitation.preview');
            Route::post('/events/{event}/dispatch', [InvitationDispatchController::class, 'launch'])->middleware(['can:rsvp.invite', 'can:users.view', GuestValidationErrors::class, 'throttle:10,1'])->name('invitation.launch');
            Route::get('/', [AdminController::class, 'index'])->middleware('can:rsvp.events')->name('index');
            Route::middleware('can:rsvp.manage')->group(function () {
                Route::get('/create', [AdminController::class, 'create'])->name('create');
                Route::post('/events', [AdminController::class, 'save'])->name('store');
                Route::get('/events/{event}', [AdminController::class, 'show'])->name('show');
                Route::get('/events/{event}/edit', [AdminController::class, 'edit'])->name('edit');
                Route::put('/events/{event}', [AdminController::class, 'save'])->name('update');
                Route::post('/events/{event}/slots', [AdminController::class, 'slot'])->name('slots.store');
                Route::put('/events/{event}/slots/{slot}', [AdminController::class, 'slot'])->name('slots.update');
                Route::delete('/events/{event}/slots/{slot}', [AdminController::class, 'deleteSlot'])->name('slots.destroy');
            });
            Route::get('/events/{event}/guests/export', [AdminController::class, 'exportGuests'])->middleware(['can:rsvp.workspace', 'can:rsvp.invite', 'can:users.view', GuestValidationErrors::class, 'throttle:10,1'])->name('event.guests.export');
            Route::get('/events/{event}/guests', [AdminController::class, 'guests'])->middleware(['can:rsvp.workspace', GuestValidationErrors::class])->name('event.guests');
            Route::post('/events/{event}/guests', [AdminController::class, 'invite'])->middleware(['can:rsvp.invite', 'can:users.view', GuestValidationErrors::class, 'throttle:10,1'])->name('event.guests.store');
            Route::post('/events/{event}/guests/matching', [AdminController::class, 'inviteMatching'])->middleware(['can:rsvp.invite', 'can:users.view', 'throttle:20,1,rsvp-matching-guests'])->name('event.guests.matching');
            Route::post('/invitations', [AdminController::class, 'invite'])->middleware(['can:rsvp.invite', 'can:users.view', 'throttle:10,1'])->name('invite');
            Route::post('/invitations/{invitation}/resend', [AdminController::class, 'resend'])->middleware(['can:rsvp.invite', 'throttle:20,1'])->name('resend');
            Route::get('/events/{event}/visits', [VisitReportController::class, 'index'])->middleware('can:rsvp.report')->name('visits');
            Route::get('/events/{event}/report', [AdminController::class, 'report'])->middleware('can:rsvp.report')->name('report');
        });
        Route::prefix('panel/rsvp/events/{event}/reception')->name('reception.')->middleware('can:rsvp.checkin')->group(function () {
            Route::get('/', [ReceptionController::class, 'index'])->name('index');
            Route::get('/exception', [AdmissionExceptionController::class, 'show'])->name('exception');
            Route::post('/exception', [AdmissionExceptionController::class, 'store'])->middleware('throttle:30,1')->name('exception.store');
            Route::post('/lookup', [ReceptionController::class, 'lookup'])->middleware('throttle:30,1')->name('lookup');
            Route::get('/verify', [ReceptionController::class, 'code'])->name('code');
            Route::post('/verify', [ReceptionController::class, 'verify'])->middleware('throttle:30,1')->name('verify');
            Route::get('/guests/{invitation}', [ReceptionController::class, 'guest'])->name('guest');
            Route::post('/guests/{invitation}', [ReceptionController::class, 'checkin'])->name('checkin');
        });
    });
});
