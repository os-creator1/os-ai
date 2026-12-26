<?php

    namespace App\Http;

    use App\Http\Middleware\Authenticate;
    use App\Http\Middleware\CheckForMaintenanceMode;
    use App\Http\Middleware\CheckPasswordChanged;
    use App\Http\Middleware\CustomerAccountAccessGate;
    use App\Http\Middleware\EncryptCookies;
    use App\Http\Middleware\EnsureBusinessOnboardingIsEnabled;
    use App\Http\Middleware\EnsureBusinessProfileIsAccessible;
    use App\Http\Middleware\EnsureRequiredBusinessOnboardingIsComplete;
    use App\Http\Middleware\ForceJsonResponse;
    use App\Http\Middleware\LocaleMiddleware;
    use App\Http\Middleware\PreventRequestsDuringMaintenance;
    use App\Http\Middleware\RedirectIfAuthenticated;
    use App\Http\Middleware\ResolveCustomDomainWebsite;
    use App\Http\Middleware\ResolveCustomerContext;
    use App\Http\Middleware\ServeMarketingPricingToGuests;
    use App\Http\Middleware\ServeStaticSiteHost;
    use App\Http\Middleware\SubAccountRestriction;
    use App\Http\Middleware\TrimStrings;
    use App\Http\Middleware\TrustHosts;
    use App\Http\Middleware\TrustProxies;
    use App\Http\Middleware\TwoFactor;
    use App\Http\Middleware\VerifyCsrfToken;
    use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
    use Illuminate\Auth\Middleware\Authorize;
    use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
    use Illuminate\Auth\Middleware\RequirePassword;
    use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
    use Illuminate\Foundation\Http\Kernel as HttpKernel;
    use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
    use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
    use Illuminate\Http\Middleware\HandleCors;
    use Illuminate\Http\Middleware\SetCacheHeaders;
    use Illuminate\Routing\Middleware\SubstituteBindings;
    use Illuminate\Routing\Middleware\ThrottleRequests;
    use Illuminate\Routing\Middleware\ValidateSignature;
    use Illuminate\Session\Middleware\AuthenticateSession;
    use Illuminate\Session\Middleware\StartSession;
    use Illuminate\View\Middleware\ShareErrorsFromSession;
    use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

    class Kernel extends HttpKernel
    {
        /**
         * The application's global HTTP middleware stack.
         *
         * These middleware are run during every request to your application.
         *
         * @var array
         */
        protected $middleware = [
            CheckForMaintenanceMode::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
            TrustProxies::class,
            TrustHosts::class,
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            // Registered customer hostnames (sites/site-leads.json "hosts") are answered with their static site
            // from sites/<key>/site; every other host falls through untouched.
            ServeStaticSiteHost::class,
            // Website Generation + Hosting Slice B (contract §40.1) — must
            // run after TrustHosts above (host validation already applied)
            // and is itself a GLOBAL, not route-group, middleware: a real
            // custom-domain page slug matches no registered platform
            // route, so this has to run before the router ever tries to
            // match one, or it 404s before this middleware gets a turn.
            ResolveCustomDomainWebsite::class,
        ];

        /**
         * The application's route middleware groups.
         *
         * @var array
         */
        protected $middlewareGroups = [
            'web' => [
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                \App\Http\Middleware\RefreshSessionPermissions::class,
                // \Illuminate\Session\Middleware\AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                LocaleMiddleware::class,
                CheckPasswordChanged::class,
                // Customer Experience Slice 1B — account context + view-as
                // layer; a no-op for guests, admins and API traffic.
                ResolveCustomerContext::class,
                // Chat F — customer software access gate; a no-op for
                // guests, admins and API traffic, and depends on
                // ResolveCustomerContext having already run (must stay
                // directly after it).
                CustomerAccountAccessGate::class,
                // Per-member module visibility: 404 for a module the owner
                // switched off for this person (direct URLs and JSON alike).
                \App\Http\Middleware\EnforceMemberModuleVisibility::class,
            ],

            'api' => [
                EnsureFrontendRequestsAreStateful::class,
                SubstituteBindings::class,
                ThrottleRequests::class . ':api',
            ],
        ];

        /**
         * The application's route middleware.
         *
         * These middleware may be assigned to groups or used individually.
         *
         * @var array
         */
        protected $routeMiddleware = [
            'auth'             => Authenticate::class,
            'auth.basic'       => AuthenticateWithBasicAuth::class,
            'bindings'         => SubstituteBindings::class,
            'cache.headers'    => SetCacheHeaders::class,
            'can'              => Authorize::class,
            'guest'            => RedirectIfAuthenticated::class,
            'signed'           => ValidateSignature::class,
            'throttle'         => ThrottleRequests::class,
            'verified'         => EnsureEmailIsVerified::class,
            'auth.session'     => AuthenticateSession::class,
            'private.offers'   => \App\Http\Middleware\EnsurePrivateOffersEnabled::class,
            'password.confirm' => RequirePassword::class,

            /*
            |--------------------------------------------------------------------------
            | Ultimate SMS Based Middleware
            |--------------------------------------------------------------------------
            */

            'twofactor'         => TwoFactor::class,
            'json.response'     => ForceJsonResponse::class,
            'customer.sub_only' => SubAccountRestriction::class,
            'legacy.payments'   => \App\Http\Middleware\LegacyPaymentGate::class,
            'business.onboarding' => EnsureRequiredBusinessOnboardingIsComplete::class,
            'business.onboarding.enabled' => EnsureBusinessOnboardingIsEnabled::class,
            'business.profile.accessible' => EnsureBusinessProfileIsAccessible::class,
            'customer.context'  => ResolveCustomerContext::class,
            'attribution.capture' => \App\Http\Middleware\CaptureAttributionTouch::class,
            'forms.frame' => \App\Http\Middleware\FrameFormForAuthorizedWebsite::class,


        ];

        /**
         * The priority-sorted list of middleware.
         *
         * This forces non-global middleware to always be in the given order.
         *
         * @var array
         */
        protected $middlewarePriority = [
            StartSession::class,
            ShareErrorsFromSession::class,
            ServeMarketingPricingToGuests::class,
            Authenticate::class,
            AuthenticateSession::class,
            SubstituteBindings::class,
            Authorize::class,
        ];

    }
