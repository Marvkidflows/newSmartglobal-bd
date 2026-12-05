<?php
// Central Form Management System — routes. NEW FILE, loaded by ONE line appended to routes/api.php:   require __DIR__ . '/forms.php';
// Included from inside api.php, so every path below is automatically prefixed with /api.
//   PUBLIC     /api/public/registration-forms…             list / show / apply (no login; rate-limited — each limit has its OWN counter
//              via the throttle prefix, so browsing forms never uses up the 6-per-minute submission allowance)
//   APPLICANT  /api/public/registration-form-applications… status / reply / own documents (reference + access code, POST so the code is never in a URL)
//   INVESTOR   /api/investor-investment/registration-forms…  forms shown on the investor dashboard + own applications
//   STAFF      /api/registration/forms…  /form-media…  /form-applications…   (registration_member, registration_lead, admin only)
// Public applications are NOT investor registration: nothing here touches /api/register/* or creates a user.

use App\Http\Controllers\Forms\InvestorFormController;
use App\Http\Controllers\Forms\PublicApplicationController;
use App\Http\Controllers\Forms\PublicFormController;
use App\Http\Controllers\Forms\StaffApplicationDecisionController;
use App\Http\Controllers\Forms\StaffFormApplicationController;
use App\Http\Controllers\Forms\StaffFormController;
use App\Http\Controllers\Forms\StaffFormMediaController;
use Illuminate\Support\Facades\Route;

// ── PUBLIC ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
Route::prefix('public/registration-forms')->name('public.registration-forms.')->group(function () {
    Route::get('/',              [PublicFormController::class, 'index'])->middleware('throttle:' . config('forms.throttle.list') . ',forms-list')->name('index');
    Route::get('/{slug}',        [PublicFormController::class, 'show'])->middleware('throttle:' . config('forms.throttle.list') . ',forms-list')->name('show');
    Route::post('/{slug}/applications', [PublicFormController::class, 'submit'])->middleware('throttle:' . config('forms.throttle.submit') . ',forms-submit')->name('submit');
});

Route::prefix('public/registration-form-applications')->name('public.registration-form-applications.')->group(function () {
    Route::post('/status',        [PublicApplicationController::class, 'status'])->middleware('throttle:' . config('forms.throttle.status') . ',forms-status')->name('status');
    Route::post('/reply',         [PublicApplicationController::class, 'reply'])->middleware('throttle:' . config('forms.throttle.reply') . ',forms-reply')->name('reply');
    Route::post('/files/{file}',  [PublicApplicationController::class, 'file'])->middleware('throttle:' . config('forms.throttle.status') . ',forms-file')->whereNumber('file')->name('file');
});

// ── INVESTOR DASHBOARD ───────────────────────────────────────────────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'staff.active', 'investor', 'check.account'])->prefix('investor-investment')->name('investor-investment.forms.')->group(function () {
    Route::get('/registration-forms',                     [InvestorFormController::class, 'index'])->name('index');
    Route::get('/registration-forms/{slug}',              [InvestorFormController::class, 'show'])->name('show');
    Route::post('/registration-forms/{slug}/applications', [InvestorFormController::class, 'submit'])->middleware('throttle:' . config('forms.throttle.submit') . ',forms-submit')->name('submit');
    Route::get('/form-applications',                      [InvestorFormController::class, 'mine'])->name('mine');
    Route::get('/form-applications/{reference}',          [InvestorFormController::class, 'application'])->name('application');
    Route::post('/form-applications/{reference}/reply',   [InvestorFormController::class, 'reply'])->middleware('throttle:' . config('forms.throttle.reply') . ',forms-reply')->name('reply');
    Route::get('/form-applications/{reference}/files/{file}', [InvestorFormController::class, 'file'])->whereNumber('file')->name('file');
    // Investor Portal -> My Programmes: approved programme dashboards opened with the investor's existing session (no second password).
    Route::get('/my-programmes', [\App\Http\Controllers\Programme\InvestorProgrammeAccessController::class, 'index'])->name('my-programmes');
    Route::post('/my-programmes/close', [\App\Http\Controllers\Programme\InvestorProgrammeAccessController::class, 'close'])->middleware('throttle:30,1')->name('my-programmes.close');
    Route::post('/my-programmes/{reference}/open', [\App\Http\Controllers\Programme\InvestorProgrammeAccessController::class, 'open'])->where('reference', '[A-Z0-9-]{4,40}')->middleware('throttle:30,1')->name('my-programmes.open');
});

