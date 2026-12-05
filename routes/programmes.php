<?php
// LOCATION: routes/programmes.php  (required from routes/api.php, like mailing.php and news.php; every path is therefore under /api)
//
// Three NEW, isolated route groups. None of them touches an investor, admin, financial or MarvFlow route.
//   /api/programme-portal/*   five programme participant dashboards   (ProgrammeParticipant tokens only)
//   /api/applicant-portal/*   SSI Applicant Portal                    (ApplicantAccount tokens only)
//   /api/programmes/staff/*   programme DASHBOARD administration (tasks, announcements, resources, benefit information/rules, dates, support).
//                             Application approval/rejection is NOT here: the Central Registration system applies it through ProgrammeService::transition().

use App\Http\Controllers\Applicant\ApplicantPortalController;
use App\Http\Controllers\Programme\{ProgrammePortalController, ProgrammeStaffController};
use Illuminate\Support\Facades\Route;

// ── PROGRAMME PARTICIPANTS ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
Route::prefix('programme-portal')->name('programme-portal.')->group(function () {
    Route::post('/login', [ProgrammePortalController::class, 'login'])->middleware('throttle:8,1')->name('login');
    Route::post('/activate', [\App\Http\Controllers\Portal\PortalInvitationController::class, 'programme'])->middleware('throttle:8,1')->name('activate');   // Management invitation -> set password

    Route::middleware(['auth:sanctum', 'portal.participant'])->group(function () {
        Route::post('/logout', [ProgrammePortalController::class, 'logout'])->name('logout');
        Route::get('/me', [ProgrammePortalController::class, 'me'])->name('me');
        Route::get('/enrolments', [ProgrammePortalController::class, 'enrolments'])->name('enrolments');
        Route::get('/by-programme/{programmeKey}', [ProgrammePortalController::class, 'byProgramme'])->where('programmeKey', '[a-z_]+')->name('by-programme');

        // Any status the participant owns: application status + notifications about it.
        Route::prefix('enrolments/{reference}')->middleware('programme.enrolment')->group(function () {
            Route::get('/overview', [ProgrammePortalController::class, 'overview'])->name('overview');
            Route::get('/notifications', [ProgrammePortalController::class, 'notifications'])->name('notifications');
            Route::post('/notifications/{id}/read', [ProgrammePortalController::class, 'readNotification'])->whereNumber('id')->name('notifications.read');
        });

        // Full programme participation: APPROVED applications only (enforced by the middleware, not by the UI).
        Route::prefix('enrolments/{reference}')->middleware('programme.enrolment:approved')->group(function () {
            Route::get('/tasks', [ProgrammePortalController::class, 'tasks'])->name('tasks');
            Route::post('/tasks/{assignment}/start', [ProgrammePortalController::class, 'startTask'])->whereNumber('assignment')->middleware('throttle:60,1')->name('tasks.start');
            Route::post('/tasks/{assignment}/submit', [ProgrammePortalController::class, 'submitTask'])->whereNumber('assignment')->middleware('throttle:30,1')->name('tasks.submit');
            Route::get('/announcements', [ProgrammePortalController::class, 'announcements'])->name('announcements');
            Route::get('/resources', [ProgrammePortalController::class, 'resources'])->name('resources');
            Route::get('/benefits', [ProgrammePortalController::class, 'benefits'])->name('benefits');
            Route::get('/activity', [ProgrammePortalController::class, 'activity'])->name('activity');
            Route::get('/support', [ProgrammePortalController::class, 'support'])->name('support');
            Route::post('/support', [ProgrammePortalController::class, 'createSupport'])->middleware('throttle:10,1')->name('support.create');
            Route::get('/needs', [ProgrammePortalController::class, 'needs'])->name('needs');
            Route::post('/needs', [ProgrammePortalController::class, 'storeNeed'])->middleware('throttle:30,1')->name('needs.store');
            Route::delete('/needs/{need}', [ProgrammePortalController::class, 'deleteNeed'])->whereNumber('need')->middleware('throttle:30,1')->name('needs.delete');
            Route::get('/profile', [ProgrammePortalController::class, 'profile'])->name('profile');
            Route::put('/profile', [ProgrammePortalController::class, 'updateProfile'])->middleware('throttle:20,1')->name('profile.update');
        });
    });
});

// ── ONE PUBLIC APPLICANT SIGN-IN (Recruitment applicants + public programme applicants; never investors) ────────────────────────────────
Route::post('/public-portal/login', \App\Http\Controllers\Portal\PublicPortalLoginController::class)->middleware('throttle:8,1')->name('public-portal.login');

