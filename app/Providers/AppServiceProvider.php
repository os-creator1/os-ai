<?php

    namespace App\Providers;

    use App\Broadcasting\SMSChannel;
    use App\Library\HookManager;
    use App\Library\ViewAs\ViewAsManager;
    use App\Models\ViewAsSession;
    use App\Models\Admin;
    use App\Models\Customer;
    use App\Models\User;
    use App\Repositories\Contracts\AccountRepository;
    use App\Repositories\Contracts\AnnouncementsRepository;
    use App\Repositories\Contracts\AutomationsRepository;
    use App\Repositories\Contracts\BlacklistsRepository;
    use App\Repositories\Contracts\BlockSenderIDdRepository;
    use App\Repositories\Contracts\BusinessLocationRepository;
    use App\Repositories\Contracts\BusinessRepository;
    use App\Repositories\Contracts\BusinessServiceRepository;
    use App\Repositories\Contracts\CampaignRepository;
    use App\Repositories\Contracts\ContactsRepository;
    use App\Repositories\Contracts\CountriesRepository;
    use App\Repositories\Contracts\CurrencyRepository;
    use App\Repositories\Contracts\CustomerOnboardingRepository;
    use App\Repositories\Contracts\CustomerRepository;
    use App\Repositories\Contracts\KeywordRepository;
    use App\Repositories\Contracts\LanguageRepository;
    use App\Repositories\Contracts\OpportunityActionExecutionRepository;
    use App\Repositories\Contracts\OpportunityRepository;
    use App\Repositories\Contracts\OpportunityRunCandidateRepository;
    use App\Repositories\Contracts\OpportunityRunRepository;
    use App\Repositories\Contracts\OpportunityTransitionRepository;
    use App\Repositories\Contracts\PhoneNumberRepository;
    use App\Repositories\Contracts\PlanRepository;
    use App\Repositories\Contracts\RoleRepository;
    use App\Repositories\Contracts\SenderIDRepository;
    use App\Repositories\Contracts\SendingServerRepository;
    use App\Repositories\Contracts\SettingsRepository;
    use App\Repositories\Contracts\SubAccountRepository;
    use App\Repositories\Contracts\TemplatesRepository;
    use App\Repositories\Contracts\SpamWordRepository;
    use App\Repositories\Contracts\SubscriptionRepository;
    use App\Repositories\Contracts\TemplateTagsRepository;
    use App\Repositories\Contracts\UserRepository;
    use App\Repositories\Contracts\WorkspaceMembershipBusinessRepository;
    use App\Repositories\Contracts\WorkspaceMembershipLocationRepository;
    use App\Repositories\Contracts\WorkspaceMembershipRepository;
    use App\Repositories\Contracts\WorkspaceRepository;
    use App\Repositories\Contracts\WorkspaceTransitionRepository;
    use App\Repositories\Eloquent\EloquentAccountRepository;
    use App\Repositories\Eloquent\EloquentAnnouncementsRepository;
    use App\Repositories\Eloquent\EloquentAutomationsRepository;
    use App\Repositories\Eloquent\EloquentBlacklistsRepository;
    use App\Repositories\Eloquent\EloquentBlockSenderIDRepository;
    use App\Repositories\Eloquent\EloquentBusinessLocationRepository;
    use App\Repositories\Eloquent\EloquentBusinessRepository;
    use App\Repositories\Eloquent\EloquentBusinessServiceRepository;
    use App\Repositories\Eloquent\EloquentCampaignRepository;
    use App\Repositories\Eloquent\EloquentContactsRepository;
    use App\Repositories\Eloquent\EloquentCountriesRepository;
    use App\Repositories\Eloquent\EloquentCurrencyRepository;
    use App\Repositories\Eloquent\EloquentCustomerOnboardingRepository;
    use App\Repositories\Eloquent\EloquentCustomerRepository;
    use App\Repositories\Eloquent\EloquentKeywordRepository;
    use App\Repositories\Eloquent\EloquentLanguageRepository;
    use App\Repositories\Eloquent\EloquentOpportunityActionExecutionRepository;
    use App\Repositories\Eloquent\EloquentOpportunityRepository;
    use App\Repositories\Eloquent\EloquentOpportunityRunCandidateRepository;
    use App\Repositories\Eloquent\EloquentOpportunityRunRepository;
    use App\Repositories\Eloquent\EloquentOpportunityTransitionRepository;
    use App\Repositories\Eloquent\EloquentPhoneNumberRepository;
    use App\Repositories\Eloquent\EloquentPlanRepository;
    use App\Repositories\Eloquent\EloquentRoleRepository;
    use App\Repositories\Eloquent\EloquentSenderIDRepository;
    use App\Repositories\Eloquent\EloquentSendingServerRepository;
    use App\Repositories\Eloquent\EloquentSettingsRepository;
    use App\Repositories\Eloquent\EloquentSubAccountRepository;
    use App\Repositories\Eloquent\EloquentTemplatesRepository;
    use App\Repositories\Eloquent\EloquentSpamWordRepository;
    use App\Repositories\Eloquent\EloquentSubscriptionRepository;
    use App\Repositories\Eloquent\EloquentTemplateTagsRepository;
    use App\Repositories\Eloquent\EloquentUserRepository;
    use App\Repositories\Eloquent\EloquentWorkspaceMembershipBusinessRepository;
    use App\Repositories\Eloquent\EloquentWorkspaceMembershipLocationRepository;
    use App\Repositories\Eloquent\EloquentWorkspaceMembershipRepository;
    use App\Repositories\Eloquent\EloquentWorkspaceRepository;
    use App\Repositories\Eloquent\EloquentWorkspaceTransitionRepository;
    use Closure;
    use Exception;
    use Illuminate\Auth\Events\Logout;
    use Illuminate\Cache\NullStore;
    use Illuminate\Database\Eloquent\Builder;
    use Illuminate\Database\Eloquent\Relations\Relation;
    use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Event;
    use Illuminate\Support\Facades\Notification;
    use Illuminate\Support\Facades\URL;
    use Illuminate\Support\ServiceProvider;
    use Illuminate\Support\Facades\Schema;
    use Throwable;


    /**
     * @method where(Closure $param)
     */
    class AppServiceProvider extends ServiceProvider
    {
        /**
         * Register any application services.
         *
         * @return void
         */
        public function register()
        {
            // The ONE announcement delivery seam, bound to the Platform Automations delivery
            // runtime (queued, chunked, idempotent; banner / notification / email).
            $this->app->bind(
                \App\Library\PlatformOwner\Announcements\PlatformAnnouncementDelivery::class,
                \App\Library\PlatformAutomation\Announcements\CanonicalPlatformAnnouncementDelivery::class,
            );

            // Shared customer request query-budget optimization (Automations
            // V2 §18, the V2-E blocker on PR #280) — bound as a singleton so
            // every resolution within one request/container shares the same
            // instance. See App\Library\Support\RequestScopedCache's own
            // docblock for why this is safe: a fresh container per request
            // (no Octane) and per test (refreshApplication()) means nothing
            // cached here ever survives past the request/test that wrote it.
            $this->app->singleton(\App\Library\Support\RequestScopedCache::class);

            // Owner app assistant; and, when Grove's owner-action contract (PR #890) is installed, the same actions
            // registered with its registry.
            $this->app->bind(\App\Library\OwnerApp\Ai\OwnerIntentInterpreter::class, \App\Library\OwnerApp\Ai\OwnerAssistant::class);

            if (interface_exists(\App\Library\Assistant\Owner\OwnerAction::class)) {
                foreach (\App\Library\OwnerApp\Actions\OwnerActionCatalog::KEYS as $key) {
                    $this->app->bind('owner.grove.' . $key, fn () => new \App\Library\OwnerApp\Grove\GroveOwnerAction($key));
                    $this->app->tag('owner.grove.' . $key, \App\Library\Assistant\Owner\OwnerAction::TAG);
                }
            }

            // MotionGrove Mobile push: Expo in production; every test rebinds a fake.
            $this->app->bind(\App\Library\Mobile\Push\MobilePushTransport::class, \App\Library\Mobile\Push\ExpoPushTransport::class);

            // SEO Keyword Rank Tracking V1 — the paid SERP provider boundary and
            // the Search Console seam. Tests rebind SeoRankProvider to
            // FakeSeoRankProvider; nothing else depends on a vendor class.
            $this->app->singleton(\App\Library\Seo\Rank\Provider\SeoRankProvider::class, \App\Library\Seo\Rank\Provider\DataForSeoRankProvider::class);
            $this->app->singleton(\App\Library\AgencySeo\Geo\GeoRankProvider::class, \App\Library\AgencySeo\Geo\DataForSeoGeoProvider::class);
            $this->app->singleton(\App\Library\Seo\Rank\SeoSearchConsoleReader::class, \App\Library\AgencySeo\Google\StoredSearchConsoleReader::class);
            $this->app->bind(\App\Library\AgencySeo\Google\GoogleSeoClient::class, \App\Library\AgencySeo\Google\HttpGoogleSeoClient::class);
            $this->app->bind(\App\Library\AgencySeo\Research\KeywordDataProvider::class, \App\Library\AgencySeo\Research\DataForSeoKeywordProvider::class);
            $this->app->bind(\App\Library\AgencySeo\Gbp\GbpProfileClient::class, \App\Library\AgencySeo\Gbp\HttpGbpProfileClient::class);

            // Customer Experience Slice 3 §4.13 step 4 — the default
            // messaging-adapter binding, behind the adapter's own
            // fail-closed constructor check.
            //
            // This is deliberately a `bind()` rather than an entry in the
            // repository map below, because it must NOT be resolved eagerly
            // or shared: TelnyxMessagingAdapter's constructor throws
            // MessagingProviderNotConfiguredException when the platform kill
            // switch is off or a credential is absent, and that refusal has
            // to happen at the moment of use, on the caller's terms, not at
            // container-build time for every request in the application.
            //
            // Without this line `app(MessagingProviderAdapter::class)` cannot
            // resolve at all in production — the interface has no concrete
            // default — while every test that binds FakeMessagingAdapter
            // masks the gap. T-PROV's real-binding assertion is what caught
            // that.
            $this->app->bind(
                \App\Library\Messaging\Contracts\MessagingProviderAdapter::class,
                \App\Library\Messaging\TelnyxMessagingAdapter::class,
            );

            // Text messaging setup/number/compliance hub — the same
            // fail-closed-constructor discipline, for the separate
            // number-provisioning/registration boundary.
            $this->app->bind(
                \App\Library\Messaging\Contracts\MessagingProvisioningAdapter::class,
                \App\Library\Messaging\TelnyxProvisioningAdapter::class,
            );

            // Implementation Contract 17 §4.2/§12.D — the lane-B Stripe
            // Connect boundary. Deliberately a SECOND gateway, unrelated to
            // App\Library\Usage's lane-D platform gateway: lane B charges the
            // end customer on the BUSINESS's own connected account, which is
            // exactly what routing it through the platform's account would
            // violate. Bound fail-closed: the implementation's constructor
            // refuses a missing or malformed platform key.
            $this->app->bind(
                \App\Library\Payments\StripeConnectGateway::class,
                \App\Library\Payments\StripeApiConnectGateway::class,
            );

            // Implementation Contract 21 §5 — the lane-A platform-subscription
            // boundary. A THIRD gateway, and deliberately so: lane B charges
            // an end customer on the BUSINESS's connected account, lane D
            // funds a usage wallet for an EffectivePayer, and neither models
            // "the Workspace owner pays the Platform Owner for the software".
            // Direct, first-party charges only — this implementation never
            // sends a Stripe-Account header.
            $this->app->bind(
                \App\Library\PlatformBilling\PlatformStripeGateway::class,
                \App\Library\PlatformBilling\StripeApiPlatformGateway::class,
            );

            // Lane C §C4 — the Agency SaaS boundary, and the FOURTH gateway.
            // Lane B charges an end customer on a BUSINESS's connected
            // account; this charges an Agency's CLIENT on the AGENCY's
            // connected account. The same provider, a different economic
            // relationship, and Addendum §12 keeps them apart. Every revenue
            // call here carries `Stripe-Account`, and none carries a platform
            // fee.
            $this->app->bind(
                \App\Library\AgencyBilling\AgencyStripeGateway::class,
                \App\Library\AgencyBilling\StripeApiAgencyGateway::class,
            );

            // White Label: unauthenticated screens resolve an Agency brand from a VERIFIED app domain host only.
            $this->app->bind(
                \App\Library\Branding\AgencyBrandSource::class,
                \App\Library\Branding\DatabaseAgencyBrandSource::class,
            );

            $bindings = [
                UserRepository::class           => EloquentUserRepository::class,
                AccountRepository::class        => EloquentAccountRepository::class,
                RoleRepository::class           => EloquentRoleRepository::class,
                CustomerRepository::class       => EloquentCustomerRepository::class,
                CurrencyRepository::class       => EloquentCurrencyRepository::class,
                SendingServerRepository::class  => EloquentSendingServerRepository::class,
                PlanRepository::class           => EloquentPlanRepository::class,
                KeywordRepository::class        => EloquentKeywordRepository::class,
                SenderIDRepository::class       => EloquentSenderIDRepository::class,
                SettingsRepository::class       => EloquentSettingsRepository::class,
                LanguageRepository::class       => EloquentLanguageRepository::class,
                SubscriptionRepository::class   => EloquentSubscriptionRepository::class,
                PhoneNumberRepository::class    => EloquentPhoneNumberRepository::class,
                TemplateTagsRepository::class   => EloquentTemplateTagsRepository::class,
                BlacklistsRepository::class     => EloquentBlacklistsRepository::class,
                SpamWordRepository::class       => EloquentSpamWordRepository::class,
                ContactsRepository::class       => EloquentContactsRepository::class,
                TemplatesRepository::class      => EloquentTemplatesRepository::class,
                CampaignRepository::class       => EloquentCampaignRepository::class,
                CountriesRepository::class      => EloquentCountriesRepository::class,
                AutomationsRepository::class    => EloquentAutomationsRepository::class,
                AnnouncementsRepository::class  => EloquentAnnouncementsRepository::class,
                BlockSenderIDdRepository::class => EloquentBlockSenderIDRepository::class,
                SubAccountRepository::class     => EloquentSubAccountRepository::class,
                BusinessRepository::class       => EloquentBusinessRepository::class,
                BusinessLocationRepository::class => EloquentBusinessLocationRepository::class,
                BusinessServiceRepository::class  => EloquentBusinessServiceRepository::class,
                CustomerOnboardingRepository::class => EloquentCustomerOnboardingRepository::class,
                OpportunityRunRepository::class => EloquentOpportunityRunRepository::class,
                \App\Repositories\Contracts\OpportunityProducerDispatchRepository::class => \App\Repositories\Eloquent\EloquentOpportunityProducerDispatchRepository::class,
                OpportunityRepository::class => EloquentOpportunityRepository::class,
                OpportunityRunCandidateRepository::class => EloquentOpportunityRunCandidateRepository::class,
                OpportunityActionExecutionRepository::class => EloquentOpportunityActionExecutionRepository::class,
                OpportunityTransitionRepository::class => EloquentOpportunityTransitionRepository::class,
                WorkspaceRepository::class => EloquentWorkspaceRepository::class,
                WorkspaceMembershipRepository::class => EloquentWorkspaceMembershipRepository::class,
                WorkspaceMembershipBusinessRepository::class => EloquentWorkspaceMembershipBusinessRepository::class,
                // Implementation Contract 02 (Location ACL Foundation) §12.
                WorkspaceMembershipLocationRepository::class => EloquentWorkspaceMembershipLocationRepository::class,
                // Contact Tags foundation §3.
                \App\Repositories\Contracts\TagRepository::class => \App\Repositories\Eloquent\EloquentTagRepository::class,
                \App\Repositories\Contracts\ContactTagRepository::class => \App\Repositories\Eloquent\EloquentContactTagRepository::class,
                WorkspaceTransitionRepository::class => EloquentWorkspaceTransitionRepository::class,
                \App\Repositories\Contracts\AgencyClientWorkspaceRelationshipRepository::class => \App\Repositories\Eloquent\EloquentAgencyClientWorkspaceRelationshipRepository::class,
                // Implementation Contract 07 (Client Workspace Provisioning) §12.
                \App\Repositories\Contracts\ClientWorkspaceInvitationRepository::class => \App\Repositories\Eloquent\EloquentClientWorkspaceInvitationRepository::class,
                \App\Repositories\Contracts\WorkspacePlanCatalogRepository::class => \App\Repositories\Eloquent\EloquentWorkspacePlanCatalogRepository::class,
                \App\Repositories\Contracts\WorkspacePlanCatalogPricingChangeRepository::class => \App\Repositories\Eloquent\EloquentWorkspacePlanCatalogPricingChangeRepository::class,
                \App\Repositories\Contracts\WorkspacePlanFeatureRepository::class => \App\Repositories\Eloquent\EloquentWorkspacePlanFeatureRepository::class,
                \App\Repositories\Contracts\WorkspacePlanAssignmentRepository::class => \App\Repositories\Eloquent\EloquentWorkspacePlanAssignmentRepository::class,
                \App\Repositories\Contracts\WorkspaceEntitlementOverrideRepository::class => \App\Repositories\Eloquent\EloquentWorkspaceEntitlementOverrideRepository::class,
                \App\Repositories\Contracts\BusinessFeatureToggleRepository::class => \App\Repositories\Eloquent\EloquentBusinessFeatureToggleRepository::class,
                \App\Repositories\Contracts\WorkspaceEntitlementTransitionRepository::class => \App\Repositories\Eloquent\EloquentWorkspaceEntitlementTransitionRepository::class,
                \App\Repositories\Contracts\BusinessUsageWalletRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageWalletRepository::class,
                // Customer Experience Slice 3 §4.8 — RFC-005's additive,
                // measurement-only repository; the sole writer of
                // business_usage_measurements.
                \App\Repositories\Contracts\BusinessUsageMeasurementRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageMeasurementRepository::class,
                \App\Repositories\Contracts\BusinessUsageRateRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageRateRepository::class,
                \App\Repositories\Contracts\BusinessUsageRateActivationRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageRateActivationRepository::class,
                \App\Repositories\Contracts\PlatformFeatureUsageClassificationRepository::class => \App\Repositories\Eloquent\EloquentPlatformFeatureUsageClassificationRepository::class,
                \App\Repositories\Contracts\PlatformFeatureUsageClassificationTransitionRepository::class => \App\Repositories\Eloquent\EloquentPlatformFeatureUsageClassificationTransitionRepository::class,
                \App\Repositories\Contracts\UsageMeterRepository::class => \App\Repositories\Eloquent\EloquentUsageMeterRepository::class,
                \App\Repositories\Contracts\UsageMeterTransitionRepository::class => \App\Repositories\Eloquent\EloquentUsageMeterTransitionRepository::class,
                \App\Repositories\Contracts\BusinessUsageReservationRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageReservationRepository::class,
                \App\Repositories\Contracts\BusinessUsageLedgerEntryRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageLedgerEntryRepository::class,
                \App\Library\Entitlement\Contracts\UsageAuthorizationGateway::class => \App\Library\Entitlement\RealUsageAuthorizationGateway::class,
                \App\Repositories\Contracts\BusinessFeatureUsageLimitRepository::class => \App\Repositories\Eloquent\EloquentBusinessFeatureUsageLimitRepository::class,
                \App\Repositories\Contracts\PlatformFeatureUsageSafetyLimitRepository::class => \App\Repositories\Eloquent\EloquentPlatformFeatureUsageSafetyLimitRepository::class,
                \App\Repositories\Contracts\BusinessUsageLimitTransitionRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageLimitTransitionRepository::class,
                \App\Repositories\Contracts\BusinessUsageWalletBillingStatusTransitionRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageWalletBillingStatusTransitionRepository::class,
                \App\Repositories\Contracts\BusinessBillingContactRepository::class => \App\Repositories\Eloquent\EloquentBusinessBillingContactRepository::class,
                \App\Repositories\Contracts\BusinessPayerAssignmentRepository::class => \App\Repositories\Eloquent\EloquentBusinessPayerAssignmentRepository::class,
                \App\Repositories\Contracts\BusinessPayerTransitionRepository::class => \App\Repositories\Eloquent\EloquentBusinessPayerTransitionRepository::class,
                \App\Repositories\Contracts\PaymentProviderCustomerRepository::class => \App\Repositories\Eloquent\EloquentPaymentProviderCustomerRepository::class,
                \App\Repositories\Contracts\BusinessPaymentInstrumentRepository::class => \App\Repositories\Eloquent\EloquentBusinessPaymentInstrumentRepository::class,
                \App\Repositories\Contracts\BusinessFundingAttemptRepository::class => \App\Repositories\Eloquent\EloquentBusinessFundingAttemptRepository::class,
                \App\Repositories\Contracts\BusinessFundingAttemptTransitionRepository::class => \App\Repositories\Eloquent\EloquentBusinessFundingAttemptTransitionRepository::class,
                \App\Repositories\Contracts\PaymentProviderEventRepository::class => \App\Repositories\Eloquent\EloquentPaymentProviderEventRepository::class,
                \App\Library\Usage\Contracts\PaymentProviderGateway::class => \App\Library\Usage\StripePaymentProviderGateway::class,
                \App\Repositories\Contracts\AdditionalBusinessSlotAgreementRepository::class => \App\Repositories\Eloquent\EloquentAdditionalBusinessSlotAgreementRepository::class,
                \App\Repositories\Contracts\AdditionalBusinessSlotAgreementTransitionRepository::class => \App\Repositories\Eloquent\EloquentAdditionalBusinessSlotAgreementTransitionRepository::class,
                \App\Repositories\Contracts\AdditionalBusinessSlotRenewalChargeRepository::class => \App\Repositories\Eloquent\EloquentAdditionalBusinessSlotRenewalChargeRepository::class,
                \App\Repositories\Contracts\AdditionalBusinessSlotRenewalChargeTransitionRepository::class => \App\Repositories\Eloquent\EloquentAdditionalBusinessSlotRenewalChargeTransitionRepository::class,
                \App\Repositories\Contracts\BusinessUsageAddonCatalogRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageAddonCatalogRepository::class,
                \App\Repositories\Contracts\BusinessUsageAddonPurchaseRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageAddonPurchaseRepository::class,
                \App\Repositories\Contracts\BusinessUsageAddonPurchaseTransitionRepository::class => \App\Repositories\Eloquent\EloquentBusinessUsageAddonPurchaseTransitionRepository::class,
                \App\Repositories\Contracts\BusinessBillingReceiptRepository::class => \App\Repositories\Eloquent\EloquentBusinessBillingReceiptRepository::class,
                \App\Repositories\Contracts\PlatformThemePresetRepository::class => \App\Repositories\Eloquent\EloquentPlatformThemePresetRepository::class,
                \App\Repositories\Contracts\PlatformThemeFontRepository::class => \App\Repositories\Eloquent\EloquentPlatformThemeFontRepository::class,
                \App\Library\AgencyProspecting\Contracts\AgencyProspectingAiClient::class => \App\Library\AgencyProspecting\OpenAiAgencyProspectingClient::class,
                \App\Library\AgencyProspecting\Contracts\AgencyProspectingMessageSender::class => \App\Library\AgencyProspecting\ProviderAgencyProspectingMessageSender::class,
                // Unified Business Home and COO Decision Engine Contract
                // §13 (slice AI-1). The one provider seam every AiGateway
                // call resolves; tests swap FakeAiCompletionClient in via
                // app()->instance(), exactly as the patterns above.
                \App\Library\Ai\Contracts\AiCompletionClient::class => \App\Library\Ai\Providers\OpenAiCompletionClient::class,
                // Google Business Profile Slice A (contract §30.14). The
                // provider seam is bound to the READ-ONLY HTTP client;
                // tests swap FakeGoogleBusinessProfileReadClient in via
                // app()->instance(), exactly as the Usage and
                // AgencyProspecting suites do.
                \App\Library\GoogleBusinessProfile\Contracts\GoogleBusinessProfileReadClient::class => \App\Library\GoogleBusinessProfile\HttpGoogleBusinessProfileReadClient::class,
                // Google publishing queue: a SEPARATE seam, so the Slice A read client stays read-only.
                \App\Library\GbpPublishing\Contracts\GbpPublishingClient::class => \App\Library\GbpPublishing\HttpGbpPublishingClient::class,
                \App\Repositories\Contracts\BusinessGoogleConnectionRepository::class => \App\Repositories\Eloquent\EloquentBusinessGoogleConnectionRepository::class,
                \App\Repositories\Contracts\BusinessGoogleLocationRepository::class => \App\Repositories\Eloquent\EloquentBusinessGoogleLocationRepository::class,
                \App\Repositories\Contracts\BusinessGoogleOperationRepository::class => \App\Repositories\Eloquent\EloquentBusinessGoogleOperationRepository::class,

                // Automations V2 runtime core. V2-0 declared these interfaces so
                // the runtime, trigger, action and HTTP lanes could be built in
                // parallel; this is where the runtime lane supplies them.
                \App\Library\Automation\Workflow\Contracts\EnrollmentService::class => \App\Library\Automation\Workflow\Runtime\WorkflowEnrollmentService::class,
                \App\Library\Automation\Workflow\Contracts\WorkflowLifecycle::class => \App\Library\Automation\Workflow\Runtime\WorkflowLifecycleService::class,
            ];

            foreach ($bindings as $interface => $implementation) {
                $this->app->bind($interface, $implementation);
            }

            // Automations V2 §5.2 — the step-executor registry MUST be a
            // singleton: each slice registers its own node types into it, and a
            // per-resolution binding would hand the advancer an empty registry
            // that silently refuses to run every step.
            //
            // This slice owns the two structural executors. The wait and If/Else
            // executors arrive with their slice, and the action executors with
            // theirs, each adding one register() call here and nothing else.
            $this->app->singleton(
                \App\Library\Automation\Workflow\Runtime\NodeExecutorRegistry::class,
                function ($app): \App\Library\Automation\Workflow\Runtime\NodeExecutorRegistry {
                    $registry = new \App\Library\Automation\Workflow\Runtime\NodeExecutorRegistry();

                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\TriggerNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\EndNodeExecutor::class));

                    // V2-B action executors. Purely additive, exactly as the
                    // note above anticipated: three register() calls and
                    // nothing else. Wait and If/Else still have no executor,
                    // so the advancer continues to HOLD those steps rather
                    // than skip them, until their own slice ships.
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\SendSmsNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\UpdateContactFieldNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\InternalNotificationNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\CallMeThenCallLeadNodeExecutor::class));

                    // V2 logic runtime. With these two the registry is complete:
                    // every node type WorkflowNodeType declares now has an
                    // executor, so the advancer's "hold a step with no executor"
                    // path stops being reachable in normal operation — it stays
                    // as the guard it always was, not as a shipping gap.
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\WaitNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\IfElseNodeExecutor::class));

                    // Merged-foundation actions: each calls its owning domain's
                    // canonical seam (Business Email's sender, TagManager).
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\SendEmailNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\AddTagNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\RemoveTagNodeExecutor::class));

                    // Cross-domain actions: each calls its owning domain's canonical
                    // seam (CRM service, Calendar's public page, Forms' deployment
                    // link, DocumentManager) and none reaches a provider itself.
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\MoveOpportunityNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\SendBookingLinkNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\SendFormNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\SendQuestionnaireNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\CreateSendProposalNodeExecutor::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Executors\RequestPaymentNodeExecutor::class));

                    return $registry;
                },
            );

            // Automations V2-C — which source feeds which trigger. The same
            // per-lane registration shape as the executor registry above: this
            // slice registers the three sources it owns, and V2-F's
            // message-received source adds one more line here.
            $this->app->singleton(
                \App\Library\Automation\Workflow\Triggers\TriggerSourceRegistry::class,
                function ($app): \App\Library\Automation\Workflow\Triggers\TriggerSourceRegistry {
                    $registry = new \App\Library\Automation\Workflow\Triggers\TriggerSourceRegistry();

                    $registry->register($app->make(\App\Library\Automation\Workflow\Triggers\ContactCreatedTriggerSource::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Triggers\DateReachedTriggerSource::class));
                    $registry->register($app->make(\App\Library\Automation\Workflow\Triggers\ManualEnrollmentTriggerSource::class));

                    // Automations V2-F — the one line the note above anticipated.
                    $registry->register($app->make(\App\Library\Automation\Workflow\Triggers\MessageReceivedTriggerSource::class));

                    // CRM sales opportunities — one source instance per trigger
                    // type, so registry and enum still agree one-to-one.
                    foreach ([
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::OpportunityCreated,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::OpportunityStageChanged,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::OpportunityWon,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::OpportunityLost,
                    ] as $crmTrigger) {
                        $registry->register($app->make(
                            \App\Library\Automation\Workflow\Triggers\CrmOpportunityTriggerSource::class,
                            ['triggerType' => $crmTrigger],
                        ));
                    }

                    // Merged foundations — Contact Tags, Forms and Calendar
                    // appointments, one source instance per trigger type so the
                    // registry and the enum still agree one-to-one.
                    foreach ([
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::ContactTagAdded,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::ContactTagRemoved,
                    ] as $tagTrigger) {
                        $registry->register($app->make(
                            \App\Library\Automation\Workflow\Triggers\ContactTagTriggerSource::class,
                            ['triggerType' => $tagTrigger],
                        ));
                    }

                    foreach ([
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::FormSubmitted,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::QuestionnaireSubmitted,
                    ] as $formTrigger) {
                        $registry->register($app->make(
                            \App\Library\Automation\Workflow\Triggers\FormSubmittedTriggerSource::class,
                            ['triggerType' => $formTrigger],
                        ));
                    }

                    // Documents and payments — one source instance per trigger type.
                    foreach ([
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::DocumentSent,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::DocumentSigned,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::PaymentSucceeded,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::PaymentFailed,
                    ] as $documentTrigger) {
                        $registry->register($app->make(
                            \App\Library\Automation\Workflow\Triggers\DocumentTriggerSource::class,
                            ['triggerType' => $documentTrigger],
                        ));
                    }

                    foreach ([
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::AppointmentScheduled,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::AppointmentCancelled,
                        \App\Enums\Automation\Workflow\WorkflowTriggerType::AppointmentRescheduled,
                    ] as $appointmentTrigger) {
                        $registry->register($app->make(
                            \App\Library\Automation\Workflow\Triggers\AppointmentTriggerSource::class,
                            ['triggerType' => $appointmentTrigger],
                        ));
                    }

                    return $registry;
                },
            );

            // Automations V2-F §10.1 — MUST be a singleton. SendSmsNodeExecutor
            // opens the send scope on it, and the Reports model's creating hook
            // — a separately resolved object — reads the same instance. A
            // per-resolution binding would hand the hook an empty context and
            // every automation send would go out unmarked.
            $this->app->singleton(\App\Library\Automation\Workflow\Runtime\AutomationSendContext::class);

            // Google Business Profile Slice A (correction pass item 6).
            // The call budget MUST be a singleton: withinOperation() sets
            // the reservation context on it, and the provider client — a
            // separately resolved object — calls reserve() on the same
            // instance. A per-resolution binding would give the client a
            // context-free copy and every reservation would fail closed.
            $this->app->singleton(\App\Library\GoogleBusinessProfile\GoogleBusinessProfileCallBudget::class);

            // Google Ads Module V1 (contract 23 §2 / §5). The call budget is a
            // singleton for the same reason as the GBP one above. The three
            // provider interfaces resolve to the real HTTP clients, or — only
            // when GOOGLE_ADS_DRIVER=fake, which GoogleAdsConfig refuses in
            // production — to ONE shared FakeGoogleAdsClient preloaded with the
            // deterministic PhotoBoothFixture (so auth, read and mutation see the
            // same in-memory provider). Tests may still swap their own instance in
            // via app()->instance(), exactly like the GBP suites.
            $this->app->singleton(\App\Library\GoogleAds\GoogleAdsConfig::class);
            $this->app->singleton(\App\Library\GoogleAds\GoogleAdsCallBudget::class);
            $this->app->singleton(\App\Library\GoogleAds\FakeGoogleAdsClient::class, fn ($app) => (new \App\Library\GoogleAds\FakeGoogleAdsClient(
                $app->make(\App\Library\GoogleAds\GoogleAdsCallBudget::class),
                $app->make(\App\Library\GoogleAds\GoogleAdsConfig::class),
            ))->usePhotoBoothFixture());

            foreach ([
                \App\Library\GoogleAds\Contracts\GoogleAdsAuthClient::class => \App\Library\GoogleAds\HttpGoogleAdsAuthClient::class,
                \App\Library\GoogleAds\Contracts\GoogleAdsReadClient::class => \App\Library\GoogleAds\HttpGoogleAdsReadClient::class,
                \App\Library\GoogleAds\Contracts\GoogleAdsMutationClient::class => \App\Library\GoogleAds\HttpGoogleAdsMutationClient::class,
            ] as $contract => $http) {
                $this->app->bind($contract, fn ($app) => $app->make(\App\Library\GoogleAds\GoogleAdsConfig::class)->driver() === \App\Library\GoogleAds\GoogleAdsConfig::DRIVER_FAKE
                    ? $app->make(\App\Library\GoogleAds\FakeGoogleAdsClient::class)
                    : $app->make($http));
            }

            // Sync observers: unknown (ambiguous) mutations are reconciled
            // against freshly synced Google state, never replayed.
            $this->app->tag(
                [\App\Library\GoogleAds\Mutations\ReconcileMutationsAfterSync::class],
                \App\Library\GoogleAds\Sync\GoogleAdsSyncCoordinator::OBSERVER_TAG,
            );

            // Meta Ads Module V1 (contract 24 §6 / §14). Same shape as the Google
            // Ads block above: a singleton call budget that IS the call counter
            // every Meta client reserves through, and the three provider
            // interfaces resolving to the real HTTP clients or — only when
            // META_ADS_DRIVER=fake, which MetaAdsConfig refuses in production —
            // to ONE shared FakeMetaClient preloaded with the Photo Booth fixture.
            $this->app->singleton(\App\Library\MetaAds\MetaAdsConfig::class);
            $this->app->singleton(\App\Library\MetaAds\MetaAdsCallBudget::class);
            $this->app->bind(
                \App\Library\MetaAds\Contracts\MetaAdsCallCounter::class,
                fn ($app) => $app->make(\App\Library\MetaAds\MetaAdsCallBudget::class),
            );
            $this->app->singleton(\App\Library\MetaAds\FakeMetaClient::class, fn ($app) => (new \App\Library\MetaAds\FakeMetaClient(
                $app->make(\App\Library\MetaAds\MetaAdsCallBudget::class),
                $app->make(\App\Library\MetaAds\MetaAdsConfig::class),
            ))->usePhotoBoothFixture());

            foreach ([
                \App\Library\MetaAds\Contracts\MetaAuthClient::class => \App\Library\MetaAds\HttpMetaAuthClient::class,
                \App\Library\MetaAds\Contracts\MetaReadClient::class => \App\Library\MetaAds\HttpMetaReadClient::class,
                \App\Library\MetaAds\Contracts\MetaMutationClient::class => \App\Library\MetaAds\HttpMetaMutationClient::class,
            ] as $contract => $http) {
                $this->app->bind($contract, fn ($app) => $app->make(\App\Library\MetaAds\MetaAdsConfig::class)->driver() === \App\Library\MetaAds\MetaAdsConfig::DRIVER_FAKE
                    ? $app->make(\App\Library\MetaAds\FakeMetaClient::class)
                    : $app->make($http));
            }

            // Meta sync observers: unknown (ambiguous) pause/resume mutations
            // are reconciled against freshly synced Meta state, never replayed.
            $this->app->tag(
                [\App\Library\MetaAds\Mutations\ReconcileMetaMutationsAfterSync::class],
                \App\Library\MetaAds\Sync\MetaAdsSyncCoordinator::OBSERVER_TAG,
            );

            // Conversations — the contact activity timeline. Its sources, in
            // merge order, and the contact panel's optional sections (none
            // registered yet). Email, forms, invoices, payments, bookings or a
            // CRM opportunity summary join by tagging their own class here; the
            // Conversations screen itself does not change.
            $this->app->tag([
                \App\Library\Timeline\Sources\ConversationMessagesSource::class,
                \App\Library\Timeline\Sources\AttributedOutboundMessagesSource::class,
                // Unified inbox — the Contact's email, interleaved with their SMS (safe Contact match only).
                \App\Library\Timeline\Sources\BusinessEmailMessagesSource::class,
                \App\Library\Timeline\Sources\AutomationActivitySource::class,
                \App\Library\Timeline\Sources\ContactRecordSource::class,
                // Manual edits to the contact's name, email, phone and group (append-only rows).
                \App\Library\Timeline\Sources\ContactEditActivitySource::class,
                // Implementation Contract 17 §12.G — Payments & Contracts joins
                // the timeline the same way every other domain has: by
                // implementing TimelineSource and being tagged here. The
                // Conversations screen itself does not change.
                \App\Library\Timeline\Sources\DocumentActivitySource::class,
                // Forms V1 (§16) — a Contact's form submissions.
                \App\Library\Timeline\Sources\FormSubmissionActivitySource::class,
                // Historical email/calls/notes/activity imported from another system (read-only).
                \App\Library\Timeline\Sources\ImportedHistorySource::class,
                \App\Library\Timeline\Sources\ContactTasksSource::class,
            ], \App\Library\Timeline\ContactActivityTimeline::SOURCES_TAG);

            $this->app->bind(\App\Library\Timeline\ContactActivityTimeline::class, fn ($app) => new \App\Library\Timeline\ContactActivityTimeline(
                $app->tagged(\App\Library\Timeline\ContactActivityTimeline::SOURCES_TAG),
            ));

            $this->app->tag([\App\Library\AgencyOutreach\OutreachConversationContextSection::class], \App\Library\Conversations\ConversationContextReader::SECTIONS_TAG);
            $this->app->bind(\App\Library\Conversations\ConversationContextReader::class, fn ($app) => new \App\Library\Conversations\ConversationContextReader(
                $app->make(\App\Library\Contacts\ContactDirectory::class),
                $app->tagged(\App\Library\Conversations\ConversationContextReader::SECTIONS_TAG),
            ));

            // CRM Opportunities — one registry of internal Business Templates per
            // container, so a template registered once is the one every applier
            // and controller sees.
            $this->app->singleton(\App\Library\Crm\Templates\BusinessTemplateRegistry::class);

            // Niche Blueprint (Contract 20 §10) — one registry of component
            // adapters per container, so an adapter registered once is the one
            // every publisher and installer sees.
            //
            // Sub-slice D — the first real adapter. Purely additive, exactly
            // as the Sub-slice A/C note above anticipated: a new class plus
            // this one registration line, touching no existing adapter and
            // no installer code (§11 rule 3). Each future
            // Calendar/Packages/Proposal/Forms adapter adds one more
            // register() call here and nothing else.
            $this->app->singleton(
                \App\Library\NicheBlueprint\Adapters\BlueprintComponentAdapterRegistry::class,
                function ($app): \App\Library\NicheBlueprint\Adapters\BlueprintComponentAdapterRegistry {
                    $registry = new \App\Library\NicheBlueprint\Adapters\BlueprintComponentAdapterRegistry();

                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\CrmPipelineComponentAdapter::class));

                    // 17B §6b — reference-only Proposal/Contract template recommendation.
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\DocumentTemplateComponentAdapter::class));

                    // Niche Blueprint V2 — one line per component type.
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\TagSetComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\CustomFieldComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\AutomationWorkflowComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\FormComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\BookingTypeComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\PackageTemplateComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\WebsiteConfigComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\SeoStrategyComponentAdapter::class));
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\CitationRecommendationsComponentAdapter::class));

                    // Acquisition Purpose V1 — one goal (pipeline + form + economics questions) per component.
                    $registry->register($app->make(\App\Library\NicheBlueprint\Adapters\AcquisitionPurposeComponentAdapter::class));

                    return $registry;
                },
            );

            $this->app->singleton(HookManager::class, fn() => new HookManager());

            // Acquisition Purpose + Ads Decisioning V1 — the decision thresholds, read once from config/ads_decisions.php.
            $this->app->singleton(\App\Library\Ads\Decisions\AdsDecisionPolicy::class, fn () => \App\Library\Ads\Decisions\AdsDecisionPolicy::fromConfig());

            // External Website Audit Mode V1 — the crawler's limits, and its DNS + transport. driver=fake serves a
            // built-in fixture site (tests and browser acceptance only) and is refused in production, exactly like
            // the Google and Meta Ads fake drivers.
            $this->app->singleton(\App\Library\ExternalSite\ExternalSiteConfig::class, fn () => \App\Library\ExternalSite\ExternalSiteConfig::fromConfig());
            $this->app->singleton(\App\Library\ExternalSite\Fixtures\FixtureHostResolver::class);
            $this->app->singleton(\App\Library\ExternalSite\Fixtures\FixtureExternalSiteTransport::class);
            $this->app->bind(\App\Library\ExternalSite\HostResolver::class, function ($app) {
                if ($app->make(\App\Library\ExternalSite\ExternalSiteConfig::class)->driver() === 'fake') {
                    if ($app->isProduction()) {
                        throw new \RuntimeException('EXTERNAL_SITE_AUDIT_DRIVER=fake is not allowed in production.');
                    }

                    return $app->make(\App\Library\ExternalSite\Fixtures\FixtureHostResolver::class);
                }

                return new \App\Library\ExternalSite\DnsHostResolver();
            });
            $this->app->bind(\App\Library\ExternalSite\ExternalSiteTransport::class, function ($app) {
                if ($app->make(\App\Library\ExternalSite\ExternalSiteConfig::class)->driver() === 'fake') {
                    if ($app->isProduction()) {
                        throw new \RuntimeException('EXTERNAL_SITE_AUDIT_DRIVER=fake is not allowed in production.');
                    }

                    return $app->make(\App\Library\ExternalSite\Fixtures\FixtureExternalSiteTransport::class);
                }

                return new \App\Library\ExternalSite\CurlExternalSiteTransport();
            });
        }

        /**
         * Bootstrap services.
         * @throws Exception
         */
        public function boot()
        {
            Schema::defaultStringLength(191);

            // External Website Audit Mode V1 — a Business whose primary website is external is re-checked when its
            // website address changes, from ANY edit surface (Website settings or the Business profile). The crawl
            // manager keeps this bounded (one active crawl per Business) and never takes a URL from the request.
            \App\Models\Business::updated(function (\App\Models\Business $business): void {
                if (! $business->wasChanged('website_url') || (string) $business->getAttribute('website_mode') !== 'external') {
                    return;
                }

                try {
                    app(\App\Library\ExternalSite\ExternalSiteCrawlManager::class)->request($business, 'url_change');
                } catch (\Throwable) {
                    // Nothing to crawl (cleared or invalid address): the Website screens explain it.
                }
            });

            // Blueprint Safety Mode — the Blueprint Workspace may never reach the
            // outside world. One flag (BlueprintMode), enforced at the generic
            // choke points here and by BlueprintSafetyGuard::check() at the
            // domain ones. A no-op unless the mode is active.
            $this->app->singleton(\App\Library\NicheBlueprint\Safety\BlueprintMode::class);
            \Illuminate\Support\Facades\Event::listen(
                \Illuminate\Mail\Events\MessageSending::class,
                fn () => \App\Library\NicheBlueprint\Safety\BlueprintSafetyGuard::check('email_send'),
            );
            \Illuminate\Support\Facades\Event::listen(
                \Illuminate\Notifications\Events\NotificationSending::class,
                fn () => \App\Library\NicheBlueprint\Safety\BlueprintSafetyGuard::check('notification_send'),
            );
            \Illuminate\Support\Facades\Http::globalRequestMiddleware(function ($request) {
                \App\Library\NicheBlueprint\Safety\BlueprintSafetyGuard::check('http_request');

                return $request;
            });

            // Website V1 final — the template-driven public layout's header,
            // navigation, CTA and brand tokens (preview, platform path and
            // custom domain all render this one view).
            \Illuminate\Support\Facades\View::composer('public.website.page', \App\Http\View\Composers\WebsitePageComposer::class);

            // Force HTTPS if enabled
            if (config('app.url_force_https') === true) {
                URL::forceScheme('https');
            }

            // Polymorphic relations
            Relation::morphMap([
                'user'     => User::class,
                'customer' => Customer::class,
                'admin'    => Admin::class,
            ]);

            // Null cache driver
            Cache::extend('none', fn() => Cache::repository(new NullStore()));

            // Where like macro
            Builder::macro('whereLike', function ($attributes, string $searchTerm) {
                $this->where(function (Builder $query) use ($attributes, $searchTerm) {
                    foreach (array_wrap($attributes) as $attribute) {
                        $query->orWhere(function ($q) use ($attribute, $searchTerm) {
                            if (str_contains($attribute, '.')) {
                                [$rel, $col] = explode('.', $attribute);
                                $q->whereHas($rel, fn($r) => $r->where($col, 'LIKE', "%{$searchTerm}%"));
                            } else {
                                $q->where($attribute, 'LIKE', "%{$searchTerm}%");
                            }
                        });
                    }
                });

                return $this;
            });

            // Custom notification channel
            Notification::extend('sms', fn() => new SMSChannel());

            // Customer Experience Slice 1B (contract §5.5 "Exit"): logging out
            // ends any open View-as-client session and audits the end.
            Event::listen(Logout::class, function (Logout $event): void {
                if ($event->user !== null && isset($event->user->id)) {
                    $this->app->make(ViewAsManager::class)
                        ->endAllForActor((int) $event->user->id, ViewAsSession::END_REASON_LOGOUT);
                }
            });

            // Allow some routes during maintenance
            PreventRequestsDuringMaintenance::except([
                'maintenance/notify',
                'maintenance/notify/*',
            ]);
        }

    }