// ── REGISTRATION TEAM WORKSPACE ─────────────────────────────────────────────────────────────────────────────────────────────
Route::middleware(['auth:sanctum', 'staff.active', 'registration.team'])->prefix('registration')->name('registration.')->group(function () {

    Route::get('/forms-meta',                    [StaffFormController::class, 'meta'])->name('forms.meta');
    Route::get('/forms',                         [StaffFormController::class, 'index'])->name('forms.index');
    Route::post('/forms',                        [StaffFormController::class, 'store'])->name('forms.store');
    Route::get('/forms/{form}',                  [StaffFormController::class, 'show'])->whereNumber('form')->name('forms.show');
    Route::put('/forms/{form}',                  [StaffFormController::class, 'update'])->whereNumber('form')->name('forms.update');
    Route::put('/forms/{form}/fields',           [StaffFormController::class, 'fields'])->whereNumber('form')->name('forms.fields');
    Route::get('/forms-storage-health',          [StaffFormController::class, 'storageHealth'])->name('forms.storage-health');
    Route::post('/forms/{form}/archive',         [StaffFormController::class, 'archive'])->whereNumber('form')->name('forms.archive');
    Route::post('/forms/{form}/restore',         [StaffFormController::class, 'restore'])->whereNumber('form')->name('forms.restore');
    Route::post('/forms/{form}/duplicate',       [StaffFormController::class, 'duplicate'])->whereNumber('form')->name('forms.duplicate');
    Route::post('/forms/{form}/submit-for-approval', [StaffFormController::class, 'submitForApproval'])->whereNumber('form')->name('forms.submit-for-approval');
    Route::post('/forms/{form}/publish',         [StaffFormController::class, 'publish'])->whereNumber('form')->name('forms.publish');
    Route::post('/forms/{form}/reject',          [StaffFormController::class, 'reject'])->whereNumber('form')->name('forms.reject');
    Route::post('/forms/{form}/return-to-draft', [StaffFormController::class, 'returnToDraft'])->whereNumber('form')->name('forms.return-to-draft');
    Route::post('/forms/{form}/unpublish',       [StaffFormController::class, 'unpublish'])->whereNumber('form')->name('forms.unpublish');
    Route::post('/forms/{form}/suspend',         [StaffFormController::class, 'suspend'])->whereNumber('form')->name('forms.suspend');            // Management only (service)
    Route::post('/forms/{form}/lift-suspension', [StaffFormController::class, 'liftSuspension'])->whereNumber('form')->name('forms.lift-suspension');
    Route::post('/forms/{form}/enabled',         [StaffFormController::class, 'enabled'])->whereNumber('form')->name('forms.enabled');
    Route::get('/forms/{form}/preview',          [StaffFormController::class, 'preview'])->whereNumber('form')->name('forms.preview');
    Route::get('/forms/{form}/events',           [StaffFormController::class, 'events'])->whereNumber('form')->name('forms.events');
    Route::get('/forms/{form}/versions',         [StaffFormController::class, 'versions'])->whereNumber('form')->name('forms.versions');

    Route::get('/form-media',                    [StaffFormMediaController::class, 'index'])->name('form-media.index');
    Route::post('/form-media',                   [StaffFormMediaController::class, 'store'])->name('form-media.store');
    Route::patch('/form-media/{media}',          [StaffFormMediaController::class, 'update'])->whereNumber('media')->name('form-media.update');
    Route::post('/form-media/{media}/archive',   [StaffFormMediaController::class, 'archive'])->whereNumber('media')->name('form-media.archive');

    Route::get('/form-applications-meta',        [StaffFormApplicationController::class, 'meta'])->name('form-applications.meta');
    Route::get('/form-applications',             [StaffFormApplicationController::class, 'index'])->name('form-applications.index');
    Route::get('/form-applications-export',      [StaffFormApplicationController::class, 'export'])->name('form-applications.export');
    Route::get('/form-applications/{application}', [StaffFormApplicationController::class, 'show'])->whereNumber('application')->name('form-applications.show');
    Route::post('/form-applications/{application}/status',       [StaffFormApplicationController::class, 'status'])->whereNumber('application')->name('form-applications.status');
    Route::post('/form-applications/{application}/request-info', [StaffFormApplicationController::class, 'requestInfo'])->whereNumber('application')->name('form-applications.request-info');
    Route::post('/form-applications/{application}/notes',        [StaffFormApplicationController::class, 'note'])->whereNumber('application')->name('form-applications.note');
    Route::post('/form-applications/{application}/investor-verification', [StaffFormApplicationController::class, 'verifyInvestor'])->whereNumber('application')->name('form-applications.investor-verification');
    Route::post('/form-applications/{application}/assign',       [StaffFormApplicationController::class, 'assign'])->whereNumber('application')->name('form-applications.assign');
    Route::post('/form-applications/{application}/files',        [StaffFormApplicationController::class, 'attachFile'])->whereNumber('application')->name('form-applications.attach-file');
    Route::get('/form-applications/{application}/files/{file}',  [StaffFormApplicationController::class, 'file'])->whereNumber(['application', 'file'])->name('form-applications.file');

    // Recommendation + corrections (Registration Team) and the Management-only approval bridge to programmes / the Applicant Portal.
    Route::post('/form-applications/{application}/recommend',        [StaffApplicationDecisionController::class, 'recommend'])->whereNumber('application')->name('form-applications.recommend');
    Route::patch('/form-applications/{application}/answers',         [StaffApplicationDecisionController::class, 'correct'])->whereNumber('application')->name('form-applications.correct');
    Route::post('/form-applications/{application}/enrol',            [StaffApplicationDecisionController::class, 'enrol'])->whereNumber('application')->middleware('throttle:20,1,reg-enrol')->name('form-applications.enrol');
    Route::post('/form-applications/{application}/portal-access',    [StaffApplicationDecisionController::class, 'grantPortal'])->whereNumber('application')->middleware('throttle:20,1,reg-portal')->name('form-applications.portal-access');
});
