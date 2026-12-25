<?php

/*
 * Conversational onboarding. Required from the end of routes/customer.php, so it shares that file's middleware,
 * namespace and "customer." name prefix. Everything here 404s unless GUIDED_SETUP_ENABLED is true.
 */

use App\Http\Controllers\Customer\GuidedSetup\AgencyGuidedSetupController as Agency;
use App\Http\Controllers\Customer\GuidedSetup\DocumentTermsController;
use App\Http\Controllers\Customer\GuidedSetup\SetupExtrasController as Extras;
use App\Http\Controllers\Customer\GuidedSetup\GuidedSetupController as Setup;
use App\Http\Middleware\EnsureGuidedSetupEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware(EnsureGuidedSetupEnabled::class)->group(function () {
    Route::prefix('setup')->name('guided-setup.')->group(function () {
        Route::get('/', [Setup::class, 'index'])->name('index');
        Route::post('/start', [Setup::class, 'start'])->middleware('throttle:20,1,gs-start')->name('start');

        Route::prefix('{session}')->whereUuid('session')->group(function () {
            Route::get('/', [Setup::class, 'show'])->name('show');
            Route::get('/panel', [Setup::class, 'panel'])->name('panel');
            Route::post('/claim', [Setup::class, 'claim'])->name('claim');
            Route::get('/connections/return', [Extras::class, 'connectionReturn'])->name('connections.return');
            Route::get('/logo/{file}', [Extras::class, 'logoPreview'])->whereUuid('file')->name('logo.preview');

            Route::middleware('throttle:30,1,gs-extras')->group(function () {
                Route::post('/connections/{connection}', [Extras::class, 'connect'])->name('connections.start');
                Route::post('/connections/{connection}/skip', [Extras::class, 'connectionSkip'])->name('connections.skip');
                Route::post('/connections/{connection}/property', [Extras::class, 'connectionProperty'])->name('connections.property');
                Route::post('/logo/fetch', [Extras::class, 'logoFetch'])->name('logo.fetch');
                Route::post('/logo', [Extras::class, 'logoUpload'])->name('logo.upload');
                Route::post('/branding', [Extras::class, 'branding'])->name('branding');
                Route::post('/payment-terms', [Extras::class, 'paymentTerms'])->name('payment-terms');
                Route::post('/ai-reading', [Extras::class, 'aiReading'])->name('ai-reading');
                Route::post('/dismiss', [Extras::class, 'dismiss'])->name('dismiss');
            });

            Route::middleware('throttle:60,1,gs-answers')->group(function () {
                Route::post('/message', [Setup::class, 'message'])->name('message');
                Route::post('/answer', [Setup::class, 'answer'])->name('answer');
                Route::post('/skip', [Setup::class, 'skip'])->name('skip');
                Route::post('/suggestions/{suggestion}', [Setup::class, 'suggestion'])->whereUuid('suggestion')->name('suggestion');
                Route::post('/confirm-all', [Setup::class, 'confirmAll'])->name('confirm-all');
                Route::post('/approve', [Setup::class, 'approve'])->name('approve');
                Route::post('/finish', [Setup::class, 'finish'])->name('finish');
                Route::post('/abandon', [Setup::class, 'abandon'])->name('abandon');
            });

            // Reading a website or a file is the expensive part.
            Route::middleware('throttle:12,1,gs-reading')->group(function () {
                Route::post('/website', [Setup::class, 'website'])->name('website');
                Route::post('/files', [Setup::class, 'files'])->name('files');
                Route::post('/google-profile', [Setup::class, 'googleProfile'])->name('google-profile');
                Route::post('/sources/{source}/retry', [Setup::class, 'retry'])->whereUuid('source')->name('retry');
                Route::post('/build', [Setup::class, 'build'])->name('build');
            });
        });
    });

    Route::post('workspaces/{workspaceUid}/businesses/{businessUid}/saved-terms/{paperUid}', [DocumentTermsController::class, 'apply'])
        ->middleware('throttle:30,1,gs-terms')->name('guided-setup.terms.apply');

    Route::prefix('workspaces/{workspaceUid}/agency/setup')->name('guided-setup.agency.')->group(function () {
        Route::get('/', [Agency::class, 'index'])->name('index');

        Route::middleware('throttle:20,1,gs-agency')->group(function () {
            Route::post('/templates', [Agency::class, 'template'])->name('templates.store');
            Route::post('/drafts', [Agency::class, 'draft'])->name('drafts.store');
            Route::post('/import', [Agency::class, 'import'])->name('import');
            Route::post('/drafts/{session}/share', [Agency::class, 'share'])->whereUuid('session')->name('drafts.share');
            Route::post('/drafts/{session}/apply', [Agency::class, 'apply'])->whereUuid('session')->name('drafts.apply');
            Route::post('/apply', [Agency::class, 'applySelected'])->name('apply');
        });
    });
});
