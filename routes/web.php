<?php
    use App\Http\Controllers\Customer\DLRController;
    use Illuminate\Support\Facades\DB;
    use App\Http\Controllers\Customer\PusherController;
    use App\Http\Controllers\LanguageController;
    use App\Http\Controllers\MaintenanceNotifyController;

    // B5 Business Analytics §14 — the ghost "AI Analytics" / "Hot Leads"
    // surfaces (AiAnalyticsController, HotLeadController, their views,
    // request and routes) are removed: they ran on chat_boxes columns and
    // an ai_box_campaign_map table that no migration in this repository
    // creates, and one of their routes (POST /admin/ai-variants/update)
    // carried no middleware at all and pointed at a method that did not
    // exist. The live producers of that untracked schema in
    // EloquentCampaignRepository and DLRController are stop-listed for B5
    // and are deliberately untouched (a separate contract).


    /*
    |--------------------------------------------------------------------------
    | Web Routes
    |--------------------------------------------------------------------------
    |
    | Here is where you can register web routes for your application. These
    | routes are loaded by the RouteServiceProvider within a group which
    | contains the "web" middleware group. Now create something great!
    |
    */

    Route::get('/', function () {

        // The public MotionGrove marketing homepage (see routes/marketing.php). A signed-in customer,
        // an uninstalled instance and a host outside marketing.hosts keep the behaviour below unchanged.
        // The root of a photo booth domain (marketing.landing.photobooth_hosts) is the outreach landing page.
        if (\App\Library\FreeTools\Context::isLandingHost(request())) {
            // Same first-party attribution capture the booking page runs, so a tagged arrival is still attributed when the
            // booking happens inside this page (the embedded calendar posts only its own form fields).
            return app(\App\Http\Middleware\CaptureAttributionTouch::class)->handle(
                request(),
                fn ($request) => app(\App\Http\Controllers\Public\PhotoBoothLandingController::class)->show($request),
            );
        }

        if (app(\App\Library\Marketing\MarketingSite::class)->servesRequest(request())) {
            return app(\App\Http\Controllers\Public\MarketingController::class)->home(request());
        }

        if (config('app.stage') == 'new') {
            // There is no web installer: a fresh instance is provisioned from the
            // command line, and a redirect to a route that does not exist only 404s.
            abort(503, 'This instance is not installed yet. Run `php artisan platform:install` on the server.');
        }

        return redirect('login');
    })->name('marketing.home');

// locale Route
///new

    Route::get('lang/{locale}', [LanguageController::class, 'swap']);
    Route::any('languages', [LanguageController::class, 'languages'])->name('languages');
    // GET renders the notify form LIVE, inside a real session, because the `artisan down --render` page is
    // prerendered outside any visitor session and so cannot carry a valid CSRF token.
    Route::get('maintenance/notify', [MaintenanceNotifyController::class, 'show'])->name('maintenance.notify.form');
    Route::post('maintenance/notify', [MaintenanceNotifyController::class, 'store'])->name('maintenance.notify');

    Route::post('/pusher/auth', [PusherController::class, 'pusherAuth'])
        ->middleware('auth')->name('pusher.auth');

    // Implementation Contract 07 §5/§12 — the recipient side of an
    // Agency client invitation. GET is safe/side-effect-free and
    // reachable unauthenticated on purpose (it renders the generic
    // sign-in/create-account screen for a guest, per §5's
    // existence-disclosure discipline); only POST accept performs any
    // write, and requires authentication.
    //
    // Both routes carry the 'twofactor' middleware (routes/web.php is
    // loaded with only the 'web' group — unlike routes/customer.php, which
    // gets it group-wide — so it is not otherwise applied here). Without
    // it, Auth::check() === true the instant a User completes password
    // authentication, before any pending 2FA challenge is resolved
    // (TwoFactorController's own verify step), which would let a User who
    // knows only the first factor complete real provisioning. TwoFactor is
    // a no-op for a guest (GET stays reachable while unauthenticated) and
    // a no-op once a User has no pending challenge; it only intercepts an
    // authenticated User with a pending code, redirecting to verify.index
    // — the exact existing mechanism every other authenticated surface
    // already relies on, not new 2FA logic.
    // Agency SEO: a monthly report opened with its private, expiring link (only the token's hash is stored).
    Route::get('seo-report/{token}', [\App\Http\Controllers\Customer\Agency\AgencySeoController::class, 'shared'])
        ->middleware('throttle:60,1')->where('token', '[A-Za-z0-9]{48}')->name('agency-seo.shared-report');
    Route::get('seo-report/{token}/pdf', [\App\Http\Controllers\Customer\Agency\AgencySeoConnectionsController::class, 'sharedPdf'])
        ->middleware('throttle:30,1')->where('token', '[A-Za-z0-9]{48}')->name('agency-seo.shared-report.pdf');

    Route::get('client-invitations/{uid}/{token}', [\App\Http\Controllers\ClientInvitationClaimController::class, 'show'])
        ->middleware('twofactor')->name('client-invitations.claim');
    Route::post('client-invitations/{uid}/{token}/accept', [\App\Http\Controllers\ClientInvitationClaimController::class, 'accept'])
        ->middleware(['auth', 'twofactor'])->name('client-invitations.accept');

    // Settings → Team invitations. Deliberately NOT inside the `account.can_register` block: accepting a valid,
    // emailed, single-use invitation is not public signup, so it works while registration is closed. GET is
    // side-effect-free; the two POSTs are the only writes and are throttled.
    Route::get('workspace-invitations/{uid}/{token}', [\App\Http\Controllers\WorkspaceMemberInvitationClaimController::class, 'show'])
        ->middleware('twofactor')->name('workspace-invitations.claim');
    Route::post('workspace-invitations/{uid}/{token}/register', [\App\Http\Controllers\WorkspaceMemberInvitationClaimController::class, 'register'])
        ->middleware(['guest', 'throttle:10,1'])->name('workspace-invitations.register');
    Route::post('workspace-invitations/{uid}/{token}/accept', [\App\Http\Controllers\WorkspaceMemberInvitationClaimController::class, 'accept'])
        ->middleware(['auth', 'twofactor', 'throttle:10,1'])->name('workspace-invitations.accept');

    // Security Remediation Slice 0 §16.A.1 (D-24) — the five unauthenticated
    // GET routes formerly registered here (add-gateways, remove-jobs,
    // remove-contacts, cache-clear, update-campaign-cache/{campaign}/{number})
    // and the locally guarded /debug route are removed, along with
    // app/Http/Controllers/Debug/DebugController.php in full. None had a
    // legitimate caller anywhere in this repository: queue maintenance is
    // `php artisan queue:flush`, cache eviction is `php artisan cache:clear`,
    // gateway seeding is database/seeders/PaymentMethodsSeeder.php, and the
    // contact-cleanup/campaign-cache-repair behaviours have no console
    // replacement because they were never a real operational need. See
    // docs/automation/AI-BUSINESS-OS-CUSTOMER-EXPERIENCE-AND-NAVIGATION-REDESIGN.md
    // §5.4/§16.A.1 for the full evidence and per-route disposition.

    // B3 Simplified Platform Settings §7 — the orphan "AI Brain" surface
    // (app/Http/Controllers/Admin/AiSettingsController.php, an ai_settings
    // table with no migration anywhere in this repository, and its
    // system_prompt field with zero production consumers) has been
    // removed. The one canonical platform AI provider configuration path
    // is admin/ai-settings (SettingsController::aiSettings/postAiSettings/
    // toggleAiSettings), which both the existing campaign AI feature and
    // Lane A's Agency Prospecting runtime already read via
    // config('services.openai.*').



 
