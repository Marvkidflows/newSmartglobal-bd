<?php
// Dec 2026 — Registration Team communication. Loaded by ONE line in routes/api.php; every path is prefixed with /api.
//   /api/registration/staff-messages*  Management <-> Registration Team internal messages (reuses staff_messages, channel 'registration')
//   /api/registration/dev-requests*    Registration Team -> MarvFlow Team Dashboard ("Contact Development Team"), the SAME controller and
//                                      tables Admin and Financial already use (team_requests). Own requests only; MarvFlow replies in the request.
// Middleware: auth:sanctum + staff.active + registration.team (registration_member, registration_lead, admin).

use App\Http\Controllers\DevRequestController;
use App\Http\Controllers\Registration\RegistrationMessageController;
use App\Http\Middleware\EnsureMessagingAccountActive;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'staff.active', 'registration.team', EnsureMessagingAccountActive::class])->prefix('registration')->name('registration.')->group(function () {
    Route::get('/staff-messages/recipients',    [RegistrationMessageController::class, 'recipients'])->name('staff-messages.recipients');
    Route::get('/staff-messages/unread-count',  [RegistrationMessageController::class, 'unreadCount'])->name('staff-messages.unread');
    Route::get('/staff-messages',               [RegistrationMessageController::class, 'index'])->name('staff-messages.index');
    Route::post('/staff-messages',              [RegistrationMessageController::class, 'store'])->middleware('throttle:30,1')->name('staff-messages.store');
    Route::get('/staff-messages/{id}',          [RegistrationMessageController::class, 'show'])->whereNumber('id')->name('staff-messages.show');
    Route::post('/staff-messages/{id}/reply',   [RegistrationMessageController::class, 'reply'])->whereNumber('id')->middleware('throttle:60,1')->name('staff-messages.reply');
    Route::get('/staff-messages/{id}/attachments/{message}', [RegistrationMessageController::class, 'attachment'])->whereNumber(['id', 'message'])->middleware('throttle:120,1')->name('staff-messages.attachment');

    Route::get('/dev-requests',              [DevRequestController::class, 'index'])->name('dev-requests.index');
    Route::post('/dev-requests',             [DevRequestController::class, 'store'])->middleware('throttle:20,1')->name('dev-requests.store');
    Route::get('/dev-requests/{id}',         [DevRequestController::class, 'show'])->name('dev-requests.show');
    Route::post('/dev-requests/{id}/reply',  [DevRequestController::class, 'reply'])->middleware('throttle:30,1')->name('dev-requests.reply');
    Route::get('/dev-requests/{id}/attachments/{attachment}', [DevRequestController::class, 'downloadAttachment'])->whereNumber(['id', 'attachment'])->middleware('throttle:120,1')->name('dev-requests.attachments.download');
});