// ── PROGRAMME ADMINISTRATION (staff) ─────────────────────────────────────────────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'staff.active', 'registration.team'])->prefix('programmes/staff')->name('programmes.staff.')->group(function () {
    $c = ProgrammeStaffController::class;
    Route::get('/summary', [$c, 'summary'])->name('summary');
    Route::get('/enrolments', [$c, 'enrolments'])->name('enrolments');
    Route::get('/enrolments/{id}', [$c, 'showEnrolment'])->whereNumber('id')->name('enrolments.show');
    Route::get('/tasks', [$c, 'tasks'])->name('tasks');
    Route::get('/needs', [$c, 'needs'])->name('needs');
    Route::post('/tasks', [$c, 'storeTask'])->middleware('throttle:60,1')->name('tasks.store');
    Route::put('/tasks/{id}', [$c, 'updateTask'])->whereNumber('id')->middleware('throttle:60,1')->name('tasks.update');
    Route::post('/tasks/{id}/assign', [$c, 'assignTask'])->whereNumber('id')->middleware('throttle:30,1')->name('tasks.assign');
    Route::post('/assignments/{id}/review', [$c, 'reviewAssignment'])->whereNumber('id')->middleware('throttle:120,1')->name('assignments.review');
    Route::post('/announcements', [$c, 'storeAnnouncement'])->middleware('throttle:30,1')->name('announcements.store');
    Route::delete('/announcements/{id}', [$c, 'deleteAnnouncement'])->whereNumber('id')->name('announcements.delete');
    Route::post('/resources', [$c, 'storeResource'])->middleware('throttle:30,1')->name('resources.store');
    Route::delete('/resources/{id}', [$c, 'deleteResource'])->whereNumber('id')->name('resources.delete');
    Route::get('/benefits', [$c, 'benefits'])->name('benefits');
    Route::put('/benefits/{id}', [$c, 'updateBenefit'])->whereNumber('id')->name('benefits.update');
    Route::post('/benefits/{id}/rules', [$c, 'setBenefitRules'])->whereNumber('id')->middleware('throttle:20,1')->name('benefits.rules');
    Route::post('/benefits/{id}/decisions', [$c, 'benefitDecision'])->whereNumber('id')->middleware('throttle:60,1')->name('benefits.decision');
    Route::get('/settings/{key}', [$c, 'showSettings'])->where('key', '[a-z_]+')->name('settings.show');
    Route::put('/settings/{key}', [$c, 'updateSettings'])->where('key', '[a-z_]+')->name('settings.update');
    Route::get('/investment-plans', [$c, 'investmentPlans'])->name('investment-plans');   // choose a plan BY NAME when linking it to a programme
    Route::get('/support', [$c, 'supportRequests'])->name('support');
    Route::post('/support/{id}/reply', [$c, 'replySupport'])->whereNumber('id')->middleware('throttle:60,1')->name('support.reply');
    Route::post('/notify', [$c, 'notify'])->middleware('throttle:10,1')->name('notify');
    Route::get('/audit', [$c, 'audit'])->name('audit');
});

// ── SSI APPLICANT PORTAL ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
Route::prefix('applicant-portal')->name('applicant-portal.')->group(function () {
    Route::post('/login', [ApplicantPortalController::class, 'login'])->middleware('throttle:8,1')->name('login');
    Route::post('/activate', [\App\Http\Controllers\Portal\PortalInvitationController::class, 'applicant'])->middleware('throttle:8,1')->name('activate');   // Management invitation -> set password

    Route::middleware(['auth:sanctum', 'portal.applicant'])->group(function () {
        $c = ApplicantPortalController::class;
        Route::post('/logout', [$c, 'logout'])->name('logout');
        Route::get('/me', [$c, 'me'])->name('me');
        Route::get('/applications', [$c, 'applications'])->name('applications');
        Route::get('/notifications', [$c, 'notifications'])->name('notifications');
        Route::post('/notifications/{id}/read', [$c, 'readNotification'])->whereNumber('id')->name('notifications.read');

        Route::prefix('applications/{reference}')->group(function () use ($c) {
            Route::get('/', [$c, 'show'])->name('show');
            Route::put('/profile', [$c, 'updateProfile'])->middleware('throttle:20,1')->name('profile.update');
            Route::get('/history', [$c, 'history'])->name('history');
            Route::post('/requests/{changeRequest}/respond', [$c, 'respond'])->whereNumber('changeRequest')->middleware('throttle:20,1')->name('requests.respond');
            Route::get('/messages', [$c, 'messages'])->name('messages');
            Route::post('/messages', [$c, 'sendMessage'])->middleware('throttle:20,1')->name('messages.send');
            Route::get('/documents', [$c, 'documents'])->name('documents');
            Route::post('/documents', [$c, 'upload'])->middleware('throttle:10,1')->name('documents.upload');
            Route::get('/documents/{document}/download', [$c, 'download'])->whereNumber('document')->middleware('throttle:60,1')->name('documents.download');
        });
    });
});
