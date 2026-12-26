<?php

//Customer Module

    /*
    |--------------------------------------------------------------------------
    | Chat F — Customer Account Access Gate
    |--------------------------------------------------------------------------
    |
    | Workspace-agnostic on purpose: CustomerAccountAccessGate resolves the
    | current Workspace itself (route {workspaceUid} when present, else the
    | resolved CustomerContext's frame Workspace) and this route's own
    | controller re-resolves the same decision independently — see
    | AccountLockedController's docblock.
    */

    Route::get('account-locked', 'AccountLockedController@show')->name('account-locked.show');

    // Platform Automations / Announcements, customer side: mark one's own in-app notice
    // read and dismiss one's own banner. Each acts only on the signed-in user's rows.
    Route::get('platform-notices', 'PlatformNoticeController@feed')->middleware('throttle:60,1')->name('platform-notices.feed');
    Route::post('platform-notices/{notice}/read', 'PlatformNoticeController@read')
        ->whereUuid('notice')->middleware('throttle:60,1')->name('platform-notices.read');
    Route::post('platform-announcements/{announcement}/dismiss', 'PlatformNoticeController@dismiss')
        ->whereUuid('announcement')->middleware('throttle:60,1')->name('platform-announcements.dismiss');

    /*
    |--------------------------------------------------------------------------
    | Lane C, Task 1 — the ONE fixed, platform-wide Stripe OAuth callback for
    | "Connect existing Stripe account."
    |--------------------------------------------------------------------------
    |
    | Stripe's own OAuth settings (dashboard.stripe.com/settings/connect/
    | onboarding-options/oauth) register exactly one redirect_uri per
    | platform client_id — this route's full resolved URL (customer.
    | agency.stripe.connect-existing.callback) is the exact value that must
    | be registered there, for both the TEST and LIVE client_id. It carries
    | no {workspaceUid}: which Agency, which user and this attempt's
    | expiry are bound server-side by AgencySaasController::
    | connectExistingStart(), keyed by the OAuth `state` value, and the
    | callback resolves the Agency exclusively from that record.
    */
    Route::get('agency/stripe/connect-existing/callback', 'Agency\AgencySaasController@connectExistingCallback')
        ->name('agency.stripe.connect-existing.callback');

    /*
    | Business payments (lane B) — the ONE fixed, tenant-free Stripe OAuth
    | callback for "Connect existing Stripe account". Register this exact URL
    | (customer.business.stripe.connect-existing.callback) as a redirect URI on
    | the Business Connect OAuth client (STRIPE_BUSINESS_CONNECT_CLIENT_ID).
    | Workspace/Business/user are bound server-side by the `state` record.
    */
    Route::get('business/stripe/connect-existing/callback', 'Business\BusinessPaymentsController@existingCallback')
        ->middleware('throttle:30,1')
        ->name('business.stripe.connect-existing.callback');

    /*
    |--------------------------------------------------------------------------
    | Contact Module
    |--------------------------------------------------------------------------
    */

    Route::post('contacts/search', 'ContactsController@search')->name('contacts.search');
    Route::get('contacts/export', 'ContactsController@export')->name('contacts.export');
    Route::get('contacts/{contact}/show', 'ContactsController@show')->name('contacts.show');
    Route::post('contacts/{contact}/copy', 'ContactsController@copy')->name('contacts.copy');
    Route::post('contacts/{contact}/active', 'ContactsController@activeToggle')->name('contacts.active');
    Route::post('contacts/{contact}/message', 'ContactsController@message')->name('contacts.message');
    Route::post('contacts/{contact}/get-message-form', 'ContactsController@getMessageForm')->name('contacts.message_form');
    Route::post('contacts/{contact}/opt-in-keyword', 'ContactsController@optInKeyword')->name('contacts.optin_keyword');
    Route::post('contacts/{contact}/opt-out-keyword', 'ContactsController@optOutKeyword')->name('contacts.optout_keyword');
    Route::post('contacts/{contact}/delete-opt-in-keyword', 'ContactsController@deleteOptInKeyword')->name('contacts.delete_optin_keyword');
    Route::post('contacts/{contact}/delete-opt-out-keyword', 'ContactsController@deleteOptOutKeyword')->name('contacts.delete_optout_keyword');
    Route::post('contacts/batch_action', 'ContactsController@batchAction')->name('contacts.batch_action');

    Route::resource('contacts', 'ContactsController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    Route::post('contacts/{contact}/search', 'ContactsController@searchContact')->name('contact.search');
    Route::post('contacts/{contact}/export', 'ContactsController@exportContact')->name('contact.export');
    Route::get('contacts/{contact}/import', 'ContactsController@importContact')->name('contact.import');
    Route::post('contacts/{contact}/import', 'ContactsController@storeImportContact');
    Route::post('contacts/{contact}/import-file', 'ContactsController@storeImportFile')->name('contact.import_file');
    Route::post('contacts/{contact}/import-process', 'ContactsController@importProcessData')->name('contact.import_process');
    Route::post('contacts/{contact}/batch_action', 'ContactsController@batchActionContact')->name('contact.batch_action');
    Route::get('contacts/{contact}/create', 'ContactsController@createContact')->name('contact.create');
    Route::post('contacts/{contact}/store', 'ContactsController@storeContact')->name('contact.store');
    Route::get('contacts/{contact}/conversions', 'ContactsController@createContact')->name('contact.conversions');
    Route::post('contacts/{contact}/status', 'ContactsController@updateContactStatus')->name('contact.status');
    Route::get('contacts/{contact}/edit', 'ContactsController@editContact')->name('contact.edit');
    Route::post('contacts/{contact}/update', 'ContactsController@updateContact')->name('contact.update');
    Route::post('contacts/{contact}/delete', 'ContactsController@deleteContact')->name('contact.delete');

    /*Version 3.9*/
    Route::get('contacts/{contact}/fields/sample/{type}', 'ContactsController@contactSampleField')->name('contact.contact-sample-field');
    Route::post('contacts/{contact}/fields/{field_id}/delete', 'ContactsController@deleteContactField')->name('contact.delete-contact-field');
    Route::post('contacts/{contact}/fields/store', 'ContactsController@storeContactField')->name('contact.store-contact-field');
    Route::get('contacts/{contact}/paste-text', 'ContactsController@pasteText')->name('contact.paste-text');
    Route::post('contacts/{contact}/import-mapping', 'ContactsController@importMapping')->name('contacts.import-mapping');
    Route::post('contacts/{contact}/import-run', 'ContactsController@importRun')->name('contact.import-run');
    Route::post('contacts/{contact}/import-validate', 'ContactsController@importValidate')->name('contact.import-validate');
    Route::post('contacts/count', 'ContactsController@countContacts')->name('contacts.count_contact');
    /** End of Version 3.9 */


    /*Version 3.14*/
    Route::get('contacts/{contact}/download-failed/{job_id}', 'ContactsController@downloadFailedContacts')
        ->name('contacts.download_failed');

    /*End Version 3.14*/

    /*
    |--------------------------------------------------------------------------
    | Sender id module
    |--------------------------------------------------------------------------
    |
    | All sender id module route describe here
    |
    */

    Route::post('senderid/search', 'SenderIDController@search')->name('senderid.search');
    Route::get('senderid/request', 'SenderIDController@request')->name('senderid.request');
    Route::get('senderid/{senderid}/document', 'SenderIDController@document')->name('senderid.document');
    Route::get('senderid/{senderid}/pay', 'SenderIDController@pay')->name('senderid.pay');
    Route::post('senderid/{senderid}/pay', 'SenderIDController@payment');
    Route::any('senderid/{senderid}/success', 'PaymentController@successfulSenderIDPayment')->name('senderid.payment_success');
    Route::any('senderid/{senderid}/cancel', 'PaymentController@cancelledSenderIDPayment')->name('senderid.payment_cancel');
    Route::post('senderid/{senderid}/braintree', 'PaymentController@braintreeSenderID')->name('senderid.braintree');
    Route::post('senderid/{senderid}/authorize-net', 'PaymentController@authorizeNetSenderID')->name('senderid.authorize_net');
    Route::post('senderid/{senderid}/vodacommpesa', 'PaymentController@vodacommpesaSenderID')->name('senderid.vodacommpesa');
    Route::post('senderid/batch_action', 'SenderIDController@batchAction')->name('senderid.batch_action');
    Route::resource('senderid', 'SenderIDController', [
        'only' => ['index', 'store', 'destroy'],
    ]);

//top up payment

    Route::any('payment/top-up/success', 'PaymentController@successfulTopUpPayment')->name('top_up.payment_success');
    Route::any('payment/top-up/cancel', 'PaymentController@cancelledTopUpPayment')->name('top_up.payment_cancel');
    Route::post('payment/top-up/braintree', 'PaymentController@braintreeTopUp')->name('top_up.braintree');
    Route::post('payment/top-up/authorize-net', 'PaymentController@authorizeNetTopUp')->name('top_up.authorize_net');
    Route::post('payment/top-up/vodacommpesa', 'PaymentController@vodacommpesaTopUp')->name('top_up.vodacommpesa');

    /**
     * Payment gateways callback
     */
    Route::any('callback/paystack', 'PaymentController@paystack')->name('callback.paystack');
    Route::any('callback/paynow', 'PaymentController@paynow')->name('callback.paynow');

    Route::any('callback/razorpay/senderid', 'PaymentController@razorpaySenderID')->name('callback.razorpay.senderid');
    Route::any('callback/razorpay/numbers', 'PaymentController@razorpayNumbers')->name('callback.razorpay.numbers');
    Route::any('callback/razorpay/keywords', 'PaymentController@razorpayKeywords')->name('callback.razorpay.keywords');
    Route::any('callback/razorpay/subscriptions', 'PaymentController@razorpaySubscriptions')->name('callback.razorpay.subscriptions');
    Route::any('callback/razorpay/top-up', 'PaymentController@razorpayTopUp')->name('callback.razorpay.top_up');

    Route::any('callback/sslcommerz/senderid', 'PaymentController@sslcommerzSenderID')->name('callback.sslcommerz.senderid');
    Route::any('callback/sslcommerz/numbers', 'PaymentController@sslcommerzNumbers')->name('callback.sslcommerz.numbers');
    Route::any('callback/sslcommerz/keywords', 'PaymentController@sslcommerzKeywords')->name('callback.sslcommerz.keywords');
    Route::any('callback/sslcommerz/subscriptions', 'PaymentController@sslcommerzSubscriptions')->name('callback.sslcommerz.subscriptions');
    Route::any('callback/sslcommerz/top-up', 'PaymentController@sslcommerzTopUp')->name('callback.sslcommerz.top_up');

    Route::any('callback/aamarpay/senderid', 'PaymentController@aamarpaySenderID')->name('callback.aamarpay.senderid');
    Route::any('callback/aamarpay/numbers', 'PaymentController@aamarpayNumbers')->name('callback.aamarpay.numbers');
    Route::any('callback/aamarpay/keywords', 'PaymentController@aamarpayKeywords')->name('callback.aamarpay.keywords');
    Route::any('callback/aamarpay/subscriptions', 'PaymentController@aamarpaySubscriptions')->name('callback.aamarpay.subscriptions');
    Route::any('callback/aamarpay/top-up', 'PaymentController@aamarpayTopUp')->name('callback.aamarpay.top_up');

    Route::any('callback/flutterwave/senderid', 'PaymentController@flutterwaveSenderID')->name('callback.flutterwave.senderid');
    Route::any('callback/flutterwave/numbers', 'PaymentController@flutterwaveNumbers')->name('callback.flutterwave.numbers');
    Route::any('callback/flutterwave/keywords', 'PaymentController@flutterwaveKeywords')->name('callback.flutterwave.keywords');
    Route::any('callback/flutterwave/subscriptions', 'PaymentController@flutterwaveSubscriptions')->name('callback.flutterwave.subscriptions');
    Route::any('callback/flutterwave/top-up', 'PaymentController@flutterwaveTopUp')->name('callback.flutterwave.top_up');


    /*Version 3.12*/
    Route::any('callback/coinpayments/ipn', 'PaymentController@coinpaymentsIpn')->name('callback.coinpayments.ipn');
    Route::any('callback/nowpayments/ipn', 'PaymentController@nowpaymentsIpn')->name('callback.nowpayments.ipn');

    /*
    |--------------------------------------------------------------------------
    | Phone number module
    |--------------------------------------------------------------------------
    |
    | All phone number module route describe here
    |
    */

    Route::post('numbers/search', 'NumberController@search')->name('numbers.search');
    Route::get('numbers/buy', 'NumberController@buy')->name('numbers.buy');
    Route::post('numbers/available', 'NumberController@availableNumbers')->name('numbers.available_numbers');
    Route::post('numbers/release/{id}', 'NumberController@release')->name('numbers.release');
    Route::post('numbers/batch_action', 'NumberController@batchAction')->name('numbers.batch_action');
    Route::resource('numbers', 'NumberController', [
        'only' => ['index'],
    ]);

    Route::get('numbers/{number}/pay', 'NumberController@pay')->name('numbers.pay');
    Route::post('numbers/{number}/pay', 'NumberController@payment');
    Route::any('numbers/{number}/success', 'PaymentController@successfulNumberPayment')->name('numbers.payment_success');
    Route::any('numbers/{number}/cancel', 'PaymentController@cancelledNumberPayment')->name('numbers.payment_cancel');
    Route::post('numbers/{number}/braintree', 'PaymentController@braintreeNumber')->name('numbers.braintree');
    Route::post('numbers/{number}/authorize-net', 'PaymentController@authorizeNetNumber')->name('numbers.authorize_net');
    Route::post('numbers/{number}/vodacommpesa', 'PaymentController@vodacommpesaNumber')->name('numbers.vodacommpesa');

    /*
    |--------------------------------------------------------------------------
    | Keywords module
    |--------------------------------------------------------------------------
    |
    | Route for Keywords module
    |
    */

    Route::post('keywords/search', 'KeywordController@search')->name('keywords.search');
    Route::get('keywords/create', 'KeywordController@create')->name('keywords.create');
    Route::get('keywords/buy', 'KeywordController@buy')->name('keywords.buy');
    Route::post('keywords/available', 'KeywordController@available')->name('keywords.available');
    Route::get('keywords/{keyword}/show', 'KeywordController@show')->name('keywords.show');
    Route::post('keywords/{keyword}/remove-mms', 'KeywordController@removeMMS')->name('keywords.remove-mms');
    Route::post('keywords/release/{id}', 'KeywordController@release')->name('keywords.release');
    Route::post('keywords/batch_action', 'KeywordController@batchAction')->name('keywords.batch_action');

    Route::resource('keywords', 'KeywordController', [
        'only' => ['index', 'create', 'store', 'update'],
    ]);

    Route::get('keywords/{keyword}/pay', 'KeywordController@pay')->name('keywords.pay');
    Route::post('keywords/{keyword}/pay', 'KeywordController@payment');
    Route::any('keywords/{keyword}/success', 'PaymentController@successfulKeywordPayment')->name('keywords.payment_success');
    Route::any('keywords/{keyword}/cancel', 'PaymentController@cancelledKeywordPayment')->name('keywords.payment_cancel');
    Route::post('keywords/{keyword}/braintree', 'PaymentController@braintreeKeyword')->name('keywords.braintree');
    Route::post('keywords/{keyword}/authorize-net', 'PaymentController@authorizeNetKeyword')->name('keywords.authorize_net');
    Route::post('keywords/{keyword}/vodacommpesa', 'PaymentController@vodacommpesaKeyword')->name('keywords.vodacommpesa');

    /*
    |--------------------------------------------------------------------------
    | SMS Template module
    |--------------------------------------------------------------------------
    |
    | Route for sms template module
    |
    */

    Route::post('templates/search', 'TemplateController@search')->name('templates.search');
    Route::get('templates/{template}/show', 'TemplateController@show')->name('templates.show');
    Route::post('templates/{template}/active', 'TemplateController@activeToggle')->name('templates.active');
    Route::post('templates/batch_action', 'TemplateController@batchAction')->name('templates.batch_action');

    Route::resource('templates', 'TemplateController', [
        'only' => ['index', 'create', 'store', 'update', 'destroy'],
    ]);

    /*
    |-------------------------------------------------------------------------
    | Blacklists Module Routes
    |-------------------------------------------------------------------------
    |
    | working with blacklists features in this module
    |
    */

    Route::post('blacklists/search', 'BlacklistsController@search')->name('blacklists.search');
    Route::post('blacklists/batch_action', 'BlacklistsController@batchAction')->name('blacklists.batch_action');
    Route::resource('blacklists', 'BlacklistsController', [
        'only' => ['index', 'create', 'store', 'destroy'],
    ]);

    /*
    |--------------------------------------------------------------------------
    | Subscription module routes
    |--------------------------------------------------------------------------
    |
    |
    |
    */

    Route::get('subscriptions/{subscription}/renew', 'SubscriptionController@renew')->name('subscriptions.renew');
    Route::post('subscriptions/{subscription}/renew', 'SubscriptionController@renewPost');
    Route::post('subscriptions/{subscription}/cancel', 'SubscriptionController@cancel')->name('subscriptions.cancel');
    Route::get('subscriptions/{subscription}/logs', 'SubscriptionController@logs')->name('subscriptions.logs');
    Route::get('subscriptions/{plan}/change-plan', 'SubscriptionController@changePlan')->name('subscriptions.change_plan');
    Route::post('subscriptions/{plan}/change-plan', 'SubscriptionController@changePlan');

    Route::get('subscriptions/{plan}/purchase', 'SubscriptionController@purchase')->name('subscriptions.purchase');
    Route::post('subscriptions/{plan}/purchase', 'SubscriptionController@checkoutPurchase');

    Route::resource('subscriptions', 'SubscriptionController', [
        'only' => ['index', 'create', 'store', 'destroy'],
    ]);

    Route::any('subscriptions/{plan}/success', 'PaymentController@successfulSubscriptionPayment')->name('subscriptions.payment_success');
    Route::any('subscriptions/{plan}/cancel', 'PaymentController@cancelledSubscriptionPayment')->name('subscriptions.payment_cancel');
    Route::post('subscriptions/{plan}/braintree', 'PaymentController@braintreeSubscription')->name('subscriptions.braintree');
    Route::post('subscriptions/{plan}/authorize-net', 'PaymentController@authorizeNetSubscriptions')->name('subscriptions.authorize_net');
    Route::post('subscriptions/{plan}/vodacommpesa', 'PaymentController@vodacommpesaSubscriptions')->name('subscriptions.vodacommpesa');

    Route::post('subscriptions/{subscription}/preferences', 'SubscriptionController@preferences')->name('subscriptions.preferences');

    Route::post('invoices/search', 'InvoiceController@search')->name('invoices.search');
    // Billing Security — Customer Invoice Ownership. Each route's own
    // ->missing() callback fires when implicit {invoice} route-model
    // binding fails to resolve a row, letting it abort(404) directly
    // instead of letting the unresolved ModelNotFoundException reach the
    // global exception Handler (which maps that exception to a 500
    // response outside the local environment, per its own pre-existing,
    // unmodified behavior) — mirroring routes/admin.php's identical
    // {business} precedent, so a nonexistent invoice uid is 404, exactly
    // like a foreign one (InvoiceController@view / @print).
    Route::get('invoices/{invoice}/view', 'InvoiceController@view')->name('invoices.view')
        ->missing(fn () => abort(404));
    Route::get('invoices/{invoice}/print', 'InvoiceController@print')->name('invoices.print')
        ->missing(fn () => abort(404));

    /*Version 3.4*/
    Route::post('payment/{type}/offline', 'PaymentController@offlinePayment')->name('payment.offline');

    /*Version 3.13*/
    Route::post('payment/{type}/nowpayments', 'PaymentController@nowpaymentsPayment')->name('payment.nowpayments');
    Route::post('payment/check-nowpayments-status', 'PaymentController@checkNowpaymentsStatus')->name('payment.check_nowpayments_status');

    /*
    |--------------------------------------------------------------------------
    | Campaign module
    |--------------------------------------------------------------------------
    |
    | Campaign module is the most important module of ultimate sms. This module contains send sms, voice messages,
    | picture messages and whatsapp messages options.
    |
    */

    Route::prefix('sms')->name('sms.')->group(function () {
        Route::get('/quick-send', 'CampaignController@quickSend')->name('quick_send');
        Route::post('/quick-send', 'CampaignController@postQuickSend');
        Route::get('/campaign-builder', 'CampaignController@campaignBuilder')->name('campaign_builder');
        Route::post('/campaign-builder', 'CampaignController@storeCampaign');
        Route::get('/import', 'CampaignController@import')->name('import');
        Route::post('/import', 'CampaignController@importCampaign');
        Route::post('/import_process', 'CampaignController@importProcess')->name('import_process');
    });

    Route::prefix('voice')->name('voice.')->group(function () {
        Route::get('/quick-send', 'CampaignController@voiceQuickSend')->name('quick_send');
        Route::post('/quick-send', 'CampaignController@postVoiceQuickSend');
        Route::get('/campaign-builder', 'CampaignController@voiceCampaignBuilder')->name('campaign_builder');
        Route::post('/campaign-builder', 'CampaignController@storeVoiceCampaign');
        Route::get('/import', 'CampaignController@voiceImport')->name('import');
        Route::post('/import', 'CampaignController@importVoiceCampaign');
    });

    Route::prefix('mms')->name('mms.')->group(function () {
        Route::get('/quick-send', 'CampaignController@mmsQuickSend')->name('quick_send');
        Route::post('/quick-send', 'CampaignController@postMMSQuickSend');
        Route::get('/campaign-builder', 'CampaignController@mmsCampaignBuilder')->name('campaign_builder');
        Route::post('/campaign-builder', 'CampaignController@storeMMSCampaign');
        Route::get('/import', 'CampaignController@mmsImport')->name('import');
        Route::post('/import', 'CampaignController@importMMSCampaign');
    });

    Route::prefix('whatsapp')->name('whatsapp.')->group(function () {
        Route::get('/quick-send', 'CampaignController@whatsappQuickSend')->name('quick_send');
        Route::post('/quick-send', 'CampaignController@postWhatsAppQuickSend');
        Route::get('/campaign-builder', 'CampaignController@whatsappCampaignBuilder')->name('campaign_builder');
        Route::post('/campaign-builder', 'CampaignController@storeWhatsAppCampaign');
        Route::get('/import', 'CampaignController@whatsappImport')->name('import');
        Route::post('/import', 'CampaignController@importWhatsAppCampaign');
    });

    /*Version 3.8*/
    Route::prefix('viber')->name('viber.')->group(function () {
        Route::get('/quick-send', 'CampaignController@viberQuickSend')->name('quick_send');
        Route::post('/quick-send', 'CampaignController@postViberQuickSend');
        Route::get('/campaign-builder', 'CampaignController@viberCampaignBuilder')->name('campaign_builder');
        Route::post('/campaign-builder', 'CampaignController@storeViberCampaign');
        Route::get('/import', 'CampaignController@viberImport')->name('import');
        Route::post('/import', 'CampaignController@importViberCampaign');
    });

    Route::prefix('otp')->name('otp.')->group(function () {
        Route::get('/quick-send', 'CampaignController@otpQuickSend')->name('quick_send');
        Route::post('/quick-send', 'CampaignController@postOTPQuickSend');
        Route::get('/campaign-builder', 'CampaignController@otpCampaignBuilder')->name('campaign_builder');
        Route::post('/campaign-builder', 'CampaignController@storeOTPCampaign');
        Route::get('/import', 'CampaignController@otpImport')->name('import');
        Route::post('/import', 'CampaignController@importOTPCampaign');
    });

    Route::post('templates/show-data/{id}', 'CampaignController@templateData')->name('templates.show_data');

    /*Version 3.9*/
    Route::post('tags/get-data/{id}', 'CampaignController@getTags')->name('tags.get-data');

    /*Version 3.13*/
    Route::get('sender-ids/search', 'CampaignController@searchSenderIDs')->name('sender-ids.search');

    /*
    |--------------------------------------------------------------------------
    | Outreach / Compose module (B1 Pass 2 — Business-addressable)
    |--------------------------------------------------------------------------
    |
    | Consolidated SMS/MMS compose product. Every actual compose/send/
    | campaign-lifecycle action now lives under the Business-addressable
    | routes registered in the "workspaces" group below
    | (customer.workspaces.businesses.outreach.*). This bare route is
    | ONLY the entry/selector: it never guesses a Business — exactly one
    | accessible Business redirects straight through, several show a
    | chooser, and none shows an onboarding state. See
    | OutreachController::entry().
    |
    */

    Route::get('outreach', 'OutreachController@entry')->name('outreach.index');

    /*
    |--------------------------------------------------------------------------
    | Customer Experience Slice 1B — account context (contract §5, §8)
    |--------------------------------------------------------------------------
    | Three server-authorized context actions and the E-11 correction. None
    | of them is a controller in app/Http/Controllers: they are invokable
    | actions under app/Library/Navigation and app/Library/ViewAs (the
    | slice's allowlist), referenced with a fully-qualified class name so
    | the group's Customer namespace is not prepended.
    |
    | - GET  /outreach/campaigns : the bare campaigns entry the legacy menu
    |   linked to (E-11). Resolves through the canonical context into
    |   customer.workspaces.businesses.outreach.campaigns, or hands over to
    |   the Outreach chooser. Never guesses a Business.
    | - POST /context/business   : the Business switcher. Re-authorized via
    |   WorkspaceManager::userCanAccessBusiness(); forged, cross-Workspace,
    |   inactive or foreign uids are 404.
    | - POST /context/account    : the same switcher's account option, which
    |   moves the shell into the account's own frame. Re-authorized via
    |   AccountFrameAccess (owner or active scope-all membership, the account
    |   page's own rule); unknown, inactive or foreign uids are 404.
    | - POST /view-as, /view-as/exit : View as client (§5.5), audited,
    |   TTL-bounded, narrowing only.
    */
    Route::get('outreach/campaigns', '\\' . \App\Library\Navigation\Actions\CampaignsEntryAction::class)
        ->name('outreach.campaigns.entry');
    Route::post('context/business', '\\' . \App\Library\Navigation\Actions\SwitchBusinessAction::class)
        ->name('context.business.switch');
    Route::post('context/account', '\\' . \App\Library\Navigation\Actions\SwitchAccountAction::class)
        ->name('context.account.switch');
    Route::post('view-as', '\\' . \App\Library\ViewAs\Actions\StartViewAsAction::class)
        ->name('view-as.start');
    Route::post('view-as/exit', '\\' . \App\Library\ViewAs\Actions\ExitViewAsAction::class)
        ->name('view-as.exit');

    /*
    |--------------------------------------------------------------------------
    | Messaging Channels entry (B2)
    |--------------------------------------------------------------------------
    |
    | Bare selector only — the actual connect/manage experience lives at
    | customer.workspaces.businesses.channels.*. Never guesses a Business.
    | See Business\MessagingChannelsController::entry().
    |
    */
    Route::get('channels', 'Business\MessagingChannelsController@entry')->name('channels.index');

    /*
    |--------------------------------------------------------------------------
    | Website Generation + Hosting Slice A — bare /website entry route.
    | Never guesses a Business. See Business\WebsiteController::entry().
    |
    */
    Route::get('website', 'Business\WebsiteController@entry')->name('website.index');

    /*
    |--------------------------------------------------------------------------
    | Agency AI Prospecting entry
    |--------------------------------------------------------------------------
    |
    | Bare selector only — the actual Workspace-level prospecting surface
    | lives at customer.workspaces.prospecting.*. Never guesses a
    | Workspace. See Workspace\AgencyProspectingController::entry().
    |
    */
    Route::get('prospecting', 'Workspace\AgencyProspectingController@entry')->name('prospecting.index');

    /*
    |--------------------------------------------------------------------------
    | Google Business Profile entry (Slice A, contract §17.1)
    |--------------------------------------------------------------------------
    |
    | Bare selector only — the actual read-only connection/mirror surface
    | lives at customer.workspaces.businesses.gbp.*. Never guesses a
    | Business: zero accessible show an empty state, exactly one redirects
    | through, several show a chooser. "Accessible" here also means
    | ENTITLED, so a Core-tier Business never appears. See
    | Business\GoogleBusinessProfileController::entry().
    |
    */
    Route::get('gbp', 'Business\GoogleBusinessProfileController@entry')->name('gbp.index');

    /*
    |--------------------------------------------------------------------------
    | Google Business Profile OAuth callback — ONE FIXED, TENANT-FREE URI
    |--------------------------------------------------------------------------
    |
    | Correction pass item 1. Google matches `redirect_uri` EXACTLY against
    | the client's registered authorized redirect URIs, so a callback nested
    | under /{workspaceUid}/businesses/{businessUid}/... could never be
    | registered: every tenant would need its own registered URI. This is
    | the single URI that GOOGLE_BUSINESS_PROFILE_REDIRECT must equal, and
    | GoogleBusinessProfileOAuthConfig refuses to start a flow unless it
    | does.
    |
    | It carries NO Workspace and NO Business parameter. The Business is
    | resolved exclusively from the signed state, its Workspace is looked up
    | from the database, and the ENTIRE tenancy/entitlement/permission chain
    | is re-run before the nonce is consumed or any code exchanged. It stays
    | GET because Google redirects the browser here; it is authenticated
    | like every other customer route.
    |
    */
    Route::get('gbp/oauth/callback', 'Business\GoogleBusinessProfileController@callback')
        ->middleware('throttle:20,1')
        ->name('gbp.oauth.callback');

    /*
    |--------------------------------------------------------------------------
    | Business Email OAuth callback — ONE FIXED, TENANT-FREE URI per provider
    |--------------------------------------------------------------------------
    |
    | Providers match `redirect_uri` exactly, so this can never carry a
    | Workspace or Business segment (BusinessEmailOAuthConfig refuses to start
    | a flow unless the configured redirect equals it). The Business is
    | resolved ONLY from the signed state and the whole tenancy/permission
    | chain is re-run before the nonce is consumed. It stays GET because the
    | provider redirects the browser here; it is authenticated like every other
    | customer route and never authenticates or creates a user. See
    | Business\BusinessEmailController::callback().
    |
    */
    Route::get('email/oauth/{provider}/callback', 'Business\BusinessEmailController@callback')
        ->whereIn('provider', ['google', 'microsoft'])
        ->middleware('throttle:20,1')
        ->name('email.oauth.callback');

    /*
    |--------------------------------------------------------------------------
    | External calendar connection (Contract 15 §5.5, Sub-slice F)
    |--------------------------------------------------------------------------
    |
    | Bare and tenant-free, unlike every other Calendar route in this slice:
    | Blueprint §12 is explicit that this connection is per-User, not
    | per-Workspace/Business, so there is no tenancy chain to run and no
    | Calendar entitlement gate here — see
    | ExternalCalendarConnectionController's docblock. The two OAuth
    | callback routes share ONE pattern
    | (`calendar-connection/oauth/{provider}/callback`); each provider's own
    | registered redirect_uri is still a distinct, fixed, literal URL.
    |
    */
    // Zoom OAuth: ONE fixed redirect URL registered in the Zoom app. The signed `state` carries the Business and user.
    Route::get('zoom/oauth/callback', 'Business\ZoomIntegrationController@callback')->middleware('throttle:20,1')->name('zoom.oauth.callback');

    Route::get('calendar-connection', 'ExternalCalendarConnectionController@show')->name('calendar-connection.show');
    Route::post('calendar-connection/connect/{provider}', 'ExternalCalendarConnectionController@connect')
        ->whereIn('provider', ['google', 'outlook'])
        ->middleware('throttle:10,1')
        ->name('calendar-connection.connect');
    Route::post('calendar-connection/disconnect', 'ExternalCalendarConnectionController@disconnect')
        ->name('calendar-connection.disconnect');
    Route::get('calendar-connection/oauth/{provider}/callback', 'ExternalCalendarConnectionController@callback')
        ->whereIn('provider', ['google', 'outlook'])
        ->middleware('throttle:20,1')
        ->name('calendar-connection.oauth.callback');

    /*
    |--------------------------------------------------------------------------
    | SEO entry (Contract 18, Sub-slice 18A)
    |--------------------------------------------------------------------------
    |
    | Bare selector only — the read-only Overview lives at
    | customer.workspaces.businesses.seo.*. Never guesses a Business: zero
    | accessible show an empty state, exactly one redirects through, several
    | show a chooser. "Accessible" includes ENTITLEMENT. Before any of that,
    | the entry checks the registry's implementation-availability floor
    | FIRST: SeoBasicVisibility is Available (Sub-slice H flipped it), and the
    | floor still turns the whole route into a 404 for every caller if it
    | ever stops being (no 200 empty state, and no 401 that would reveal the
    | surface exists). The name is customer.seo.index —
    | never customer.keywords.*, the legacy inbound-SMS keyword namespace.
    | See Business\SeoController.
    |
    */
    Route::get('seo', 'Business\SeoController@entry')->name('seo.index');

    /*
    |--------------------------------------------------------------------------
    | Google Ads entry (Google Ads Module V1, contract 23 §7)
    |--------------------------------------------------------------------------
    |
    | Bare selector only — the module lives at
    | customer.workspaces.businesses.ads.*. Never guesses a Business: zero
    | accessible show an empty state, exactly one redirects through, several
    | show a chooser. "Accessible" includes ENTITLEMENT (ads_basic_visibility
    | or google_ads_module). While neither feature is Available in the
    | registry the whole route is 404. See Business\AdsController::entry().
    |
    */
    Route::get('ads', 'Business\AdsController@entry')->name('ads.index');

    /*
    |--------------------------------------------------------------------------
    | Google Ads OAuth callback — ONE FIXED, TENANT-FREE URI
    |--------------------------------------------------------------------------
    |
    | Google matches `redirect_uri` EXACTLY, so this can never carry a
    | Workspace or Business segment; GoogleAdsOAuthConfig refuses to start a
    | flow unless services.google_ads.redirect equals this URL. The Business
    | is resolved ONLY from the signed, single-use state and the whole
    | tenancy / entitlement / permission chain is re-run before the nonce is
    | consumed or any code exchanged. It stays GET because Google redirects
    | the browser here; it never authenticates or creates a user and never
    | places a code or token in a URL, flash or log. See
    | Business\AdsConnectionController::callback().
    |
    */
    Route::get('agency/seo/google/callback', 'Agency\AgencySeoConnectionsController@callback')
        ->middleware('throttle:30,1')->name('agency.seo.google.callback');
    Route::get('ads/oauth/callback', 'Business\AdsConnectionController@callback')
        ->middleware('throttle:20,1')
        ->name('ads.oauth.callback');

    /*
    | Meta Ads OAuth callback — ONE FIXED, TENANT-FREE URI (contract 24 §3).
    | Same rules as the Google callback above: the Business comes ONLY from
    | the signed single-use state (product claim `meta_ads`); no code/token
    | ever reaches a URL, flash or log. See Business\MetaAdsConnectionController::callback().
    */
    Route::get('ads/meta/oauth/callback', 'Business\MetaAdsConnectionController@callback')
        ->middleware('throttle:20,1')
        ->name('ads.meta.oauth.callback');

    /*
    |--------------------------------------------------------------------------
    | Reports module — REMOVED by B5 Business Analytics
    |--------------------------------------------------------------------------
    |
    | The legacy customer `reports` group (25 ReportsController routes and
    | the 3 unscoped CampaignController pause/restart/resend routes) and
    | the flat `/view-charts` route — 29 declarations — are removed
    | outright per docs/automation/B5-BUSINESS-ANALYTICS-CONTRACT.md §12.3
    | and §15. No redirect, no compatibility shim. The replacement is the
    | Business-scoped Analytics surface registered inside the `workspaces`
    | group below (customer.workspaces.businesses.analytics.*) with its
    | bare chooser at `GET /analytics`; the canonical campaign controls
    | are B1's customer.workspaces.businesses.outreach.campaigns.*.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Check box module
    |--------------------------------------------------------------------------
    | 1. create database ->

    scenario:
    Customer send message
      -> check previous data is available or not. If available then update message and channel name
          if not then create new channel and store data. Finally update send by customer
    Admin send message
      -> check previous data is available or not. If available show in chat list. When click on send button update message and channel name
         if not then click on start conversion and redirect new page with select number and customer number. Finally, create new channel, store data
         and update send by admin
    |
    |
    |
    */
    // Customer Experience Redesign Slice 2B §8 — the flat, user-scoped
    // Inbox is retired. Its eight mutating/data routes (sent, messages,
    // notification, reply, delete, block, pin, load) no longer exist; the
    // Business-scoped family under workspaces/{workspaceUid}/businesses/
    // {businessUid}/conversations replaces them.
    //
    // Only the two navigation GET entry points survive, and only as
    // redirectors that never serve data: zero accessible Businesses go to
    // onboarding, exactly one goes to that Business's inbox, several go to
    // the Account frame's chooser. No primary-Business guess.
    Route::prefix('chat-box')->name('chatbox.')->group(function () {
        Route::get('/', 'ChatBoxController@legacyIndex')->name('index');
        Route::get('/new', 'ChatBoxController@legacyNew')->name('new');
    });

    /*
    |--------------------------------------------------------------------------
    | Developer module
    |--------------------------------------------------------------------------
    |
    |
    |
    */
    Route::get('developers', 'DeveloperController@settings')->name('developer.settings');
    Route::post('developers/generate', 'DeveloperController@generate')->name('developer.generate');
    Route::post('developers/sending-server', 'DeveloperController@sendingServer')->name('developer.server');
    Route::get('developers/docs', 'DeveloperController@docs')->name('developer.docs');
    Route::get('developers/http-docs', 'DeveloperController@httpDocs')->name('developer.http-docs');
    Route::post('developers/webhook', 'DeveloperController@webhookUrl')->name('developer.webhook');

    /*
     * Version 3.6
     *
     * EasyPay.pt
     */
    Route::any('callback/easypay', 'PaymentController@easypayCallback')->name('callback.easypay');
    Route::any('callback/fedapay', 'PaymentController@fedaPayCallback')->name('callback.fedapay');

    /*
    |--------------------------------------------------------------------------
    | Automations entry (B4)
    |--------------------------------------------------------------------------
    |
    | Bare selector only — the actual Business-scoped product surface lives
    | at customer.workspaces.businesses.automations.* (registered in the
    | "workspaces" group below). Every legacy flat per-record / mutating
    | route (search, create, say-happy-birthday, show, enable, disable,
    | delete, batch_action, reports, sendNow, tags) is removed outright per
    | the B4 contract §15.2 — none survives as a cross-tenant compatibility
    | bypass. Never guesses a Business. See AutomationsController::entry().
    |
    */
    Route::get('automations', 'AutomationsController@entry')->name('automations.index');

    /*
    |--------------------------------------------------------------------------
    | B5 Business Analytics — bare entry (contract §2.4, §12.2)
    |--------------------------------------------------------------------------
    | Sibling of the B4 automations entry: 0 accessible Businesses → empty
    | state, exactly 1 → redirect, more → chooser. Never guesses a Business.
    */
    Route::get('analytics', 'Business\AnalyticsController@entry')->name('analytics.entry');


    /*Version 3.13*/
    /*
    |--------------------------------------------------------------------------
    | Working With OpenAI
    |--------------------------------------------------------------------------
    |
    | Generate message with OpenAI
    |
    */

    Route::prefix('openai')->name('openai.')->group(function () {
        Route::post('/generate', 'CampaignController@generateAIMessage')->name('generate');
    });


    /*
    |--------------------------------------------------------------------------
    | Working With Sub-Accounts
    |--------------------------------------------------------------------------
    |
    | These are routes for sub-accounts
    |
    */

    Route::prefix('sub-accounts')->middleware('customer.sub_only')->name('sub_accounts.')->group(function () {
        Route::get('/', 'SubAccountController@index')->name('index');
        Route::post('/search', 'SubAccountController@search')->name('search');
        Route::get('/create', 'SubAccountController@create')->name('create');
        Route::post('/store', 'SubAccountController@store')->name('store');
        Route::get('/{sub_account}/show', 'SubAccountController@show')->name('show');
        Route::get('/{sub_account}/avatar', 'SubAccountController@avatar')->name('avatar');
        Route::post('/{sub_account}/active', 'SubAccountController@activeToggle')->name('active');
        Route::post('/{sub_account}/update', 'SubAccountController@update')->name('update');
        Route::post('/{sub_account}/destroy', 'SubAccountController@destroy')->name('destroy');
        Route::post('/batch_action', 'SubAccountController@batchAction')->name('batch_action');
    });


    /*
    |--------------------------------------------------------------------------
    | Business Onboarding (RFC-001)
    |--------------------------------------------------------------------------
    */

    Route::prefix('onboarding')->name('onboarding.')->middleware('business.onboarding.enabled')->group(function () {
        // Google Business Profile quick start. Registered BEFORE the greedy {step?} route.
        Route::prefix('google')->name('google.')->group(function () {
            Route::get('/', 'GoogleOnboardingController@show')->middleware('throttle:20,1')->name('show');
            Route::post('/connect', 'GoogleOnboardingController@connect')->middleware('throttle:10,1')->name('connect');
            Route::post('/select', 'GoogleOnboardingController@select')->middleware('throttle:20,1')->name('select');
            Route::get('/review', 'GoogleOnboardingController@review')->name('review');
            Route::post('/confirm', 'GoogleOnboardingController@confirm')->middleware('throttle:20,1')->name('confirm');
            Route::post('/link', 'GoogleOnboardingController@link')->middleware('throttle:10,1')->name('link');
            Route::post('/reset', 'GoogleOnboardingController@reset')->name('reset');
        });

        Route::get('/{step?}', 'BusinessOnboardingController@show')->name('show');
        Route::post('/business', 'BusinessOnboardingController@storeBusiness')->name('business.store');
        Route::post('/location', 'BusinessOnboardingController@storeLocation')->name('location.store');
        Route::post('/services', 'BusinessOnboardingController@storeServices')->name('services.store');
        Route::post('/website', 'BusinessOnboardingController@storeWebsite')->name('website.store');
        Route::post('/later', 'BusinessOnboardingController@complete')->name('later');

        // Goals, Assets, Analysis, Results and the Services "skip" are no longer steps.
        // Old bookmarks and stale forms are redirected to the step the customer is really
        // on; none of these writes anything or skips a prerequisite.
        Route::match(['get', 'post'], '/analysis/status', 'BusinessOnboardingController@retired')->name('analysis.status');
        Route::post('/goals', 'BusinessOnboardingController@retired')->name('goals.store');
        Route::post('/assets', 'BusinessOnboardingController@retired')->name('assets.store');
        Route::post('/assets/skip', 'BusinessOnboardingController@retired')->name('assets.skip');
        Route::post('/services/skip', 'BusinessOnboardingController@retired')->name('services.skip');
        Route::post('/analysis', 'BusinessOnboardingController@retired')->name('analysis.request');
        Route::post('/action', 'BusinessOnboardingController@retired')->name('action.complete');
        Route::post('/complete', 'BusinessOnboardingController@complete')->name('complete');
    });

    Route::prefix('business')->name('business.')->middleware('business.profile.accessible')->group(function () {
        Route::get('/', 'BusinessController@edit')->name('edit');
        Route::put('/', 'BusinessController@update')->name('update');
    });

    /*
    |--------------------------------------------------------------------------
    | Opportunity queue (RFC-002)
    |--------------------------------------------------------------------------
    */

    Route::prefix('opportunities')->name('opportunities.')->middleware('can:business_advisor')->group(function () {
        Route::get('/', 'OpportunityController@index')->name('index');
        Route::get('/{opportunity}', 'OpportunityController@show')->name('show')->whereNumber('opportunity');

        Route::post('/{opportunity}/configure-action', 'OpportunityController@configureAction')
            ->whereNumber('opportunity')
            ->name('configure-action');

        Route::post('/{opportunity}/request-approval', 'OpportunityController@requestApproval')
            ->whereNumber('opportunity')
            ->name('request-approval');

        Route::post('/{opportunity}/confirm-approval', 'OpportunityController@confirmApproval')
            ->whereNumber('opportunity')
            ->name('confirm-approval');

        Route::post('/{opportunity}/snooze', 'OpportunityController@snooze')
            ->whereNumber('opportunity')
            ->name('snooze');

        Route::post('/{opportunity}/dismiss', 'OpportunityController@dismiss')
            ->whereNumber('opportunity')
            ->name('dismiss');

        Route::post('/{opportunity}/reopen', 'OpportunityController@reopen')
            ->whereNumber('opportunity')
            ->name('reopen');

        Route::post('/{opportunity}/retry', 'OpportunityController@retry')
            ->whereNumber('opportunity')
            ->name('retry');

        Route::get('/{opportunity}/execution-status', 'OpportunityController@executionStatus')
            ->whereNumber('opportunity')
            ->middleware('throttle:60,1')
            ->name('execution-status');
    });

    /*
    |--------------------------------------------------------------------------
    | Workspace switcher and overview (RFC-003 Milestone 3 Slice 3A/3B)
    |--------------------------------------------------------------------------
    */

    Route::prefix('workspaces')->name('workspaces.')->group(function () {
        Route::get('/', 'Workspace\WorkspaceController@index')->name('index');
        Route::post('/', 'Workspace\WorkspaceController@store')->name('store');
        Route::get('{workspaceUid}', 'Workspace\WorkspaceController@show')->name('show');
        // The account's AI Business OS plan (Settings → Plan & subscription).
        Route::get('{workspaceUid}/plan', 'Workspace\WorkspaceController@plan')->name('plan.show');

        /*
        |----------------------------------------------------------------------
        | Implementation Contract 21 §10/§13/§4 — the customer's own lane-A
        | subscription actions, on the canonical V1 subscription.
        |
        | Deliberately NOT the legacy Customer\SubscriptionController, which
        | renews/purchases/cancels legacy `Subscription` rows through inherited
        | gateways — a different product's billing.
        |
        | Owner or active Admin only, never Staff; enforced in the controller
        | and answered 404 so account existence is never disclosed. Throttled
        | like every other action that reaches the provider.
        |----------------------------------------------------------------------
        */
        Route::post('{workspaceUid}/plan/change', 'Workspace\PlanSubscriptionController@changePlan')
            ->middleware('throttle:30,1')->name('plan.change');
        Route::post('{workspaceUid}/plan/cancel', 'Workspace\PlanSubscriptionController@cancel')
            ->middleware('throttle:30,1')->name('plan.cancel');
        Route::post('{workspaceUid}/plan/resume', 'Workspace\PlanSubscriptionController@resume')
            ->middleware('throttle:30,1')->name('plan.resume');
        // §10.4 — the way back for an account whose subscription fully ended.
        // A NEW provider subscription through hosted Checkout, on the SAME
        // Workspace, Business and Locations.
        Route::post('{workspaceUid}/plan/resubscribe', 'Workspace\PlanSubscriptionController@resubscribe')
            ->middleware('throttle:30,1')->name('plan.resubscribe');
        Route::get('{workspaceUid}/plan/resubscribe/return', 'Workspace\PlanSubscriptionController@resubscribeReturn')
            ->middleware('throttle:30,1')->name('plan.resubscribe-return');
        // Redirects to Stripe's hosted Billing Portal; no card detail ever
        // reaches this application.
        Route::get('{workspaceUid}/plan/payment-method', 'Workspace\PlanSubscriptionController@paymentMethod')
            ->middleware('throttle:30,1')->name('plan.payment-method');
        // The account's members, roles and Business access (Settings → Team).
        Route::get('{workspaceUid}/team', 'Workspace\WorkspaceController@team')->name('team.show');
        // The account's own Settings hub (the Agency account's settings).
        Route::get('{workspaceUid}/settings', 'Workspace\WorkspaceController@settings')->name('settings.show');
        Route::post('{workspaceUid}/rename', 'Workspace\WorkspaceController@rename')->name('rename');
        Route::post('{workspaceUid}/deactivate', 'Workspace\WorkspaceController@deactivate')->name('deactivate');
        Route::post('{workspaceUid}/reactivate', 'Workspace\WorkspaceController@reactivate')->name('reactivate');

        // RFC-003 Milestone 4 Slice 4D: Business creation inside an existing Workspace.
        Route::post('{workspaceUid}/businesses', 'Workspace\WorkspaceController@storeBusiness')->name('businesses.store');

        // Implementation Contract 07 §6/§12 — Agency-side send/revoke of a
        // client Workspace invitation. Authority (owner or active
        // Admin/Staff of this exact Agency Workspace) is asserted inside
        // ClientInvitationManager, not here.
        Route::post('{workspaceUid}/client-invitations', 'Workspace\ClientInvitationController@store')->name('client-invitations.store');
        Route::post('{workspaceUid}/client-invitations/{invitationUid}/revoke', 'Workspace\ClientInvitationController@revoke')->name('client-invitations.revoke');

        // Implementation Contract 08A §12 — the Agency-facing Clients
        // list/detail screen and its View As entry point. A thin
        // consumption layer: authority/eligibility both delegate to
        // AgencyClientRelationshipManager's own canonical methods inside
        // the controller, never reimplemented here. "Invite Client" reuses
        // the client-invitations.store route above (Contract 07's own
        // send endpoint) — no separate invitation-write route exists.
        Route::get('{workspaceUid}/clients', 'Agency\AgencyClientsController@index')->name('clients.index');
        Route::get('{workspaceUid}/clients/{clientWorkspaceUid}', 'Agency\AgencyClientsController@show')->name('clients.show');
        Route::post('{workspaceUid}/clients/{clientWorkspaceUid}/view-as', 'Agency\AgencyClientsController@viewAs')->name('clients.view-as');

        // Implementation Contract 09 §6.2/§7 — the Agency owner's own
        // AgencyRebill consent grant/revoke. Deliberately separate from the
        // existing Client/legacy payer selector (business/workspace only,
        // Enums\Usage\PayerType) — authority and the audit trail both live
        // in BillingProfileManager, never reimplemented here.
        Route::post('{workspaceUid}/clients/{clientWorkspaceUid}/agency-rebill', 'Agency\AgencyClientsController@assignAgencyRebill')->name('clients.agency-rebill.assign');
        Route::post('{workspaceUid}/clients/{clientWorkspaceUid}/agency-rebill/revoke', 'Agency\AgencyClientsController@revokeAgencyRebill')->name('clients.agency-rebill.revoke');

        // Contract 09 §12 — the Agency owner's own funding surface for a
        // linked client's usage wallet. Genuinely needed outside View As
        // (which deliberately pauses billing/funding, Contract 08A) since
        // the client's own Usage & Billing route requires real Client
        // Workspace access the Agency owner does not have.
        // AgencyClientFundingController delegates every authorization and
        // financial decision to the same BillingProfileManager/
        // UsageBillingCheckoutManager the client's own top-up flow uses.
        Route::post('{workspaceUid}/clients/{clientWorkspaceUid}/funding/top-up', 'Agency\AgencyClientFundingController@initiateTopUp')
            ->middleware('throttle:30,1')->name('clients.funding.top-up.initiate');
        Route::get('{workspaceUid}/clients/{clientWorkspaceUid}/funding/top-up/confirm/{attempt}', 'Agency\AgencyClientFundingController@confirmFromReturn')->name('clients.funding.top-up.confirm');

        // RFC-005 Funding Provider-Flow Correction Contract §9/§11 — the
        // separate, contract-named surface for establishing the Agency's
        // own provider customer/payment method, never lazily inside
        // top-up initiation. Mirrors
        // businesses.usage-billing.payment-method.setup-intent/.confirm
        // exactly, scoped to the Agency Workspace via
        // PaymentInstrumentManager, not reimplemented.
        Route::post('{workspaceUid}/clients/{clientWorkspaceUid}/funding/payment-method/setup-intent', 'Agency\AgencyClientFundingController@createSetupIntent')
            ->middleware('throttle:30,1')->name('clients.funding.payment-method.setup-intent');
        Route::post('{workspaceUid}/clients/{clientWorkspaceUid}/funding/payment-method/confirm', 'Agency\AgencyClientFundingController@confirmSetupIntent')
            ->middleware('throttle:30,1')->name('clients.funding.payment-method.confirm');

        /*
        |----------------------------------------------------------------------
        | Lane C §C8 — the AGENCY's own SaaS surface: the Stripe account that
        | receives its resale revenue, its resale plans, the offers it makes to
        | managed clients, and what it is earning.
        |
        | Reading is agency-team work (Blueprint §28). Every WRITE here is the
        | agency OWNER's alone, asserted inside the managers so no call site can
        | skip it; the controller answers 404 first so an actor who may not act
        | never learns the surface exists.
        |
        | NOTHING HERE CHARGES A CLIENT. The one action that does lives on the
        | client's own surface below, because financial consent belongs to
        | whoever is being charged (§C6).
        |----------------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/agency/saas')->name('agency.saas.')->group(function () {
            Route::get('stripe', 'Agency\AgencySaasController@stripe')->name('stripe');
            Route::post('stripe/connect', 'Agency\AgencySaasController@connect')
                ->middleware('throttle:30,1')->name('stripe.connect');
            Route::post('stripe/resume', 'Agency\AgencySaasController@resumeOnboarding')
                ->middleware('throttle:30,1')->name('stripe.resume');
            Route::post('stripe/sync', 'Agency\AgencySaasController@syncConnection')
                ->middleware('throttle:30,1')->name('stripe.sync');
            // P1-C — the automatic status-polling fallback's own endpoint.
            // A higher route-level rate limit than the write actions above:
            // AgencyStripeConnectManager::refreshForStatusPoll()'s own
            // server-side freshness window (15s) is what actually bounds
            // real Stripe calls; this ceiling only guards against a
            // genuinely runaway client.
            Route::post('stripe/status-poll', 'Agency\AgencySaasController@stripeStatus')
                ->middleware('throttle:60,1')->name('stripe.status-poll');
            Route::post('stripe/disconnect', 'Agency\AgencySaasController@disconnect')
                ->middleware('throttle:30,1')->name('stripe.disconnect');
            // "Connect existing Stripe account" — Stripe's own hosted OAuth
            // flow. GET: a plain navigation (an authenticated link, not a
            // state-changing form — it makes no provider call and mutates
            // nothing by itself beyond recording the pending attempt). The
            // CALLBACK is deliberately NOT here — see the single fixed
            // route below (Task 1: Stripe's OAuth settings register exactly
            // one redirect_uri per platform, so it cannot vary by Agency).
            Route::get('stripe/connect-existing', 'Agency\AgencySaasController@connectExistingStart')
                ->middleware('throttle:30,1')->name('stripe.connect-existing');

            Route::get('plans', 'Agency\AgencySaasController@plans')->name('plans');
            Route::post('plans', 'Agency\AgencySaasController@storePlan')
                ->middleware('throttle:30,1')->name('plans.store');
            Route::post('plans/{planUid}', 'Agency\AgencySaasController@updatePlan')
                ->middleware('throttle:30,1')->name('plans.update');
            Route::post('plans/{planUid}/price', 'Agency\AgencySaasController@bindPrice')
                ->middleware('throttle:30,1')->name('plans.price');
            Route::post('plans/{planUid}/publish', 'Agency\AgencySaasController@publishPlan')
                ->middleware('throttle:30,1')->name('plans.publish');
            Route::post('plans/{planUid}/unpublish', 'Agency\AgencySaasController@unpublishPlan')
                ->middleware('throttle:30,1')->name('plans.unpublish');

            Route::get('revenue', 'Agency\AgencySaasController@revenue')->name('revenue');

            Route::post('clients/{clientWorkspaceUid}/offer', 'Agency\AgencySaasController@offer')
                ->middleware('throttle:30,1')->name('clients.offer');
            Route::post('clients/{clientWorkspaceUid}/offer/withdraw', 'Agency\AgencySaasController@withdrawOffer')
                ->middleware('throttle:30,1')->name('clients.offer.withdraw');
        });

        /*
        |----------------------------------------------------------------------
        | Agency V1 completion — the AGENCY's own White Label settings: the
        | name, logo, accent colour and support contact its clients see in
        | place of the platform's, in the signed-in client chrome.
        |
        | Reading is Agency-team work; writing is the Agency Workspace OWNER's
        | alone, asserted inside AgencyWhiteLabelManager from the locked
        | Workspace row. The controller answers 404 first for anyone without
        | Agency authority over this exact Workspace. Prohibited under View As
        | (ViewAsProhibitedActions): branding is the Agency's own identity,
        | never something done "as" a client.
        |----------------------------------------------------------------------
        */
        // The Agency's OWN operating workspace (CRM, Calendar, Automations, SEO, Ads):
        // owner-only, asserted inside AgencyOperationsManager. Prohibited under View As.
        Route::post('{workspaceUid}/agency/operations', 'Agency\AgencyOperationsController@enable')
            ->middleware('throttle:30,1')->name('agency.operations.enable');

        Route::get('{workspaceUid}/agency/white-label', 'Agency\AgencyWhiteLabelController@show')
            ->name('agency.white-label.show');
        // White Label → Analytics: the Agency's own landing-page funnel (read-only, same authority as the other tabs).
        Route::get('{workspaceUid}/agency/white-label/analytics', 'Agency\AgencyWebsiteAnalyticsController@show')
            ->name('agency.white-label.analytics');
        // Client SEO (docs/product/AGENCY-SEO-BOARD.md): every managed client's SEO on one page, and bulk approval of their
        // Google drafts. Same Agency authority as Clients (404 otherwise).
        Route::get('{workspaceUid}/agency/seo', 'Agency\AgencySeoController@overview')->name('agency.seo.index');
        // Agency SEO automation (docs/seo/AGENCY-SEO-IMPLEMENTATION.md): screens, then the actions on them.
        foreach (['approvals', 'clients', 'rankings', 'keywords', 'content', 'reviews', 'reports', 'activity', 'automation', 'presets'] as $screen) {
            Route::get('{workspaceUid}/agency/seo/'.$screen, 'Agency\AgencySeoController@'.$screen)->name('agency.seo.'.$screen);
        }
        // Google Business Profile Autopilot (docs/seo/GBP-AUTOPILOT.md).
        Route::get('{workspaceUid}/agency/seo/gbp', 'Agency\AgencyGbpController@index')->name('agency.seo.gbp');
        Route::get('{workspaceUid}/agency/seo/gbp-prepare', 'Agency\AgencyGbpController@prepareForm')->name('agency.seo.gbp.prepare-form');
        Route::get('{workspaceUid}/agency/seo/gbp-prepare/{run}', 'Agency\AgencyGbpController@prepareResults')->whereUuid('run')->name('agency.seo.gbp.prepare-results');
        Route::get('{workspaceUid}/agency/seo/gbp/prepare', 'Agency\AgencyGbpController@prepareBack');
        Route::get('{workspaceUid}/agency/seo/gbp/{businessUid}', 'Agency\AgencyGbpController@client')->name('agency.seo.gbp.client');
        Route::get('{workspaceUid}/agency/seo/gbp/{businessUid}/preview', 'Agency\AgencyGbpController@preview')->middleware('throttle:20,1')->name('agency.seo.gbp.preview');
        Route::middleware('throttle:60,1')->prefix('{workspaceUid}/agency/seo/gbp')->name('agency.seo.gbp.')->group(function () {
            Route::post('bulk', 'Agency\AgencyGbpController@bulk')->name('bulk');
            Route::post('prepare', 'Agency\AgencyGbpController@prepare')->name('prepare');
            Route::post('defaults', 'Agency\AgencyGbpController@defaults')->name('defaults');
            Route::post('{businessUid}/settings', 'Agency\AgencyGbpController@settings')->name('settings');
            Route::post('{businessUid}/authorize', 'Agency\AgencyGbpController@authorizeOperation')->name('authorize');
            Route::post('{businessUid}/revoke', 'Agency\AgencyGbpController@revoke')->name('revoke');
            Route::post('{businessUid}/change', 'Agency\AgencyGbpController@change')->name('change');
            Route::post('{businessUid}/changes/{changeUid}/restore', 'Agency\AgencyGbpController@restore')->name('restore');
            Route::post('{businessUid}/changes/{changeUid}/acknowledge', 'Agency\AgencyGbpController@acknowledge')->name('acknowledge');
            Route::post('{businessUid}/offer', 'Agency\AgencyGbpController@offer')->name('offer');
            Route::post('{businessUid}/media', 'Agency\AgencyGbpController@media')->name('media');
        });
        Route::get('{workspaceUid}/agency/seo/client/{businessUid}', 'Agency\AgencySeoController@client')->name('agency.seo.client');
        Route::get('{workspaceUid}/agency/seo/client/{businessUid}/patch', 'Agency\AgencySeoController@patch')->name('agency.seo.patch');
        Route::get('{workspaceUid}/agency/seo/client/{businessUid}/report.pdf', 'Agency\AgencySeoConnectionsController@pdf')->name('agency.seo.client.pdf');
        Route::get('{workspaceUid}/agency/seo/tasks/{taskUid}/preview', 'Agency\AgencySeoConnectionsController@preview')->name('agency.seo.tasks.preview');
        Route::middleware('throttle:60,1')->group(function () {
            Route::get('{workspaceUid}/agency/seo/client/{businessUid}/google/{product}/connect', 'Agency\AgencySeoConnectionsController@connect')->name('agency.seo.client.google.connect');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/google/{product}/property', 'Agency\AgencySeoConnectionsController@property')->name('agency.seo.client.google.property');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/google/{product}/disconnect', 'Agency\AgencySeoConnectionsController@disconnect')->name('agency.seo.client.google.disconnect');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/authorize/{kind}', 'Agency\AgencySeoConnectionsController@authorizeKind')
                ->whereIn('kind', ['keyword_research', 'geo_schedule', 'ai_content', 'report_email'])->name('agency.seo.client.authorize');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/revoke/{kind}', 'Agency\AgencySeoConnectionsController@revoke')
                ->whereIn('kind', ['keyword_research', 'geo_schedule', 'ai_content', 'report_email'])->name('agency.seo.client.revoke');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/research', 'Agency\AgencySeoConnectionsController@research')->name('agency.seo.client.research');
        });
        Route::middleware('throttle:120,1')->group(function () {
            Route::post('{workspaceUid}/agency/seo/tasks/bulk', 'Agency\AgencySeoActionController@bulk')->name('agency.seo.tasks.bulk');
            Route::post('{workspaceUid}/agency/seo/tasks/{taskUid}/{action}', 'Agency\AgencySeoActionController@task')
                ->whereIn('action', ['approve', 'reject', 'snooze', 'edit', 'done', 'retry', 'rollback'])->name('agency.seo.tasks.act');
            Route::post('{workspaceUid}/agency/seo/pause', 'Agency\AgencySeoActionController@pause')->name('agency.seo.pause');
            Route::post('{workspaceUid}/agency/seo/presets/activate', 'Agency\AgencySeoActionController@activatePreset')->name('agency.seo.presets.activate');
            Route::post('{workspaceUid}/agency/seo/presets/policy', 'Agency\AgencySeoActionController@presetPolicy')->name('agency.seo.presets.policy');
            Route::post('{workspaceUid}/agency/seo/presets/remove', 'Agency\AgencySeoActionController@removePreset')->name('agency.seo.presets.remove');
            Route::post('{workspaceUid}/agency/seo/settings', 'Agency\AgencySeoActionController@settings')->name('agency.seo.settings');
            Route::post('{workspaceUid}/agency/seo/audit', 'Agency\AgencySeoActionController@audit')->name('agency.seo.audit');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/settings', 'Agency\AgencySeoActionController@clientSettings')->name('agency.seo.client.settings');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/scan', 'Agency\AgencySeoActionController@scan')->name('agency.seo.client.scan');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/competitor', 'Agency\AgencySeoActionController@competitor')->name('agency.seo.client.competitor');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/report', 'Agency\AgencySeoActionController@report')->name('agency.seo.client.report');
            Route::post('{workspaceUid}/agency/seo/client/{businessUid}/share', 'Agency\AgencySeoActionController@share')->name('agency.seo.client.share');
        });
        Route::get('{workspaceUid}/agency/seo/{businessUid}/report', 'Agency\AgencySeoBoardController@report')->name('agency.seo.report');
        Route::post('{workspaceUid}/agency/seo/approve', 'Agency\AgencySeoBoardController@approve')
            ->middleware('throttle:30,1')->name('agency.seo.approve');
        Route::post('{workspaceUid}/agency/white-label', 'Agency\AgencyWhiteLabelController@update')
            ->middleware('throttle:30,1')->name('agency.white-label.update');
        Route::post('{workspaceUid}/agency/white-label/domain', 'Agency\AgencyWhiteLabelController@attachDomain')
            ->middleware('throttle:20,1')->name('agency.white-label.domain.attach');
        Route::post('{workspaceUid}/agency/white-label/domain/check', 'Agency\AgencyWhiteLabelController@checkDomain')
            ->middleware('throttle:20,1')->name('agency.white-label.domain.check');
        Route::delete('{workspaceUid}/agency/white-label/domain', 'Agency\AgencyWhiteLabelController@removeDomain')
            ->middleware('throttle:20,1')->name('agency.white-label.domain.remove');

        // White Label -> Landing Page editor (draft preview + JSON saves). Its own family, listed beside
        // `agency.white-label.` in ViewAsProhibitedActions.
        Route::prefix('{workspaceUid}/agency/site')->name('agency.site.')->group(function () {
            // The draft's own stylesheet (authenticated, tenant-scoped): the draft preview must look like the published
            // site without anything being published first, so it never depends on the public /w/{id}/css route.
            Route::get('preview-css/marketing.css', 'Agency\AgencySiteController@previewCss')->name('preview-css');
            Route::get('preview/{page?}', 'Agency\AgencySiteController@preview')->name('preview');
            Route::post('save', 'Agency\AgencySiteController@save')->middleware('throttle:120,1')->name('save');
            Route::post('step', 'Agency\AgencySiteController@step')->middleware('throttle:120,1')->name('step');
            Route::post('clear-legacy-samples', 'Agency\AgencySiteController@clearLegacySamples')->middleware('throttle:20,1')->name('clear-legacy-samples');
            Route::post('reset-group', 'Agency\AgencySiteController@resetGroup')->middleware('throttle:60,1')->name('reset-group');
            Route::post('booking-type', 'Agency\AgencySiteController@createBookingType')->middleware('throttle:20,1')->name('booking-type');
            Route::post('publish', 'Agency\AgencySiteController@publish')->middleware('throttle:20,1')->name('publish');
            Route::post('unpublish', 'Agency\AgencySiteController@unpublish')->middleware('throttle:20,1')->name('unpublish');
        });

        /*
        |----------------------------------------------------------------------
        | Lane C §C6/§C8 — the CLIENT's own agency-billing surface.
        |
        | THE CONSENT BOUNDARY. `agency-plan.checkout` is the only route in lane
        | C that can start a charge, and it belongs to the payer: owner or
        | active Admin of THIS workspace, never the agency, never agency staff,
        | never a platform administrator, and never through View As. The domain
        | refuses all four; these routes answer 404 first.
        |----------------------------------------------------------------------
        */
        Route::get('{workspaceUid}/agency-plan', 'Workspace\AgencyPlanController@show')->name('agency-plan.show');
        Route::post('{workspaceUid}/agency-plan/checkout', 'Workspace\AgencyPlanController@checkout')
            ->middleware('throttle:30,1')->name('agency-plan.checkout');
        Route::get('{workspaceUid}/agency-plan/return', 'Workspace\AgencyPlanController@checkoutReturn')
            ->middleware('throttle:30,1')->name('agency-plan.return');
        Route::post('{workspaceUid}/agency-plan/change', 'Workspace\AgencyPlanController@changePlan')
            ->middleware('throttle:30,1')->name('agency-plan.change');
        Route::post('{workspaceUid}/agency-plan/cancel', 'Workspace\AgencyPlanController@cancel')
            ->middleware('throttle:30,1')->name('agency-plan.cancel');
        Route::post('{workspaceUid}/agency-plan/resume', 'Workspace\AgencyPlanController@resume')
            ->middleware('throttle:30,1')->name('agency-plan.resume');
        Route::get('{workspaceUid}/agency-plan/payment-method', 'Workspace\AgencyPlanController@paymentMethod')
            ->middleware('throttle:30,1')->name('agency-plan.payment-method');
        Route::post('{workspaceUid}/agency-plan/resubscribe', 'Workspace\AgencyPlanController@resubscribe')
            ->middleware('throttle:30,1')->name('agency-plan.resubscribe');

        // Notify your team (In-app): the complete saved alert behind the bell preview, re-authorized on every view.
        Route::get('{workspaceUid}/businesses/{businessUid}/staff-alerts/{alertId}', 'Business\StaffAlertController@show')->name('businesses.staff-alerts.show');

        // RFC-003 Milestone 4 Slice 4E: Business reassignment between Workspaces.
        Route::post('{workspaceUid}/businesses/{businessUid}/reassign', 'Workspace\WorkspaceController@reassignBusiness')->name('businesses.reassign');

        // Contract 07 correction — the client owner's own Draft -> Active
        // activation step for a newly-provisioned Client Business
        // (ClientBusinessActivationController). Owner-only, by construction
        // of resolveOwnedWorkspace() there — the inviting Agency can never
        // reach this, since the Agency is never this Workspace's owner.
        Route::get('{workspaceUid}/businesses/{businessUid}/activate', 'Workspace\ClientBusinessActivationController@show')->name('businesses.activate.show');
        Route::post('{workspaceUid}/businesses/{businessUid}/activate', 'Workspace\ClientBusinessActivationController@store')->name('businesses.activate.store');

        // RFC-004 Milestone 3: Business-level feature disable-preference toggle.
        Route::post('{workspaceUid}/businesses/{businessUid}/features/{featureKey}/disable', 'Workspace\WorkspaceController@disableBusinessFeature')->name('businesses.features.disable');
        Route::post('{workspaceUid}/businesses/{businessUid}/features/{featureKey}/enable', 'Workspace\WorkspaceController@enableBusinessFeature')->name('businesses.features.enable');

        // RFC-005 Milestone 2: Business-scoped Usage & Billing dashboard.
        Route::get('{workspaceUid}/businesses/{businessUid}/usage-billing', 'Business\UsageBillingController@show')->name('businesses.usage-billing.show');

        // Unified Business Home §8.2 E-4 (slice AI-3): "Explain this change" on
        // Business performance. Queues one interactive-lane insight; never
        // answers synchronously and never available while viewing as a client.
        Route::post('{workspaceUid}/businesses/{businessUid}/performance/explain', 'Business\CooInsightExplainController@store')->name('businesses.performance.explain');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/payer', 'Business\UsageBillingController@updatePayer')->name('businesses.usage-billing.payer');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/billing-contact', 'Business\UsageBillingController@updateBillingContact')->name('businesses.usage-billing.billing-contact');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/spend-cap', 'Business\UsageBillingController@updateSpendCap')->name('businesses.usage-billing.spend-cap');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/feature-limits/{featureKey}', 'Business\UsageBillingController@updateFeatureLimit')->name('businesses.usage-billing.feature-limit');

        // RFC-005 Milestone 3 (Correction Round 1, item 107): payment-method,
        // top-up, and auto-recharge routes.
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/payment-method/setup-intent', 'Business\UsageBillingPaymentMethodController@createSetupIntent')->name('businesses.usage-billing.payment-method.setup-intent');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/payment-method/confirm', 'Business\UsageBillingPaymentMethodController@confirmSetupIntent')->name('businesses.usage-billing.payment-method.confirm');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/payment-method/{instrument}/detach', 'Business\UsageBillingPaymentMethodController@detachInstrument')->name('businesses.usage-billing.payment-method.detach');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/top-up', 'Business\UsageBillingTopUpController@initiate')->name('businesses.usage-billing.top-up.initiate');
        // RFC-005 Funding Provider-Flow Correction Contract §6: the
        // Checkout-hosted return confirmation for a manual top-up attempt.
        Route::get('{workspaceUid}/businesses/{businessUid}/usage-billing/top-up/{attempt}/confirm', 'Business\UsageBillingTopUpController@confirmFromReturn')->name('businesses.usage-billing.top-up.confirm')->whereNumber('attempt');
        Route::post('{workspaceUid}/businesses/{businessUid}/usage-billing/auto-recharge', 'Business\UsageBillingAutoRechargeController@configure')->name('businesses.usage-billing.auto-recharge.configure');

        // RFC-005 Milestone 4: Workspace-scoped additional-slot agreement
        // (renewal/cancellation) surface. Implementation Contract 11 §1/§4/
        // §14 (corrected) retires EVERY entry point that buys new paid slot
        // capacity — both the initial checkout AND the owner-initiated
        // mid-period increase, since requestIncrease() is a real new sale
        // of additional capacity against an existing agreement, not mere
        // renewal/cancellation management. Both routes are removed
        // entirely (unreachable / 404), never left reachable behind a
        // friendly error. Every genuinely non-expansion existing-holder
        // route below (display, checkout-return confirmation, renewal
        // retry, cancellation) is deliberately preserved: this slice
        // freezes new sales, it does not touch already-paid commercial
        // commitments (§9).
        Route::prefix('{workspaceUid}/additional-business-slots')->name('additional-business-slots.')->group(function () {
            Route::get('/', 'Workspace\AdditionalBusinessSlotAgreementController@show')->name('show');
            Route::get('{agreement}/confirm', 'Workspace\AdditionalBusinessSlotAgreementController@confirmFromReturn')->name('confirm')->whereNumber('agreement');
            Route::post('{agreement}/renewals/{charge}/retry', 'Workspace\AdditionalBusinessSlotAgreementController@retryRenewal')->name('retry')->whereNumber('agreement')->whereNumber('charge');
            Route::post('{agreement}/cancel', 'Workspace\AdditionalBusinessSlotAgreementController@requestCancellation')->name('cancel')->whereNumber('agreement');
        });

        // RFC-003 Milestone 4 Slice 4F: Workspace ownership transfer.
        Route::post('{workspaceUid}/ownership/transfer', 'Workspace\WorkspaceController@transferOwnership')->name('ownership.transfer');

        // RFC-003 Milestone 4 Slice 4B: bounded membership management.
        Route::post('{workspaceUid}/members', 'Workspace\WorkspaceController@storeMember')->name('members.store');
        Route::post('{workspaceUid}/members/{memberUid}/role', 'Workspace\WorkspaceController@updateMemberRole')->name('members.role');
        Route::post('{workspaceUid}/members/{memberUid}/access', 'Workspace\WorkspaceController@updateMemberAccess')->name('members.access');
        Route::post('{workspaceUid}/members/{memberUid}/modules', 'Workspace\WorkspaceController@updateMemberModules')->name('members.modules');
        Route::post('{workspaceUid}/members/{memberUid}/deactivate', 'Workspace\WorkspaceController@deactivateMember')->name('members.deactivate');
        Route::post('{workspaceUid}/members/{memberUid}/remove', 'Workspace\WorkspaceController@removeMember')->name('members.remove');
        Route::post('{workspaceUid}/members/{memberUid}/reactivate', 'Workspace\WorkspaceController@reactivateMember')->name('members.reactivate');

        // Settings → Team invitations (people with no account yet): resend / revoke a pending one.
        Route::post('{workspaceUid}/invitations/{invitationUid}/resend', 'Workspace\WorkspaceController@resendInvitation')->middleware('throttle:6,1')->name('invitations.resend');
        Route::post('{workspaceUid}/invitations/{invitationUid}/access', 'Workspace\WorkspaceController@updateInvitationAccess')->name('invitations.access');
        Route::post('{workspaceUid}/invitations/{invitationUid}/revoke', 'Workspace\WorkspaceController@revokeInvitation')->name('invitations.revoke');

        /*
        |----------------------------------------------------------------
        | B4 — Business-scoped Automations
        |----------------------------------------------------------------
        |
        | Canonical address per the B4 contract §2.1, mirroring the B1
        | Outreach group shape. Every action runs Workspace → Business →
        | userCanAccessBusiness() → Automations entitlement → Automation
        | scoped to that Business. {automationUid} is a plain string
        | resolved INSIDE the Business by the controller — deliberately
        | not implicit model binding, so no unscoped lookup exists. See
        | Business\AutomationsController.
        |
        */
        /*
        |----------------------------------------------------------------------
        | B5 Business Analytics (contract §12.1) — one Business-scoped,
        | read-only surface. No {campaign} parameter exists anywhere in it,
        | no export, no per-metric API; `/series` is the bounded chart
        | payload, throttled like the other polling routes.
        |----------------------------------------------------------------------
        */
        /*
        |----------------------------------------------------------------------
        | Customer Experience Slice 1A — a Business's physical locations
        |----------------------------------------------------------------------
        | Settings → Business → Locations. A location is a place INSIDE this
        | Business, never another account. Every write delegates to
        | BusinessLocationManager, the one boundary that asserts location
        | capacity (3 included on Core/Growth, a 4th/5th only with an add-on
        | allocation, 6+ needs Agency) under the Business row lock. There is
        | no purchase route: add-on capacity cannot be bought online while
        | Core/Growth prices are unset.
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/locations')->name('businesses.locations.')->group(function () {
            Route::get('/', 'Business\BusinessLocationsController@index')->name('index');
            Route::get('/create', 'Business\BusinessLocationsController@create')->name('create');
            Route::post('/', 'Business\BusinessLocationsController@store')->name('store');
            Route::get('/{locationUid}/edit', 'Business\BusinessLocationsController@edit')->name('edit');
            Route::post('/{locationUid}/details', 'Business\BusinessLocationsController@update')->name('update');
            Route::post('/{locationUid}/archive', 'Business\BusinessLocationsController@archive')->name('archive');
            Route::post('/{locationUid}/reactivate', 'Business\BusinessLocationsController@reactivate')->name('reactivate');
            Route::post('/{locationUid}/primary', 'Business\BusinessLocationsController@makePrimary')->name('primary');
        });

        /*
        |----------------------------------------------------------------------
        | Settings -> Business -> Services (BusinessService editor)
        |----------------------------------------------------------------------
        | The services THIS Business offers, Business-scoped, so a secondary Business can satisfy the primary-Service
        | readiness step without the customer's one onboarding wizard. Writes go through BusinessServiceManager.
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/services')->name('businesses.services.')->group(function () {
            Route::get('/', 'Business\BusinessServicesController@index')->name('index');
            Route::post('/', 'Business\BusinessServicesController@store')->middleware('throttle:60,1')->name('store');
            Route::post('/{serviceUid}/rename', 'Business\BusinessServicesController@rename')->middleware('throttle:60,1')->name('rename');
            Route::post('/{serviceUid}/activate', 'Business\BusinessServicesController@activate')->middleware('throttle:60,1')->name('activate');
            Route::post('/{serviceUid}/deactivate', 'Business\BusinessServicesController@deactivate')->middleware('throttle:60,1')->name('deactivate');
            Route::post('/{serviceUid}/primary', 'Business\BusinessServicesController@makePrimary')->middleware('throttle:60,1')->name('primary');
        });

        Route::prefix('{workspaceUid}/businesses/{businessUid}/analytics')->name('businesses.analytics.')->group(function () {
            Route::get('/', 'Business\AnalyticsController@overview')->name('overview');
            Route::get('/campaigns', 'Business\AnalyticsController@campaigns')->name('campaigns');
            Route::get('/series', 'Business\AnalyticsController@series')->name('series')->middleware('throttle:60,1');
        });

        /*
        |----------------------------------------------------------------------
        | Google Business Profile Slice A (contract §17.2) — the
        | Business-scoped, READ-ONLY connection and profile-mirror surface.
        |
        | Every action runs Workspace -> Business -> userCanAccessBusiness()
        | -> active Business -> GoogleBusinessProfileModule entitlement ->
        | connection/binding resolved INSIDE that Business. Every failure is
        | 404, never 403.
        |
        | The OAuth callback is registered HERE, inside the authenticated
        | group, so it inherits ['web','auth','can:access_backend',
        | 'twofactor']. It is deliberately NOT in
        | routes/auth.php: it must never authenticate or create a User.
        |
        | No route accepts a redirect_to/return/next/url parameter — there
        | is no open redirect anywhere in GBP. Throttles follow the house
        | inline-middleware convention: connect/refresh consume Google
        | project quota (10/min), callback/locations/bind are cheap but
        | security-sensitive (20/min).
        |
        | disconnect and unbind deliberately skip the ENTITLEMENT step
        | (contract §39.4) so stored credentials can never be trapped by a
        | plan downgrade; neither makes a provider call.
        |----------------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/gbp')->name('businesses.gbp.')->group(function () {
            Route::get('/', 'Business\GoogleBusinessProfileController@overview')->name('index');
            // Multi-location correction — the comparison is addressed by the
            // BINDING, not by the Business. A Business may hold one binding
            // per BusinessLocation, so a Business-addressed comparison could
            // only ever have shown the first one and left every other binding
            // unreachable. {bindingUid} is resolved strictly INSIDE the
            // already-resolved Business (findByUidForBusiness), so a valid
            // binding uid belonging to another Business or Workspace is a 404
            // exactly like an unknown one. There is deliberately no implicit
            // route-model binding anywhere in this group.
            Route::get('/locations/{bindingUid}/comparison', 'Business\GoogleBusinessProfileController@comparison')->name('comparison');
            Route::get('/settings', 'Business\GoogleBusinessProfileController@settings')->name('settings');
            // Correction pass item 9 — connect initiation MUTATES state
            // (connection row, nonce, actor attribution, ledger), so it is
            // a CSRF-protected POST. A plain navigation GET must never be
            // able to create or alter OAuth state. The callback itself
            // stays GET and lives outside this group at the one fixed URI
            // Google can be registered against (item 1).
            Route::post('/connect', 'Business\GoogleBusinessProfileController@connect')->middleware('throttle:10,1')->name('connect');
            Route::get('/locations', 'Business\GoogleBusinessProfileController@candidates')->middleware('throttle:20,1')->name('locations');
            Route::post('/bind', 'Business\GoogleBusinessProfileController@bind')->middleware('throttle:20,1')->name('bind');
            Route::post('/unbind', 'Business\GoogleBusinessProfileController@unbind')->name('unbind');
            Route::post('/disconnect', 'Business\GoogleBusinessProfileController@disconnect')->name('disconnect');
            Route::post('/refresh', 'Business\GoogleBusinessProfileController@refresh')->middleware('throttle:10,1')->name('refresh');
            // Performance Insights V1 — manual and read-only; the result is rendered in the response, never stored.
            Route::post('/performance', 'Business\GoogleBusinessProfileController@loadPerformance')->middleware('throttle:6,1')->name('performance');
        });

        /*
        | Google publishing queue (docs/product/GBP-PUBLISHING.md) — its own group, deliberately outside the contracted
        | `gbp.` route set: posts, photo uploads and review replies wait here until a person approves each item.
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/gbp-queue')->name('businesses.gbp-queue.')->group(function () {
            Route::get('/', 'Business\GbpPublishingController@queue')->name('index');
            Route::post('/approve', 'Business\GbpPublishingController@approve')->middleware('throttle:30,1')->name('approve');
            Route::post('/reject', 'Business\GbpPublishingController@reject')->middleware('throttle:30,1')->name('reject');
            Route::post('/draft', 'Business\GbpPublishingController@draft')->middleware('throttle:6,1')->name('draft');
            Route::post('/autopilot/stop', 'Business\GbpPublishingController@stopAutopilot')->middleware('throttle:12,1')->name('autopilot.stop');
            Route::post('/{itemUid}/update', 'Business\GbpPublishingController@update')->middleware('throttle:60,1')->name('update');
        });

        // A business managing its own Google profile automation (docs/seo/GBP-AUTOPILOT.md).
        Route::prefix('{workspaceUid}/businesses/{businessUid}/google-automation')->name('businesses.gbp-automation.')->group(function () {
            Route::get('/', 'Business\GbpAutomationController@show')->name('show');
            Route::get('/preview', 'Business\GbpAutomationController@preview')->middleware('throttle:20,1')->name('preview');
            Route::middleware('throttle:60,1')->group(function () {
                Route::post('/settings', 'Business\GbpAutomationController@settings')->name('settings');
                Route::post('/pause', 'Business\GbpAutomationController@pause')->name('pause');
                Route::post('/authorize', 'Business\GbpAutomationController@authorizeOperation')->name('authorize');
                Route::post('/revoke', 'Business\GbpAutomationController@revoke')->name('revoke');
                Route::post('/change', 'Business\GbpAutomationController@change')->name('change');
                Route::post('/changes/{changeUid}/restore', 'Business\GbpAutomationController@restore')->name('restore');
                Route::post('/changes/{changeUid}/acknowledge', 'Business\GbpAutomationController@acknowledge')->name('acknowledge');
                Route::post('/offer', 'Business\GbpAutomationController@offer')->name('offer');
                Route::post('/media', 'Business\GbpAutomationController@media')->name('media');
                Route::post('/tasks/{taskUid}/approve', 'Business\GbpAutomationController@approve')->name('approve');
                Route::post('/tasks/{taskUid}/reject', 'Business\GbpAutomationController@reject')->name('reject');
            });
        });

        /*
        |----------------------------------------------------------------------
        | Business Email (Settings → Email) — the Business's own connected
        | Google / Microsoft mailbox and a manual send to a Contact.
        |
        | Every action runs Workspace -> Business -> BusinessRouteAccess ->
        | active Business; every failure is 404, never 403. Connect and send
        | are CSRF-protected POSTs. The OAuth callback lives OUTSIDE this
        | group at the one fixed tenant-free URI (`customer.email.oauth.callback`).
        | Connect / disconnect / send are View-As prohibited
        | (ViewAsProhibitedActions): a viewing agency actor never connects a
        | client's mailbox nor sends mail as the client.
        |----------------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/email')->name('businesses.email.')->group(function () {
            Route::get('/', 'Business\BusinessEmailController@show')->name('show');
            Route::post('/connect/{provider}', 'Business\BusinessEmailController@connect')
                ->whereIn('provider', ['google', 'microsoft'])
                ->middleware('throttle:10,1')
                ->name('connect');
            Route::post('/connect-other', 'Business\BusinessEmailController@connectOther')->middleware('throttle:10,1')->name('connect_other');
            Route::post('/disconnect', 'Business\BusinessEmailController@disconnect')->name('disconnect');
            Route::post('/send', 'Business\BusinessEmailController@send')->middleware('throttle:20,1')->name('send');
            Route::post('/messages/{messageUid}/reply', 'Business\BusinessEmailController@reply')->middleware('throttle:20,1')->name('reply');
        });

        /*
        |----------------------------------------------------------------------
        | SEO Overview (Contract 18, Sub-slice 18A) — READ-ONLY.
        |
        | Every action runs Workspace -> Business -> userCanAccessBusiness()
        | -> active Business -> SeoBasicVisibility entitlement -> view_seo.
        | Every tenancy/entitlement failure is 404, never 403. SeoBasicVisibility
        | is Available (Sub-slice H flipped it) for Core, Growth and Agency.
        |
        | The Overview route itself has no write route and no implicit
        | route-model binding. The later sub-slices live beneath this prefix
        | (keywords, citations, reviews, site-audit, rank targets); Search
        | Console is not built. Nothing here is, or may ever begin with,
        | customer.keywords.
        |----------------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/seo')->name('businesses.seo.')->group(function () {
            Route::get('/', 'Business\SeoController@overview')->name('index');

            // Sub-slice 18E — Citations. Its own controller, so the 18A
            // read-only invariant on SeoController still holds. Reads need
            // view_seo, the write needs manage_seo; both need the SeoModule
            // entitlement (Planned until Sub-slice H, so 404 today). A
            // citation is addressed by (Location uid, directory key), never
            // by a guessable id, and both are resolved through the Business.
            Route::get('/citations', 'Business\SeoCitationController@citations')->name('citations.index');
            Route::put('/citations/{locationUid}/{directoryKey}', 'Business\SeoCitationController@saveCitation')->name('citations.update');
            // Citations V1 — Not applicable / restore, and a Business's own
            // custom directories (manage_seo; Location ACL in the manager).
            Route::post('/citations/{locationUid}/custom', 'Business\SeoCitationController@storeCustom')->middleware('throttle:30,1')->name('citations.custom.store');
            Route::put('/citations/{locationUid}/custom/{directoryKey}', 'Business\SeoCitationController@updateCustom')->middleware('throttle:30,1')->name('citations.custom.update');
            Route::post('/citations/{locationUid}/custom/{directoryKey}/archive', 'Business\SeoCitationController@archiveCustom')->middleware('throttle:30,1')->name('citations.custom.archive');
            Route::post('/citations/{locationUid}/{directoryKey}/applicability', 'Business\SeoCitationController@setApplicability')->middleware('throttle:60,1')->name('citations.applicability');

            // Sub-slice D — SEO keywords (NOT the legacy inbound-SMS
            // customer.keywords.* namespace). Reads need view_seo, writes
            // manage_seo; Location access is enforced by SeoKeywordManager.
            Route::get('/keywords', 'Business\SeoKeywordsController@listing')->name('keywords.index');
            Route::post('/keywords', 'Business\SeoKeywordsController@store')->middleware('throttle:30,1')->name('keywords.store');
            Route::post('/keywords/{keywordUid}/update', 'Business\SeoKeywordsController@update')->middleware('throttle:30,1')->name('keywords.update');
            Route::post('/keywords/{keywordUid}/archive', 'Business\SeoKeywordsController@archive')->middleware('throttle:30,1')->name('keywords.archive');
            Route::post('/keywords/{keywordUid}/reactivate', 'Business\SeoKeywordsController@reactivate')->middleware('throttle:30,1')->name('keywords.reactivate');

            // SEO Keyword Rank Tracking V1 — rank targets (keyword + search
            // geography + device). Gated by the SeoRankTracking entitlement and
            // view_seo / manage_seo; targets resolve only inside the Business and
            // behind the keyword's Location ACL. "Check now" only queues work the
            // budget authority has just reserved.
            Route::get('/keywords/rank-locations', 'Business\SeoRankTargetsController@locationSearch')->middleware('throttle:60,1')->name('keywords.rank-locations');
            Route::post('/keywords/suggestions/track', 'Business\SeoKeywordsController@trackSuggestions')->middleware('throttle:10,1')->name('keywords.rank.track-suggestions');
            Route::post('/keywords/{keywordUid}/rank/track', 'Business\SeoRankTargetsController@track')->middleware('throttle:30,1')->name('keywords.rank.track');
            Route::get('/rank-targets/{targetUid}', 'Business\SeoRankTargetsController@show')->name('rank-targets.show');
            Route::post('/rank-targets/{targetUid}/stop', 'Business\SeoRankTargetsController@stop')->middleware('throttle:30,1')->name('rank-targets.stop');
            Route::post('/rank-targets/{targetUid}/restart', 'Business\SeoRankTargetsController@restart')->middleware('throttle:30,1')->name('rank-targets.restart');
            Route::post('/rank-targets/{targetUid}/check', 'Business\SeoRankTargetsController@check')->middleware('throttle:10,1')->name('rank-targets.check');

            // Sub-slice 18F — Reviews: workflow tracking only (a manual review
            // link per Location and a request ledger with a cooldown). SEO
            // sends nothing and stores no review content. Reads need view_seo,
            // writes manage_seo; both need the SeoModule entitlement (Planned
            // until Sub-slice H, so 404 today). Every record is addressed by uid
            // and resolved through the Business; no redirect or click-tracking.
            // Local SEO "After every event": finished events, the owner's venue/city/photos, and the switch for automatic
            // review requests. view_seo reads, manage_seo writes; SeoModule entitlement; follow-ups by uid inside the Business.
            Route::get('/events', 'Business\LocalSeoEventsController@events')->name('events.index');
            Route::post('/events/settings', 'Business\LocalSeoEventsController@saveSettings')->middleware('throttle:30,1')->name('events.settings');
            Route::post('/events/sync', 'Business\LocalSeoEventsController@sync')->middleware('throttle:10,1')->name('events.sync');
            Route::post('/events/{followUpUid}/complete', 'Business\LocalSeoEventsController@complete')->middleware('throttle:30,1')->name('events.complete');
            Route::post('/events/{followUpUid}/skip', 'Business\LocalSeoEventsController@skip')->middleware('throttle:30,1')->name('events.skip');

            Route::get('/reviews', 'Business\SeoReviewsController@reviews')->name('reviews.index');
            Route::put('/reviews/locations/{locationUid}/link', 'Business\SeoReviewsController@saveLink')->middleware('throttle:30,1')->name('reviews.link.save');
            Route::post('/reviews/locations/{locationUid}/link/clear', 'Business\SeoReviewsController@clearLink')->middleware('throttle:30,1')->name('reviews.link.clear');
            Route::post('/reviews/locations/{locationUid}/requests', 'Business\SeoReviewsController@recordRequest')->middleware('throttle:30,1')->name('reviews.requests.store');
            Route::post('/reviews/requests/{requestUid}/reviewed', 'Business\SeoReviewsController@markReviewed')->middleware('throttle:30,1')->name('reviews.requests.reviewed');
            Route::post('/reviews/requests/{requestUid}/declined', 'Business\SeoReviewsController@markDeclined')->middleware('throttle:30,1')->name('reviews.requests.declined');

            // SEO Backlinks. Reads need view_seo, every write manage_seo; all need the SeoModule entitlement. A record is
            // addressed by uid and resolved through the Business and the actor's Location access. `backlinks.show` is the
            // Backlinks page with one record's drawer open: the Business Home next step links here, so both entry points
            // open the same record in the same drawer. Nothing is sent except by `backlinks.approve`.
            Route::get('/backlinks', 'Business\SeoBacklinksController@listing')->name('backlinks.index');
            Route::post('/backlinks/sources', 'Business\SeoBacklinksController@addSource')->middleware('throttle:20,1')->name('backlinks.sources.store');
            Route::get('/backlinks/{opportunityUid}', 'Business\SeoBacklinksController@show')->name('backlinks.show');
            Route::post('/backlinks/{opportunityUid}/draft', 'Business\SeoBacklinksController@saveDraft')->middleware('throttle:30,1')->name('backlinks.draft');
            Route::post('/backlinks/{opportunityUid}/recipient', 'Business\SeoBacklinksController@setRecipient')->middleware('throttle:30,1')->name('backlinks.recipient');
            Route::post('/backlinks/{opportunityUid}/approve', 'Business\SeoBacklinksController@approve')->middleware('throttle:20,1')->name('backlinks.approve');
            Route::post('/backlinks/{opportunityUid}/dismiss', 'Business\SeoBacklinksController@dismiss')->middleware('throttle:30,1')->name('backlinks.dismiss');
            Route::post('/backlinks/{opportunityUid}/restore', 'Business\SeoBacklinksController@restore')->middleware('throttle:30,1')->name('backlinks.restore');
            Route::post('/backlinks/{opportunityUid}/block-venue', 'Business\SeoBacklinksController@blockVenue')->middleware('throttle:30,1')->name('backlinks.block-venue');

            // Sub-slice 18G — Technical / Website SEO audit. REPORT-ONLY: it
            // reads the immutable published website_revisions snapshot, never
            // fetches a URL, never crawls and never writes a Website table
            // (contract §8.7, §12). Reads need view_seo, the throttled manual
            // re-run needs manage_seo; both need the SeoModule entitlement
            // (Growth and Agency; anything else is 404). The re-run takes no
            // input and names no revision: the server audits whichever
            // revision is published, and re-auditing one is idempotent.
            Route::get('/site-audit', 'Business\SeoAuditController@audit')->name('audit.index');
            Route::post('/site-audit/run', 'Business\SeoAuditController@rerun')->middleware('throttle:6,1')->name('audit.rerun');
            Route::post('/site-audit/pages/{pageUid}/title', 'Business\SeoAuditController@applyTitle')->middleware('throttle:20,1')->name('audit.title.apply');
            Route::post('/site-audit/pages/{pageUid}/description', 'Business\SeoAuditController@applyDescription')->middleware('throttle:20,1')->name('audit.description.apply');

            // SEO Content Engine V1 — SEO -> Content: the Content Plan, Articles, Opportunities and the
            // article editor. Articles (list, editor, preview, publish flow) ride SeoBasicVisibility;
            // Opportunities, the plan's clusters and AI drafting ride SeoModule (404 without it). Reads
            // need view_seo, writes manage_seo. An article is addressed by uid and always resolved
            // through the Business. The AI is reachable from exactly one POST (opportunities.draft).
            Route::prefix('/content')->name('content.')->group(function () {
                Route::get('/', 'Business\SeoContentController@plan')->name('plan');
                Route::get('/articles', 'Business\SeoContentController@articles')->name('articles.index');
                Route::get('/opportunities', 'Business\SeoContentController@opportunities')->name('opportunities');

                // Content Autopilot (Contract 25) - rides SeoModule (404 without it). The Content Profile is the short
                // first-enable flow: only what MotionGrove cannot already know.
                Route::get('/autopilot', 'Business\SeoContentAutopilotController@show')->name('autopilot');
                Route::post('/autopilot/enable', 'Business\SeoContentAutopilotController@enable')->middleware('throttle:20,1')->name('autopilot.enable');
                Route::post('/autopilot/disable', 'Business\SeoContentAutopilotController@disable')->middleware('throttle:20,1')->name('autopilot.disable');
                Route::post('/autopilot/pause', 'Business\SeoContentAutopilotController@pause')->middleware('throttle:20,1')->name('autopilot.pause');
                Route::post('/autopilot/resume', 'Business\SeoContentAutopilotController@resume')->middleware('throttle:20,1')->name('autopilot.resume');
                Route::post('/autopilot/answer', 'Business\SeoContentAutopilotController@answer')->middleware('throttle:20,1')->name('autopilot.answer');
                Route::post('/autopilot/suggestions/{decisionUid}/dismiss', 'Business\SeoContentAutopilotController@dismissSuggestion')->middleware('throttle:30,1')->name('autopilot.suggestion.dismiss');
                Route::get('/autopilot/profile', 'Business\SeoContentAutopilotController@profile')->name('autopilot.profile');
                Route::post('/autopilot/profile', 'Business\SeoContentAutopilotController@saveProfile')->middleware('throttle:30,1')->name('autopilot.profile.save');

                Route::post('/opportunities/draft', 'Business\SeoContentArticleController@opportunityDraft')->middleware('throttle:10,1')->name('opportunities.draft');
                Route::post('/opportunities/start', 'Business\SeoContentArticleController@opportunityStart')->middleware('throttle:30,1')->name('opportunities.start');

                Route::get('/articles/create', 'Business\SeoContentArticleController@create')->name('articles.create');
                Route::post('/articles', 'Business\SeoContentArticleController@store')->middleware('throttle:30,1')->name('articles.store');
                Route::post('/markdown-preview', 'Business\SeoContentArticleController@markdownPreview')->middleware('throttle:120,1')->name('markdown-preview');
                Route::get('/articles/{articleUid}/edit', 'Business\SeoContentArticleController@edit')->name('articles.edit');
                Route::post('/articles/{articleUid}/update', 'Business\SeoContentArticleController@update')->middleware('throttle:60,1')->name('articles.update');
                Route::get('/articles/{articleUid}/preview', 'Business\SeoContentArticleController@preview')->name('articles.preview');
                Route::get('/articles/{articleUid}/analysis', 'Business\SeoContentArticleController@analysis')->middleware('throttle:60,1')->name('articles.analysis');
                Route::post('/articles/{articleUid}/publish', 'Business\SeoContentArticleController@publish')->middleware('throttle:30,1')->name('articles.publish');
                Route::post('/articles/{articleUid}/schedule', 'Business\SeoContentArticleController@schedule')->middleware('throttle:30,1')->name('articles.schedule');
                Route::post('/articles/{articleUid}/draft', 'Business\SeoContentArticleController@draft')->middleware('throttle:30,1')->name('articles.draft');
                Route::post('/articles/{articleUid}/discard', 'Business\SeoContentArticleController@discard')->middleware('throttle:30,1')->name('articles.discard');
                Route::post('/articles/{articleUid}/archive', 'Business\SeoContentArticleController@archive')->middleware('throttle:30,1')->name('articles.archive');
                Route::post('/articles/{articleUid}/restore', 'Business\SeoContentArticleController@restore')->middleware('throttle:30,1')->name('articles.restore');
                Route::post('/articles/{articleUid}/reviewed', 'Business\SeoContentArticleController@reviewed')->middleware('throttle:30,1')->name('articles.reviewed');
                Route::post('/articles/{articleUid}/track', 'Business\SeoContentArticleController@track')->middleware('throttle:30,1')->name('articles.track');
            });
        });

        require __DIR__ . '/customer_insights.php';

        /*
        |----------------------------------------------------------------------
        | Growth Center — the evidence-first "what is holding growth back" surface.
        |
        | A READER of the canonical Opportunity Engine, the stored Growth Score
        | history and the Daily Brief. Gate chain: Workspace -> Business ->
        | userCanAccessBusiness() -> active Business -> the AI COO entitlement
        | (404 on any failure, never 403) -> the `business_advisor` capability.
        | Location access is applied inside GrowthOpportunityReader, in SQL,
        | before any list or count. Mutations (snooze/dismiss/reopen) go through
        | OpportunityManager; there is no route that writes another module's data.
        |
        | Distinct from the CRM sales-deal "Opportunities" board, which lives under
        | .../opportunities; this surface lives under .../growth.
        |----------------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/growth')->name('businesses.growth.')->group(function () {
            Route::get('/', 'Business\GrowthCenterController@overview')->name('index');
            Route::get('/brief', 'Business\GrowthCenterController@briefPage')->name('brief');
            Route::get('/score', 'Business\GrowthCenterController@score')->name('score');
            Route::get('/insights', 'Business\GrowthCenterController@insights')->name('insights');
            Route::get('/advisor', 'Business\GrowthCenterController@advisor')->name('advisor');
            Route::post('/advisor', 'Business\GrowthCenterController@ask')->middleware('throttle:10,1')->name('advisor.ask');
            Route::get('/opportunities', 'Business\GrowthCenterController@opportunities')->name('opportunities.index');
            Route::get('/work', 'Business\GrowthCenterController@work')->name('work');
            Route::get('/opportunities/{opportunityUid}', 'Business\GrowthCenterController@show')->name('opportunities.show');
            Route::get('/opportunities/{opportunityUid}/go', 'Business\GrowthCenterController@go')->name('opportunities.go');
            Route::post('/opportunities/{opportunityUid}/snooze', 'Business\GrowthCenterController@snooze')->middleware('throttle:30,1')->name('opportunities.snooze');
            Route::post('/opportunities/{opportunityUid}/dismiss', 'Business\GrowthCenterController@dismiss')->middleware('throttle:30,1')->name('opportunities.dismiss');
            Route::post('/opportunities/{opportunityUid}/reopen', 'Business\GrowthCenterController@reopen')->middleware('throttle:30,1')->name('opportunities.reopen');
            Route::post('/refresh', 'Business\GrowthCenterController@refresh')->middleware('throttle:6,1')->name('refresh');
        });

        /*
        |----------------------------------------------------------------------
        | Google Ads (Google Ads Module V1, contract 23 §7/§8).
        |
        | Every action runs Workspace -> Business -> BusinessRouteAccess ->
        | active Business -> entitlement -> capability. Tenancy/entitlement
        | failures are 404, never 403. Overview, Settings and the connection
        | actions are entitled by ads_basic_visibility OR google_ads_module
        | (Core connects + reads); Budget and every later page (campaigns,
        | keywords, search-terms, leads, recommendations) need google_ads_module
        | only. Reads need view_google_ads; connect, choose the account,
        | disconnect, save the budget target and refresh need manage_google_ads.
        |
        | Every non-GET route under this prefix is View-As prohibited by
        | PATTERN (ViewAsProhibitedActions), so the later mutation routes are
        | covered the moment they are registered.
        |
        | Data pages and mutations: campaigns.*, keywords.*, search-terms.*,
        | leads.*, recommendations.* (contract 23 §19). The sidebar
        | shows each child once its route exists.
        |----------------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/ads')->name('businesses.ads.')->group(function () {
            Route::get('/', 'Business\AdsController@overview')->name('index');
            Route::get('/series', 'Business\AdsController@series')->middleware('throttle:60,1')->name('series');
            Route::get('/budget', 'Business\AdsController@budget')->name('budget');
            // Full-module data pages (contract 23 §19): google_ads_module only, view_google_ads.
            Route::get('/campaigns', 'Business\AdsCampaignsController@listing')->name('campaigns.index');
            Route::get('/campaigns/{campaignUid}', 'Business\AdsCampaignsController@detail')->name('campaigns.show');
            Route::get('/keywords', 'Business\AdsKeywordsController@listing')->name('keywords.index');
            Route::get('/search-terms', 'Business\AdsSearchTermsController@listing')->name('search-terms.index');
            Route::get('/leads', 'Business\AdsLeadsController@listing')->name('leads.index');
            Route::get('/recommendations', 'Business\AdsRecommendationsController@listing')->name('recommendations.index');

            // Safe mutations (contract 23 §6): manage_google_ads, throttled, View-As prohibited by prefix.
            Route::post('/campaigns/{campaignUid}/pause', 'Business\AdsMutationController@pauseCampaign')->middleware('throttle:20,1')->name('campaigns.pause');
            Route::post('/campaigns/{campaignUid}/resume', 'Business\AdsMutationController@resumeCampaign')->middleware('throttle:20,1')->name('campaigns.resume');
            Route::post('/keywords/{keywordUid}/pause', 'Business\AdsMutationController@pauseKeyword')->middleware('throttle:20,1')->name('keywords.pause');
            Route::post('/keywords/{keywordUid}/resume', 'Business\AdsMutationController@resumeKeyword')->middleware('throttle:20,1')->name('keywords.resume');
            Route::post('/search-terms/negative/preview', 'Business\AdsMutationController@previewNegative')->middleware('throttle:20,1')->name('search-terms.negative.preview');
            Route::post('/search-terms/negative', 'Business\AdsMutationController@storeNegative')->middleware('throttle:20,1')->name('search-terms.negative.store');
            Route::post('/search-terms/ignore', 'Business\AdsMutationController@ignoreTerm')->middleware('throttle:20,1')->name('search-terms.ignore');
            Route::post('/search-terms/unignore', 'Business\AdsMutationController@unignoreTerm')->middleware('throttle:20,1')->name('search-terms.unignore');

            Route::get('/settings', 'Business\AdsConnectionController@settings')->name('settings');
            Route::post('/settings', 'Business\AdsConnectionController@saveSettings')->middleware('throttle:20,1')->name('settings.update');
            Route::post('/connect', 'Business\AdsConnectionController@connect')->middleware('throttle:10,1')->name('connect');
            Route::get('/accounts', 'Business\AdsConnectionController@accounts')->middleware('throttle:20,1')->name('accounts');
            Route::post('/accounts/select', 'Business\AdsConnectionController@selectAccount')->middleware('throttle:20,1')->name('accounts.select');
            Route::post('/disconnect', 'Business\AdsConnectionController@disconnect')->name('disconnect');
            Route::post('/refresh', 'Business\AdsConnectionController@refresh')->middleware('throttle:10,1')->name('refresh');

            // Cross-channel Ads Overview (Meta Ads V1, contract 24 §9): per-provider cached figures, never blended.
            Route::get('/overview', 'Business\Ads\AdsOverviewController@overview')->name('overview');

            // Acquisition Purpose V1: Goals & economics (what the ads are for, what a good result costs, which
            // campaign serves which goal). GET needs a provider read capability, every POST a provider manage
            // capability; the `ads.` prefix makes every POST View-As prohibited.
            Route::get('/goals', 'Business\Ads\AdsGoalsController@show')->name('goals');
            Route::post('/goals', 'Business\Ads\AdsGoalsController@store')->middleware('throttle:20,1')->name('goals.store');
            Route::post('/goals/campaigns', 'Business\Ads\AdsGoalsController@assignCampaign')->middleware('throttle:60,1')->name('goals.campaigns');
            Route::post('/goals/{purposeUid}/economics', 'Business\Ads\AdsGoalsController@saveEconomics')->middleware('throttle:20,1')->name('goals.economics');
            Route::post('/goals/{purposeUid}/links', 'Business\Ads\AdsGoalsController@saveLinks')->middleware('throttle:20,1')->name('goals.links');
            Route::post('/goals/{purposeUid}/active', 'Business\Ads\AdsGoalsController@toggle')->middleware('throttle:20,1')->name('goals.toggle');

            // Meta Ads (contract 24). Tenancy/entitlement 404; view_meta_ads for reads, manage_meta_ads
            // for connect/accounts/select/settings/refresh/pause/resume. Non-GET is View-As prohibited by prefix.
            Route::get('/meta', 'Business\MetaAdsController@overview')->name('meta.index');
            Route::get('/meta/series', 'Business\MetaAdsController@series')->middleware('throttle:60,1')->name('meta.series');
            Route::get('/meta/campaigns', 'Business\MetaAdsCampaignsController@listing')->name('meta.campaigns.index');
            Route::get('/meta/campaigns/{campaignUid}', 'Business\MetaAdsCampaignsController@detail')->name('meta.campaigns.show');
            Route::get('/meta/ad-sets', 'Business\MetaAdsAdSetsController@listing')->name('meta.ad-sets.index');
            Route::get('/meta/ads', 'Business\MetaAdsAdsController@listing')->name('meta.ads.index');
            Route::get('/meta/recommendations', 'Business\MetaAdsRecommendationsController@listing')->name('meta.recommendations.index');
            Route::get('/meta/leads', 'Business\MetaAdsLeadsController@listing')->name('meta.leads.index');

            Route::post('/meta/campaigns/{campaignUid}/pause', 'Business\MetaAdsMutationController@campaignPause')->middleware('throttle:20,1')->name('meta.campaigns.pause');
            Route::post('/meta/campaigns/{campaignUid}/resume', 'Business\MetaAdsMutationController@campaignResume')->middleware('throttle:20,1')->name('meta.campaigns.resume');
            Route::post('/meta/ad-sets/{adSetUid}/pause', 'Business\MetaAdsMutationController@adSetPause')->middleware('throttle:20,1')->name('meta.ad-sets.pause');
            Route::post('/meta/ad-sets/{adSetUid}/resume', 'Business\MetaAdsMutationController@adSetResume')->middleware('throttle:20,1')->name('meta.ad-sets.resume');
            Route::post('/meta/ads/{adUid}/pause', 'Business\MetaAdsMutationController@adPause')->middleware('throttle:20,1')->name('meta.ads.pause');
            Route::post('/meta/ads/{adUid}/resume', 'Business\MetaAdsMutationController@adResume')->middleware('throttle:20,1')->name('meta.ads.resume');

            Route::get('/meta/settings', 'Business\MetaAdsConnectionController@settings')->name('meta.settings');
            Route::post('/meta/settings', 'Business\MetaAdsConnectionController@saveSettings')->middleware('throttle:20,1')->name('meta.settings.update');
            Route::post('/meta/connect', 'Business\MetaAdsConnectionController@connect')->middleware('throttle:10,1')->name('meta.connect');
            Route::get('/meta/accounts', 'Business\MetaAdsConnectionController@accounts')->middleware('throttle:20,1')->name('meta.accounts');
            Route::post('/meta/accounts/select', 'Business\MetaAdsConnectionController@selectAccount')->middleware('throttle:20,1')->name('meta.accounts.select');
            Route::post('/meta/disconnect', 'Business\MetaAdsConnectionController@disconnect')->name('meta.disconnect');
            Route::post('/meta/refresh', 'Business\MetaAdsConnectionController@refresh')->middleware('throttle:10,1')->name('meta.refresh');
        });

        /*
        |----------------------------------------------------------------
        | Global Search (Blueprint §7/§24) — the top-bar search across
        | Contacts, Opportunities, Conversations and transactional
        | documents, all inside the current selected Business only. No
        | single feature gates this route: each domain carries its own
        | permission/entitlement/Location authorization inside
        | GlobalSearchCoordinator's sources (Contract 17 §12.G).
        |----------------------------------------------------------------
        */
        Route::get('{workspaceUid}/businesses/{businessUid}/search', 'Business\GlobalSearchController@search')
            ->middleware('throttle:60,1')
            ->name('businesses.search');

        Route::prefix('{workspaceUid}/businesses/{businessUid}/documents')->name('businesses.documents.')->group(function () {
            Route::get('/', 'Business\DocumentsController@listing')->name('index');
            Route::post('/', 'Business\DocumentsController@store')->name('store');
            Route::get('{documentUid}', 'Business\DocumentsController@show')->name('show');
            Route::patch('{documentUid}', 'Business\DocumentsController@update')->name('update');
            Route::post('{documentUid}/catalog-lines', 'Business\DocumentsController@catalogLine')->name('catalog-lines.store');
            Route::post('{documentUid}/custom-lines', 'Business\DocumentsController@customLine')->name('custom-lines.store');
            Route::delete('{documentUid}/lines/{lineUid}', 'Business\DocumentsController@removeLine')->name('lines.destroy');
            Route::put('{documentUid}/lines/order', 'Business\DocumentsController@reorder')->name('lines.order');
            Route::put('{documentUid}/schedule', 'Business\DocumentsController@schedule')->name('schedule.update');
            // Sub-slice C §7.1 — send freezes the draft into an issued version
            // and rotates the secure link (invalidating every earlier one);
            // revise opens version N+1 on an already-sent document.
            Route::post('{documentUid}/send', 'Business\DocumentsController@send')->middleware('throttle:30,1')->name('send');
            Route::post('{documentUid}/revise', 'Business\DocumentsController@revise')->middleware('throttle:30,1')->name('revise');
            // Re-deliver the CURRENT issued version's link (rotates the token,
            // changes no content) — the recovery path for a lost email.
            Route::post('{documentUid}/resend', 'Business\DocumentsController@resend')->middleware('throttle:30,1')->name('resend');
            Route::post('{documentUid}/void', 'Business\DocumentsController@void')->name('void');
            // Sub-slice F §7.4/§6.1 — refund one captured payment. Same single
            // `payments_contracts` capability as every route above plus an
            // explicit confirmation field; NOT owner-only (that is §6.2's rule
            // for connecting Stripe, not for refunding). The payment is named
            // by OUR uid and re-scoped to the document; no Stripe identifier
            // is ever accepted from the browser. Throttled like the other
            // actions that reach the provider.
            Route::post('{documentUid}/payments/{paymentUid}/refund', 'Business\DocumentsController@refund')->middleware('throttle:30,1')->name('payments.refund');

            // Contract 17B — the Proposal / Contract visual editor. The same
            // gate chain as every route above (DocumentEditorController uses the
            // same ResolvesBusinessDocuments trait); JSON endpoints answer with
            // explicit 200/404/409/422 and require `expected_lock_version`.
            Route::get('editor/contacts', 'Business\DocumentEditorController@contactSearch')->middleware('throttle:60,1')->name('editor.contacts.search');
            Route::get('{documentUid}/editor', 'Business\DocumentEditorController@edit')->name('editor.edit');
            Route::get('{documentUid}/editor/preview', 'Business\DocumentEditorController@preview')->middleware('throttle:60,1')->name('editor.preview');
            Route::put('{documentUid}/editor/blocks', 'Business\DocumentEditorController@blocks')->middleware('throttle:240,1')->name('editor.blocks');
            Route::put('{documentUid}/editor/plan', 'Business\DocumentEditorController@plan')->middleware('throttle:120,1')->name('editor.plan');
            Route::post('{documentUid}/editor/lines/catalog', 'Business\DocumentEditorController@catalogLine')->middleware('throttle:120,1')->name('editor.lines.catalog');
            Route::post('{documentUid}/editor/lines/custom', 'Business\DocumentEditorController@customLine')->middleware('throttle:120,1')->name('editor.lines.custom');
            Route::put('{documentUid}/editor/lines/order', 'Business\DocumentEditorController@order')->middleware('throttle:120,1')->name('editor.lines.order');
            Route::patch('{documentUid}/editor/lines/{lineUid}', 'Business\DocumentEditorController@quantity')->middleware('throttle:120,1')->name('editor.lines.quantity');
            Route::delete('{documentUid}/editor/lines/{lineUid}', 'Business\DocumentEditorController@destroyLine')->middleware('throttle:120,1')->name('editor.lines.destroy');
            Route::get('{documentUid}/editor/catalog', 'Business\DocumentEditorController@catalogSearch')->middleware('throttle:60,1')->name('editor.catalog.search');
            Route::post('{documentUid}/editor/catalog', 'Business\DocumentEditorController@catalogStore')->middleware('throttle:30,1')->name('editor.catalog.store');
            Route::get('{documentUid}/editor/contact-dates', 'Business\DocumentEditorController@contactDates')->middleware('throttle:60,1')->name('editor.contact.dates');
            Route::post('{documentUid}/editor/upgrade', 'Business\DocumentEditorController@upgrade')->middleware('throttle:30,1')->name('editor.upgrade');
            Route::post('{documentUid}/editor/send', 'Business\DocumentEditorController@send')->middleware('throttle:30,1')->name('editor.send');
            Route::post('{documentUid}/editor/save-template', 'Business\DocumentEditorController@saveTemplate')->middleware('throttle:30,1')->name('editor.save-template');
        });

        /*
        |----------------------------------------------------------------
        | Contract 17B §6 — the Business's proposal / contract template
        | library and template editor. Same gate chain as the documents
        | group (Workspace -> Business -> payments_contracts capability ->
        | PaymentsContracts entitlement); a template is addressed by uid
        | INSIDE the Business (foreign / forged = 404). Templates hold the
        | layout only: never a Contact, product, price or payment plan.
        |----------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/document-templates')->name('businesses.document-templates.')->group(function () {
            Route::get('/', 'Business\DocumentTemplatesController@library')->name('index');
            Route::post('/', 'Business\DocumentTemplatesController@create')->middleware('throttle:30,1')->name('create');
            Route::get('{templateUid}/editor', 'Business\DocumentTemplatesController@edit')->name('edit');
            Route::get('{templateUid}/preview', 'Business\DocumentTemplatesController@preview')->middleware('throttle:60,1')->name('preview');
            Route::put('{templateUid}/blocks', 'Business\DocumentTemplatesController@blocks')->middleware('throttle:240,1')->name('blocks');
            Route::post('{templateUid}/duplicate', 'Business\DocumentTemplatesController@duplicate')->middleware('throttle:30,1')->name('duplicate');
            Route::post('{templateUid}/archive', 'Business\DocumentTemplatesController@archive')->middleware('throttle:30,1')->name('archive');
            Route::post('{templateUid}/restore', 'Business\DocumentTemplatesController@restore')->middleware('throttle:30,1')->name('restore');
        });

        /*
        |----------------------------------------------------------------------
        | Implementation Contract 17 Sub-slice D — Stripe Connect onboarding
        | for money lane B. The Business's OWN connected account is the
        | merchant of record; the platform never intermediates its revenue.
        |
        | Same gate chain as the documents group above (Workspace -> Business
        | -> access -> Active -> `payments_contracts` -> the PaymentsContracts
        | entitlement, which is Planned until Sub-slice G, so every route here
        | is 404 today). The three mutating actions are additionally
        | OWNER-ONLY (§6.2), enforced server-side in StripeConnectManager.
        |
        | No route takes a connected-account id: the account is always read
        | from the Business's own row, so a browser can never name or
        | substitute another Business's Stripe account. There is no payment,
        | PaymentIntent or webhook route here — those are Sub-slices E and F.
        |----------------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/payments/connect')->name('businesses.payments.connect.')->group(function () {
            Route::get('/', 'Business\BusinessPaymentsController@show')->name('show');
            // Each mutating action reaches Stripe, so all three are throttled
            // at the same rate the other Business write surfaces use.
            Route::post('/', 'Business\BusinessPaymentsController@connect')->middleware('throttle:30,1')->name('start');
            Route::post('/existing', 'Business\BusinessPaymentsController@connectExisting')->middleware('throttle:30,1')->name('existing');
            Route::get('/resume', 'Business\BusinessPaymentsController@resume')->middleware('throttle:30,1')->name('resume');
            Route::post('/refresh', 'Business\BusinessPaymentsController@refresh')->middleware('throttle:30,1')->name('refresh');
            Route::post('/disconnect', 'Business\BusinessPaymentsController@disconnect')->middleware('throttle:30,1')->name('disconnect');
        });

        /*
        |----------------------------------------------------------------
        | Automations V2-E — visual workflows (contract §20.2)
        |----------------------------------------------------------------
        |
        | REGISTERED BEFORE THE B4 GROUP BELOW, AND THAT ORDER IS LOAD-BEARING.
        | B4 declares `GET automations/{automationUid}`. Registered after it,
        | every `automations/workflows...` URL would be captured by that
        | wildcard with automationUid = "workflows" and answered by the wrong
        | controller. Laravel matches in registration order, so this group
        | must come first — a test pins it.
        |
        | Every action runs the full chain (§14.1) inside
        | ResolvesAutomationWorkflows: permission → Account → Business inside
        | it → access → active → Automations entitlement → workflow inside that
        | Business. No implicit route-model binding anywhere in the group.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/automations/workflows')->name('businesses.automations.workflows.')->group(function () {
            Route::get('/', 'Business\AutomationWorkflowsController@listing')->name('index');
            Route::post('/', 'Business\AutomationWorkflowsController@store')->name('store');
            // "New workflow" — V2-D's list links here. Not in §20.2's table; it
            // MUST precede /{workflowUid}, or "new" is read as a workflow uid.
            Route::get('/new', 'Business\AutomationWorkflowsController@create')->name('create');
            Route::get('/{workflowUid}', 'Business\AutomationWorkflowsController@show')->name('show');
            Route::get('/{workflowUid}/settings', 'Business\AutomationWorkflowsController@settings')->name('settings');
            Route::get('/{workflowUid}/snippets', 'Business\AutomationWorkflowsController@snippets')->middleware('throttle:60,1')->name('snippets');
            Route::post('/{workflowUid}/pause', 'Business\AutomationWorkflowsController@pause')->name('pause');
            Route::post('/{workflowUid}/resume', 'Business\AutomationWorkflowsController@resume')->name('resume');
            Route::post('/{workflowUid}/archive', 'Business\AutomationWorkflowsController@archive')->name('archive');

            Route::get('/{workflowUid}/draft', 'Business\AutomationWorkflowDraftController@show')->name('draft.show');
            // §14.4 — throttled at the contract's autosave rate.
            Route::put('/{workflowUid}/draft', 'Business\AutomationWorkflowDraftController@autosave')
                ->middleware('throttle:' . \App\Library\Automation\Workflow\WorkflowLimits::MAX_AUTOSAVES_PER_MINUTE . ',1')
                ->name('draft.autosave');
            Route::post('/{workflowUid}/publish', 'Business\AutomationWorkflowDraftController@publish')->name('publish');
            Route::post('/{workflowUid}/discard-draft', 'Business\AutomationWorkflowDraftController@discard')->name('discard-draft');
            Route::post('/{workflowUid}/simulate', 'Business\AutomationWorkflowDraftController@simulate')->middleware('throttle:30,1')->name('simulate');
            // Test workflow's contact picker — a read-only search, so the person
            // chooses who to test with instead of typing an identifier.
            Route::get('/{workflowUid}/test-contacts', 'Business\AutomationWorkflowDraftController@testContacts')->middleware('throttle:60,1')->name('test-contacts');

            Route::post('/{workflowUid}/stop-all', 'Business\AutomationWorkflowEnrollmentsController@stopAll')->name('stop-all');
            Route::get('/{workflowUid}/enrollments', 'Business\AutomationWorkflowEnrollmentsController@history')->name('enrollments.index');
            Route::get('/{workflowUid}/enrollments/{enrollmentUid}/logs', 'Business\AutomationWorkflowEnrollmentsController@logs')->name('enrollments.logs');
            Route::post('/{workflowUid}/enrollments/manual', 'Business\AutomationWorkflowEnrollmentsController@manual')->middleware('throttle:10,1')->name('enrollments.manual');
        });

        /*
        | Newsletters — same Workspace → Business → permission/entitlement chain as Automations.
        | Static segments are registered before /{uid}. Every throttle carries its own prefix: an unprefixed
        | `throttle:N,1` shares ONE bucket per user across all such routes, so live preview/autosave traffic
        | would otherwise exhaust the 10/min limit of Test send and Send.
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/newsletters')->name('businesses.newsletters.')->group(function () {
            Route::get('/', 'Business\NewslettersController@listing')->name('index');
            Route::get('/new', 'Business\NewslettersController@create')->name('create');
            Route::post('/', 'Business\NewslettersController@store')->name('store');
            Route::post('/render', 'Business\NewslettersController@render')->middleware('throttle:120,1,nl-render')->name('render');
            Route::post('/convert', 'Business\NewslettersController@convertContent')->name('convert-content');
            Route::get('/assets', 'Business\NewslettersController@assetLibrary')->name('assets');
            Route::get('/designs', 'Business\NewslettersController@designs')->name('designs');
            Route::get('/designs/{designUid}', 'Business\NewslettersController@designs')->name('designs.show');
            Route::post('/designs', 'Business\NewslettersController@saveDesign')->middleware('throttle:30,1,nl-design')->name('designs.store');
            Route::get('/{uid}', 'Business\NewslettersController@show')->name('show');
            Route::put('/{uid}', 'Business\NewslettersController@update')->middleware('throttle:120,1,nl-save')->name('update');
            Route::post('/{uid}/convert', 'Business\NewslettersController@convert')->name('convert');
            Route::get('/{uid}/review', 'Business\NewslettersController@review')->name('review');
            Route::post('/{uid}/test', 'Business\NewslettersController@test')->middleware('throttle:10,1,nl-test')->name('test');
            Route::post('/{uid}/send', 'Business\NewslettersController@send')->middleware('throttle:10,1,nl-send')->name('send');
            Route::post('/{uid}/unschedule', 'Business\NewslettersController@unschedule')->name('unschedule');
            Route::post('/{uid}/retry', 'Business\NewslettersController@retry')->middleware('throttle:10,1,nl-retry')->name('retry');
            Route::post('/{uid}/duplicate', 'Business\NewslettersController@duplicate')->name('duplicate');
        });

        Route::prefix('{workspaceUid}/businesses/{businessUid}/automations')->name('businesses.automations.')->group(function () {
            Route::get('/', 'Business\AutomationsController@listing')->name('index');
            Route::get('/create', 'Business\AutomationsController@create')->name('create');
            Route::post('/', 'Business\AutomationsController@store')->name('store');
            Route::get('/{automationUid}', 'Business\AutomationsController@show')->name('show');
            Route::get('/{automationUid}/edit', 'Business\AutomationsController@edit')->name('edit');
            Route::post('/{automationUid}', 'Business\AutomationsController@update')->name('update');
            Route::post('/{automationUid}/enable', 'Business\AutomationsController@enable')->name('enable');
            Route::post('/{automationUid}/disable', 'Business\AutomationsController@disable')->name('disable');
            Route::post('/{automationUid}/delete', 'Business\AutomationsController@destroy')->name('destroy');
        });

        /*
        |----------------------------------------------------------------
        | B1 Pass 2 — Business-addressable Outreach / Compose
        |----------------------------------------------------------------
        |
        | Same Campaign send/persistence core as the legacy outreach.*
        | routes below, cut over to explicit Business scope. See
        | OutreachController::resolveAccessibleBusiness().
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/outreach')->name('businesses.outreach.')->group(function () {
            Route::get('/', 'OutreachController@compose')->name('index');
            Route::post('/sms/send', 'OutreachController@sendSms')->name('sms.send');
            Route::post('/mms/send', 'OutreachController@sendMms')->name('mms.send');
            Route::post('/sms/campaign', 'OutreachController@storeSmsCampaign')->name('sms.campaign');
            Route::post('/mms/campaign', 'OutreachController@storeMmsCampaign')->name('mms.campaign');

            Route::get('/campaigns', 'OutreachController@campaigns')->name('campaigns');
            Route::get('/campaigns/{campaign}', 'OutreachController@show')->name('campaigns.show');
            Route::post('/campaigns/{campaign}/pause', 'OutreachController@pause')->name('campaigns.pause');
            Route::post('/campaigns/{campaign}/restart', 'OutreachController@restart')->name('campaigns.restart');
            Route::post('/campaigns/{campaign}/resend', 'OutreachController@resend')->name('campaigns.resend');
            Route::post('/campaigns/{campaign}/destroy', 'OutreachController@destroy')->name('campaigns.destroy');

            Route::post('/templates/{id}/show-data', 'OutreachController@templateData')->name('templates.show_data');
            Route::post('/contacts/count', 'OutreachController@countContacts')->name('contacts.count_contact');
        });

        /*
        |----------------------------------------------------------------
        | Customer Experience Redesign Slice 2B — Business-scoped
        | Conversations (customer.workspaces.businesses.conversations.*)
        |----------------------------------------------------------------
        |
        | The existing Ultimate SMS inbox, addressed by Workspace and Business
        | instead of by login. Every action resolves Workspace → Business →
        | access → chat_box → `conversations` entitlement → the ChatBox by uid
        | AND business_id; any tenancy failure is the same 404.
        |
        | `{uid}` is the conversation's public identifier. No route accepts a
        | numeric primary key. `load` is POST, not ANY: it is only ever called
        | by the inbox's own AJAX, and leaving a GET alias would add a
        | cacheable read path for no benefit.
        |
        | Carrying {businessUid} also makes every route here BusinessScoped
        | for view-as, so the middleware refuses any pair other than the one
        | being viewed.
        */
        /*
        |----------------------------------------------------------------
        | Home V2 — action drawers and Ask MotionGrove
        |----------------------------------------------------------------
        |
        | Read-only drawer fragments (GET) and one intent-resolution POST. Neither
        | writes anything: every write a drawer performs is the module's OWN endpoint
        | (conversations.reply, booking-types.store, appointments.store), which keeps
        | its own tenancy, entitlement, permission and Location gates. Carrying
        | {businessUid} makes both BusinessScoped for view-as.
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/home')->name('businesses.home.')->group(function () {
            Route::get('/drawers/{drawer}', 'Business\HomeActionsController@drawer')->name('drawer');
            Route::post('/ask', 'Business\HomeActionsController@ask')->middleware('throttle:30,1')->name('ask');

            // Ask MotionGrove — the conversation and the approval of the actions it prepares.
            Route::get('/assistant', 'Business\AssistantController@show')->middleware('throttle:60,1')->name('assistant.show');
            Route::get('/assistant/conversations', 'Business\AssistantController@index')->middleware('throttle:60,1')->name('assistant.conversations');
            Route::post('/assistant/messages', 'Business\AssistantController@message')->middleware('throttle:20,1')->name('assistant.message');
            Route::post('/assistant/conversations/{conversationUid}/delete', 'Business\\AssistantController@destroy')->middleware('throttle:20,1')->name('assistant.delete');
            // AI workspace: search and rename your own conversations (no model).
            Route::get('/conversation-search', 'AiWorkspace\ConversationController@search')->middleware('throttle:30,1,aiw-search')->name('assistant.search');
            Route::post('/assistant/conversations/{conversationUid}/rename', 'AiWorkspace\ConversationController@rename')->middleware('throttle:20,1,aiw-rename')->name('assistant.rename');
            Route::post('/assistant/proposals/{proposalUid}/approve', 'Business\AssistantController@approve')->middleware('throttle:20,1')->name('assistant.approve');
            // Inline "Complete your business description": an explicit AI improve (metered) and the trusted approve & save.
            Route::post('/description/improve', 'Business\HomeDescriptionController@improve')->middleware('throttle:10,1')->name('description.improve');
            Route::post('/description/{opportunityUid}/approve', 'Business\HomeDescriptionController@approve')->middleware('throttle:20,1')->name('description.approve');
            Route::post('/assistant/proposals/{proposalUid}/decline', 'Business\AssistantController@decline')->middleware('throttle:20,1')->name('assistant.decline');
        });

        // Grove AI API (docs/ai/GROVE-AI-CONTRACT.md). Off unless GROVE_API_ENABLED; BusinessScoped for view-as.
        // Each kind of request has its own throttle bucket: unprefixed ones share one per user, so polling and history
        // would use up the upload limit.
        Route::prefix('{workspaceUid}/businesses/{businessUid}/grove')->name('businesses.grove.')->group(function () {
            Route::get('/capabilities', 'Business\GroveController@capabilities')->middleware('throttle:60,1,grove-discovery')->name('capabilities');
            Route::post('/reads/{tool}', 'Business\GroveController@read')->middleware('throttle:60,1,grove-reads')->name('reads');
            Route::get('/conversation', 'Business\GroveController@current')->middleware('throttle:60,1,grove-history')->name('conversation');
            Route::get('/conversations', 'Business\GroveController@conversations')->middleware('throttle:60,1,grove-history')->name('conversations.index');
            Route::get('/conversations/{conversationUid}', 'Business\GroveController@conversation')->middleware('throttle:60,1,grove-history')->name('conversations.show');
            Route::delete('/conversations/{conversationUid}', 'Business\GroveController@deleteConversation')->middleware('throttle:20,1,grove-delete')->name('conversations.destroy');
            Route::post('/messages', 'Business\GroveController@message')->middleware('throttle:20,1,grove-messages')->name('messages');
            Route::post('/actions', 'Business\GroveController@prepare')->middleware('throttle:30,1,grove-actions')->name('actions.prepare');
            Route::get('/actions/{actionUid}', 'Business\GroveController@show')->middleware('throttle:120,1,grove-poll')->name('actions.show');
            Route::post('/actions/{actionUid}/confirm', 'Business\GroveController@confirm')->middleware('throttle:30,1,grove-actions')->name('actions.confirm');
            Route::post('/actions/{actionUid}/cancel', 'Business\GroveController@cancel')->middleware('throttle:30,1,grove-actions')->name('actions.cancel');
            Route::post('/actions/{actionUid}/undo', 'Business\GroveController@undo')->middleware('throttle:30,1,grove-actions')->name('actions.undo');
            Route::get('/plans/{planUid}', 'Business\GroveController@plan')->middleware('throttle:60,1,grove-plans')->name('plans.show');
            Route::post('/plans/{planUid}/resume', 'Business\GroveController@resumePlan')->middleware('throttle:20,1,grove-plans')->name('plans.resume');
            Route::post('/plans/{planUid}/cancel', 'Business\GroveController@cancelPlan')->middleware('throttle:20,1,grove-plans')->name('plans.cancel');
            Route::post('/files', 'Business\GroveController@upload')->middleware('throttle:10,1,grove-files')->name('files');
            Route::get('/files/{fileUid}/download', 'Business\GroveController@download')->middleware('throttle:20,1,grove-downloads')->name('files.download');
            Route::get('/memory', 'Business\GroveController@memories')->middleware('throttle:60,1,grove-memory-read')->name('memory.index');
            Route::post('/memory', 'Business\GroveController@storeMemory')->middleware('throttle:20,1,grove-memory')->name('memory.store');
            Route::patch('/memory/{memoryUid}', 'Business\GroveController@updateMemory')->middleware('throttle:20,1,grove-memory')->name('memory.update');
            Route::delete('/memory/{memoryUid}', 'Business\GroveController@destroyMemory')->middleware('throttle:20,1,grove-memory')->name('memory.destroy');
            Route::get('/recommendations', 'Business\GroveController@recommendations')->middleware('throttle:30,1,grove-discovery')->name('recommendations');
            Route::get('/usage', 'Business\GroveController@usage')->middleware('throttle:60,1,grove-discovery')->name('usage');
        });

        // Grove across an agency's clients (contract §7.1). Agency authority is checked in the controller.
        Route::prefix('{workspaceUid}/agency/grove')->name('agency.grove.')->group(function () {
            Route::get('/operations', 'Agency\AgencyGroveController@operations')->middleware('throttle:60,1,grove-agency-read')->name('operations');
            Route::post('/reads/{operation}', 'Agency\AgencyGroveController@read')->middleware('throttle:30,1,grove-agency-read')->name('reads');
            Route::post('/messages', 'Agency\AgencyGroveController@message')->middleware('throttle:20,1,grove-agency-messages')->name('messages');
            Route::post('/actions', 'Agency\AgencyGroveController@prepare')->middleware('throttle:20,1,grove-agency-actions')->name('actions.prepare');
            Route::get('/actions/{actionUid}', 'Agency\AgencyGroveController@show')->middleware('throttle:120,1,grove-agency-poll')->name('actions.show');
            Route::post('/actions/{actionUid}/confirm', 'Agency\AgencyGroveController@confirm')->middleware('throttle:20,1,grove-agency-actions')->name('actions.confirm');
            Route::post('/actions/{actionUid}/cancel', 'Agency\AgencyGroveController@cancel')->middleware('throttle:20,1,grove-agency-actions')->name('actions.cancel');
        });

        Route::prefix('{workspaceUid}/businesses/{businessUid}/conversations')->name('businesses.conversations.')->group(function () {
            Route::get('/', 'ChatBoxController@index')->name('index');
            Route::get('/new', 'ChatBoxController@new')->name('new');
            // Recipient suggestions for the New text dialog (read-only; this Business's contacts only).
            Route::get('/recipients', 'ChatBoxController@recipients')->middleware('throttle:60,1')->name('recipients');
            // Email threads from the connected mailbox (email ledger, not chat_boxes).
            // Compatibility: the former standalone Email page now lives inside Conversations (Email filter); saved links still work.
            Route::get('/email', 'Business\EmailConversationsController@threads')->name('email');
            // One email thread opened inside the unified inbox (thread key in the body: provider ids are not URL-safe).
            Route::post('/email-thread', 'ChatBoxController@emailThread')->name('email_thread');
            // "Send Email" from a Contact: the Email composer addressed to the Contact's canonical email.
            Route::post('/email-compose', 'ChatBoxController@emailCompose')->name('email_compose');
            // Email thread actions: archive / un-archive / mark unread / delete from MotionGrove (the mailbox is never touched).
            Route::post('/email-thread/archive', 'ChatBoxController@emailThreadArchive')->name('email_thread_archive');
            Route::post('/email-thread/unarchive', 'ChatBoxController@emailThreadUnarchive')->name('email_thread_unarchive');
            Route::post('/email-thread/unread', 'ChatBoxController@emailThreadUnread')->name('email_thread_unread');
            Route::post('/email-thread/delete', 'ChatBoxController@emailThreadDelete')->name('email_thread_delete');
            // Rename the person an SMS conversation is with (their Contact's name; only when a Contact is linked).
            Route::post('/{uid}/rename', 'ChatBoxController@rename')->name('rename');
            Route::post('/sent', 'ChatBoxController@sent')->name('sent');
            Route::post('/load', 'ChatBoxController@loadChatUsers')->name('load');
            Route::post('/{uid}/messages', 'ChatBoxController@messages')->name('messages');
            Route::post('/{uid}/timeline', 'ChatBoxController@timeline')->name('timeline');
            Route::post('/{uid}/notification', 'ChatBoxController@messagesWithNotification')->name('notification');
            Route::post('/{uid}/reply', 'ChatBoxController@reply')->name('reply');
            Route::post('/{uid}/retry', 'ChatBoxController@retry')->name('retry');
            // Snippets for this conversation's SMS composer: the usable list (read-only) and one snippet rendered for its contact.
            Route::get('/{uid}/snippets', 'ChatBoxController@snippets')->middleware('throttle:120,1')->name('snippets');
            Route::post('/{uid}/snippets/{snippetUid}/render', 'ChatBoxController@snippetRender')->middleware('throttle:120,1')->name('snippets.render');
            Route::post('/{uid}/delete', 'ChatBoxController@delete')->name('delete');
            Route::post('/{uid}/block', 'ChatBoxController@block')->name('block');
            Route::post('/{uid}/pin', 'ChatBoxController@pin')->name('pin');
        });

        /*
        |----------------------------------------------------------------
        | B1 Pass 2 — Business-addressable CRM (Contacts / Contact Groups)
        |----------------------------------------------------------------
        |
        | Same ContactsController actions as the legacy contacts. /
        | contact. routes below; scope is resolved per-request from the
        | route's workspaceUid/businessUid via
        | ContactsController::currentBusinessContext(). See
        | docs/automation/DESIGN-SYSTEM-M2-CONTRACT.md (B1 Pass 2).
        |
        */
        // Every action below that carries a leading scalar route
        // parameter (string $contact, and/or a second scalar like
        // $field_id/$job_id) is routed to a "{action}ForBusiness" name
        // handled by ContactsController::__call() — seeContactsController
        // for why the legacy action methods cannot be called directly
        // from a route with 2 extra leading segments ($workspaceUid,
        // $businessUid) ahead of $contact. Actions taking ONLY
        // Request/FormRequest (no leading scalar) call the legacy method
        // name directly since there is no positional hazard for them.
        Route::prefix('{workspaceUid}/businesses/{businessUid}/contacts')->group(function () {
            Route::post('/search', 'ContactsController@search')->name('businesses.contacts.search');
            Route::get('/export', 'ContactsController@export')->name('businesses.contacts.export');
            Route::get('/{contact}/show', 'ContactsController@showForBusiness')->name('businesses.contacts.show');
            Route::post('/{contact}/copy', 'ContactsController@copyForBusiness')->name('businesses.contacts.copy');
            Route::post('/{contact}/active', 'ContactsController@activeToggleForBusiness')->name('businesses.contacts.active');
            Route::post('/{contact}/message', 'ContactsController@messageForBusiness')->name('businesses.contacts.message');
            Route::post('/{contact}/get-message-form', 'ContactsController@getMessageFormForBusiness')->name('businesses.contacts.message_form');
            Route::post('/{contact}/opt-in-keyword', 'ContactsController@optInKeywordForBusiness')->name('businesses.contacts.optin_keyword');
            Route::post('/{contact}/opt-out-keyword', 'ContactsController@optOutKeywordForBusiness')->name('businesses.contacts.optout_keyword');
            Route::post('/{contact}/delete-opt-in-keyword', 'ContactsController@deleteOptInKeywordForBusiness')->name('businesses.contacts.delete_optin_keyword');
            Route::post('/{contact}/delete-opt-out-keyword', 'ContactsController@deleteOptOutKeywordForBusiness')->name('businesses.contacts.delete_optout_keyword');
            Route::post('/batch_action', 'ContactsController@batchAction')->name('businesses.contacts.batch_action');

            Route::get('/', 'ContactsController@index')->name('businesses.contacts.index');
            Route::get('/create', 'ContactsController@create')->name('businesses.contacts.create');
            Route::post('/', 'ContactsController@store')->name('businesses.contacts.store');
            Route::match(['put', 'patch'], '/{contact}', 'ContactsController@updateForBusiness')->name('businesses.contacts.update');
            Route::delete('/{contact}', 'ContactsController@destroyForBusiness')->name('businesses.contacts.destroy');

            Route::post('/{contact}/search', 'ContactsController@searchContactForBusiness')->name('businesses.contact.search');
            Route::post('/{contact}/export', 'ContactsController@exportContactForBusiness')->name('businesses.contact.export');
            Route::get('/{contact}/import', 'ContactsController@importContactForBusiness')->name('businesses.contact.import');
            Route::post('/{contact}/import', 'ContactsController@storeImportContactForBusiness');
            Route::post('/{contact}/import-file', 'ContactsController@storeImportFileForBusiness')->name('businesses.contact.import_file');
            Route::post('/{contact}/import-process', 'ContactsController@importProcessDataForBusiness')->name('businesses.contact.import_process');
            Route::post('/{contact}/batch_action', 'ContactsController@batchActionContactForBusiness')->name('businesses.contact.batch_action');
            Route::get('/{contact}/create', 'ContactsController@createContactForBusiness')->name('businesses.contact.create');
            Route::post('/{contact}/store', 'ContactsController@storeContactForBusiness')->name('businesses.contact.store');
            Route::get('/{contact}/conversions', 'ContactsController@createContactForBusiness')->name('businesses.contact.conversions');
            Route::post('/{contact}/status', 'ContactsController@updateContactStatusForBusiness')->name('businesses.contact.status');
            Route::get('/{contact}/edit', 'ContactsController@editContactForBusiness')->name('businesses.contact.edit');
            Route::post('/{contact}/update', 'ContactsController@updateContactForBusiness')->name('businesses.contact.update');
            Route::post('/{contact}/delete', 'ContactsController@deleteContactForBusiness')->name('businesses.contact.delete');

            Route::get('/{contact}/fields/sample/{type}', 'ContactsController@contactSampleFieldForBusiness')->name('businesses.contact.contact-sample-field');
            Route::post('/{contact}/fields/{field_id}/delete', 'ContactsController@deleteContactFieldForBusiness')->name('businesses.contact.delete-contact-field');
            Route::post('/{contact}/fields/store', 'ContactsController@storeContactFieldForBusiness')->name('businesses.contact.store-contact-field');
            Route::get('/{contact}/paste-text', 'ContactsController@pasteTextForBusiness')->name('businesses.contact.paste-text');
            Route::post('/{contact}/import-mapping', 'ContactsController@importMappingForBusiness')->name('businesses.contacts.import-mapping');
            Route::post('/{contact}/import-run', 'ContactsController@importRunForBusiness')->name('businesses.contact.import-run');
            Route::post('/{contact}/import-validate', 'ContactsController@importValidateForBusiness')->name('businesses.contact.import-validate');
            Route::post('/count', 'ContactsController@countContacts')->name('businesses.contacts.count_contact');

            Route::get('/{contact}/download-failed/{job_id}', 'ContactsController@downloadFailedContactsForBusiness')
                ->name('businesses.contacts.download_failed');
        });

        // Contacts, person first: "All contacts" (the Contacts destination)
        // and each contact's profile. Groups stay under .../contacts above.
        Route::prefix('{workspaceUid}/businesses/{businessUid}/people')->name('businesses.people.')->group(function () {
            Route::get('/', 'Business\ContactDirectoryController@listing')->name('index');
            Route::post('/', 'Business\ContactDirectoryController@store')->middleware('throttle:60,1')->name('store');
            Route::get('/new-contact-options', 'Business\ContactDirectoryController@newContactOptions')->name('new-contact-options');
            Route::get('/add', 'Business\ContactDirectoryController@add')->name('add');
            Route::get('/import', 'Business\ContactDirectoryController@import')->name('import');
            Route::post('/first-list', 'Business\ContactDirectoryController@createFirstList')->name('first-list');
            Route::get('/{contactUid}', 'Business\ContactDirectoryController@show')->name('show');
            Route::get('/{contactUid}/edit', 'Business\ContactDirectoryController@editDetails')->name('edit');
            Route::post('/{contactUid}/update', 'Business\ContactDirectoryController@update')->middleware('throttle:60,1')->name('update');
            Route::post('/{contactUid}/delete', 'Business\ContactDirectoryController@destroy')->middleware('throttle:30,1')->name('destroy');
            Route::post('/{contactUid}/custom-fields', 'Business\ContactDirectoryController@updateCustomFields')->name('custom-fields.update');
            Route::post('/{contactUid}/email', 'Business\ContactDirectoryController@updateEmail')->name('email.update');
        });

        /*
        |----------------------------------------------------------------
        | CRM Opportunities — the Business's sales pipelines
        |----------------------------------------------------------------
        |
        | A distinct CRM sales domain (crm_* tables, `crm.` route names).
        | NOT the AI COO / Business Advisor recommendations, which keep
        | customer.opportunities.* untouched. Business-scoped like every
        | route in this group, so view-as treats them as BusinessScoped.
        | Static segments are registered before {opportunityUid}.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/opportunities')->name('businesses.crm.')->group(function () {
            Route::get('/', 'Business\CrmOpportunitiesController@board')->name('board');
            Route::post('/setup', 'Business\CrmPipelinesController@setup')->name('setup');
            Route::get('/new', 'Business\CrmOpportunitiesController@create')->name('opportunities.create');
            Route::post('/', 'Business\CrmOpportunitiesController@store')->name('opportunities.store');
            Route::get('/contacts', 'Business\CrmOpportunitiesController@contactSearch')->name('contacts.search');

            // Call-task inbox (declared before the {opportunityUid} wildcard so "tasks" is never read as a uid).
            Route::get('/tasks', 'Business\CrmTasksController@list')->name('tasks.index');
            Route::post('/tasks/{taskUid}/complete', 'Business\CrmTasksController@complete')->name('tasks.complete');
            Route::post('/tasks/{taskUid}/recheck', 'Business\CrmTasksController@recheck')->middleware('throttle:30,1')->name('tasks.recheck');

            Route::post('/pipelines', 'Business\CrmPipelinesController@store')->name('pipelines.store');
            Route::get('/pipelines/{pipelineUid}', 'Business\CrmPipelinesController@settings')->name('pipelines.settings');
            Route::post('/pipelines/{pipelineUid}', 'Business\CrmPipelinesController@update')->name('pipelines.update');
            Route::post('/pipelines/{pipelineUid}/stages', 'Business\CrmPipelinesController@storeStage')->name('stages.store');
            Route::post('/pipelines/{pipelineUid}/stages/{stageUid}', 'Business\CrmPipelinesController@updateStage')->name('stages.update');
            Route::post('/pipelines/{pipelineUid}/stages/{stageUid}/position', 'Business\CrmPipelinesController@moveStage')->name('stages.move');
            Route::post('/pipelines/{pipelineUid}/stages/{stageUid}/archive', 'Business\CrmPipelinesController@archiveStage')->name('stages.archive');

            Route::get('/{opportunityUid}', 'Business\CrmOpportunitiesController@show')->name('opportunities.show');
            Route::post('/{opportunityUid}', 'Business\CrmOpportunitiesController@update')->name('opportunities.update');
            Route::post('/{opportunityUid}/field', 'Business\CrmOpportunitiesController@field')->middleware('throttle:120,1')->name('opportunities.field');
            Route::get('/{opportunityUid}/packages', 'Business\CrmOpportunitiesController@packages')->middleware('throttle:120,1')->name('opportunities.packages');
            Route::post('/{opportunityUid}/notes', 'Business\CrmOpportunitiesController@note')->middleware('throttle:60,1')->name('opportunities.notes.store');
            Route::post('/{opportunityUid}/stage', 'Business\CrmOpportunitiesController@move')->name('opportunities.move');
            Route::post('/{opportunityUid}/won', 'Business\CrmOpportunitiesController@won')->name('opportunities.won');
            Route::post('/{opportunityUid}/lost', 'Business\CrmOpportunitiesController@lost')->name('opportunities.lost');
            Route::post('/{opportunityUid}/reopen', 'Business\CrmOpportunitiesController@reopen')->name('opportunities.reopen');
            Route::post('/{opportunityUid}/contact-status', 'Business\CrmOpportunitiesController@contactStatus')->name('opportunities.contact-status');
        });

        /*
        |----------------------------------------------------------------
        | Contact Tags foundation — the canonical tag entity's minimum CRM
        | surface (manage the Business's available tags; attach/detach on
        | a Contact). Reuses the existing `view_contact`/`update_contact`
        | permissions — no new permission strings. Static `/tags` segment
        | registered before the Contact-scoped group, mirroring the CRM
        | group's own static-before-dynamic ordering.
        |----------------------------------------------------------------
        */
        /*
        |----------------------------------------------------------------
        | Business-wide Custom Fields — Settings → Custom fields (the
        | definitions) and the Contact-details save. Same permissions as
        | Contact Tags (view_contact / update_contact); the field uid of
        | another Business is a 404.
        |----------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/settings/custom-fields')->name('businesses.custom-fields.')->group(function () {
            Route::get('/', 'Business\CustomFieldsController@list')->name('index');
            Route::post('/', 'Business\CustomFieldsController@store')->name('store');
            Route::post('/{fieldUid}', 'Business\CustomFieldsController@update')->name('update');
            Route::post('/{fieldUid}/archive', 'Business\CustomFieldsController@archive')->name('archive');
            Route::post('/{fieldUid}/restore', 'Business\CustomFieldsController@restore')->name('restore');
            Route::post('/{fieldUid}/move', 'Business\CustomFieldsController@move')->name('move');
        });

        /*
        |----------------------------------------------------------------
        | Settings → Email & SMS snippets. Business-scoped; `chat_box`
        | permission; a snippet uid of another Business is a 404.
        |----------------------------------------------------------------
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/settings/snippets')->name('businesses.snippets.')->group(function () {
            Route::get('/', 'Business\MessageSnippetsController@listing')->name('index');
            Route::get('/new', 'Business\MessageSnippetsController@create')->name('create');
            Route::post('/', 'Business\MessageSnippetsController@store')->name('store');
            Route::get('/contacts', 'Business\MessageSnippetsController@contacts')->middleware('throttle:60,1')->name('contacts');
            Route::post('/preview', 'Business\MessageSnippetsController@preview')->middleware('throttle:120,1')->name('preview');
            Route::get('/{snippetUid}', 'Business\MessageSnippetsController@edit')->name('edit');
            Route::post('/{snippetUid}', 'Business\MessageSnippetsController@update')->name('update');
            Route::post('/{snippetUid}/duplicate', 'Business\MessageSnippetsController@duplicate')->name('duplicate');
            Route::post('/{snippetUid}/delete', 'Business\MessageSnippetsController@destroy')->name('destroy');
        });

        Route::prefix('{workspaceUid}/businesses/{businessUid}/tags')->name('businesses.tags.')->group(function () {
            Route::get('/', 'Business\ContactTagsController@list')->name('index');
            Route::post('/', 'Business\ContactTagsController@store')->name('store');
            Route::post('/{tagUid}/rename', 'Business\ContactTagsController@rename')->name('rename');
            Route::post('/{tagUid}/archive', 'Business\ContactTagsController@archive')->name('archive');
            Route::post('/{tagUid}/attach', 'Business\ContactTagsController@attach')->name('attach');
            Route::delete('/{tagUid}/contacts/{contactUid}', 'Business\ContactTagsController@detach')->name('detach');
        });

        /*
        |----------------------------------------------------------------
        | Calendar — configuration and authenticated schedule (Contract 15, 15B/15D)
        |----------------------------------------------------------------
        |
        | Location-bound by construction: every path carries the Location's
        | uid, because Booking Types and availability rules belong to one
        | Location (§5.1/§5.2, Addendum §5). Time off is the deliberate
        | exception — it is User-global (§5.3) and writes no Location — but
        | it is still REACHED through a Location, because that is how §6
        | establishes the actor's authority over the staff member.
        |
        | Each action runs three gates in order: the canonical
        | Workspace/Business tenancy chain, the Calendar entitlement
        | decision, then LocationAccessGuard for the exact Location. While
        | PlatformFeature::Calendar is Planned (§11) the entitlement gate
        | refuses every one of these routes with 404, including for an
        | account owner — intended, and the reason building them now is
        | safe. Sub-slice E's flip is what makes them executable.
        |
        | The booking engine lives in Sub-slice C. Sub-slice D adds the
        | authenticated schedule and lifecycle actions below. Public
        | self-booking remains Sub-slice E's work.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/calendar/locations/{locationUid}')->name('businesses.calendar.')->group(function () {
            Route::get('/booking-types', 'Business\BookingTypesController@index')->name('booking-types.index');
            Route::get('/booking-types/new', 'Business\BookingTypesController@create')->name('booking-types.create');
            Route::post('/booking-types', 'Business\BookingTypesController@store')->name('booking-types.store');
            Route::get('/booking-types/{bookingTypeUid}', 'Business\BookingTypesController@edit')->name('booking-types.edit');
            Route::post('/booking-types/{bookingTypeUid}', 'Business\BookingTypesController@update')->name('booking-types.update');
            Route::post('/booking-types/{bookingTypeUid}/active', 'Business\BookingTypesController@toggleActive')->name('booking-types.active');
            Route::post('/booking-types/{bookingTypeUid}/notification-preview', 'Business\BookingTypesController@previewNotification')->name('booking-types.notification-preview');
            Route::post('/booking-types/{bookingTypeUid}/staff', 'Business\BookingTypesController@syncStaff')->name('booking-types.staff');

            Route::get('/availability', 'Business\StaffAvailabilityController@index')->name('availability.index');
            Route::post('/availability/rules', 'Business\StaffAvailabilityController@storeRule')->name('availability.rules.store');
            Route::post('/availability/week', 'Business\StaffAvailabilityController@updateWeek')->name('availability.week.update');
            Route::post('/availability/rules/{ruleId}/delete', 'Business\StaffAvailabilityController@destroyRule')->whereNumber('ruleId')->name('availability.rules.destroy');
            Route::post('/availability/time-off', 'Business\StaffAvailabilityController@storeTimeOff')->name('availability.time-off.store');
            Route::post('/availability/time-off/{timeOffId}/delete', 'Business\StaffAvailabilityController@destroyTimeOff')->whereNumber('timeOffId')->name('availability.time-off.destroy');

            // 15D — the day/week schedule and the five appointment actions.
            // Every write is one call to AppointmentBookingService (Sub-slice
            // C); nothing here changes appointment state itself. `/new` is
            // registered before `{appointmentUid}` so it is not swallowed.
            Route::get('/schedule', 'Business\CalendarController@show')->name('schedule');
            // The "Booked calls" panel under the grid: every call of THIS Location across all dates (JSON for filters, tabs, Show more and refresh).
            Route::get('/booked-calls', 'Business\BookedCallsController@index')->name('booked-calls');
            Route::get('/appointments/new', 'Business\CalendarController@create')->name('appointments.create');
            Route::get('/appointments/slots', 'Business\CalendarController@slots')->name('appointments.slots');
            Route::post('/appointments', 'Business\CalendarController@store')->name('appointments.store');
            Route::get('/appointments/{appointmentUid}', 'Business\CalendarController@showAppointment')->name('appointments.show');
            Route::post('/appointments/{appointmentUid}/reschedule', 'Business\CalendarController@reschedule')->name('appointments.reschedule');
            Route::post('/appointments/{appointmentUid}/cancel', 'Business\CalendarController@cancel')->name('appointments.cancel');
            Route::post('/appointments/{appointmentUid}/zoom-retry', 'Business\CalendarController@zoomRetry')->name('appointments.zoom-retry');
            Route::post('/appointments/{appointmentUid}/complete', 'Business\CalendarController@complete')->name('appointments.complete');
            Route::post('/appointments/{appointmentUid}/no-show', 'Business\CalendarController@noShow')->name('appointments.no-show');
        });

        // 15D — the Calendar's entry point and Location picker. Business-level
        // (no Location in the path): it lists ONLY the Locations the actor may
        // reach and, when that is exactly one, redirects straight to it.
        Route::get('{workspaceUid}/businesses/{businessUid}/calendar', 'Business\CalendarController@index')->name('businesses.calendar.index');

        // Native Zoom meetings (docs/product/ZOOM-MEETINGS.md): Calendar → Settings → Integrations → Zoom. Business-scoped,
        // so every Business (Growth, an Agency's own, each managed client) has its own independent connections.
        Route::get('{workspaceUid}/businesses/{businessUid}/calendar/integrations/zoom', 'Business\ZoomIntegrationController@show')->name('businesses.calendar.integrations.zoom.show');
        Route::post('{workspaceUid}/businesses/{businessUid}/calendar/integrations/zoom/connect', 'Business\ZoomIntegrationController@connect')->middleware('throttle:10,1')->name('businesses.calendar.integrations.zoom.connect');
        Route::post('{workspaceUid}/businesses/{businessUid}/calendar/integrations/zoom/{connectionId}/disconnect', 'Business\ZoomIntegrationController@disconnect')->whereNumber('connectionId')->name('businesses.calendar.integrations.zoom.disconnect');
        // Home's Bookings card: the appointments BOOKED (created) in a period, across the Locations the actor may reach.
        Route::get('{workspaceUid}/businesses/{businessUid}/calendar/bookings', 'Business\CalendarController@bookings')->name('businesses.calendar.bookings');

        /*
        |----------------------------------------------------------------
        | Packages & Products catalog (Contract 16, Sub-slice E)
        |----------------------------------------------------------------
        |
        | ONE Business-wide catalog, plus sparse per-Location deviations from
        | it (never a per-Location copy — Addendum §14). Every action runs
        | the §6 chain in this order, each gate independent of the others:
        |
        |   1. Workspace/Business tenancy        (404)
        |   2. the `packages_products` capability (401 - this app renders a failed
        |      authorize() as 401, exactly like CRM and Google Business Profile)
        |   3. the PackagesProducts entitlement   (404)
        |   4. Location-scoped routes only: the Location belongs to THIS
        |      Business, then LocationAccessGuard (404)
        |
        | Both controllers are thin: every write is CatalogItemManager or
        | CatalogItemLocationOverrideManager, every price is
        | CatalogItemPricingResolver. `{businessUid}` in every path is what
        | classifies these routes as Business-scoped for View As.
        |
        | The final Sub-slice E activation makes this feature Available;
        | gate 3 still refuses unentitled Workspaces with 404.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/catalog')->name('businesses.catalog.')->group(function () {
            Route::get('/', 'Business\CatalogItemsController@index')->name('index');
            Route::get('/new', 'Business\CatalogItemsController@create')->name('create');
            Route::post('/', 'Business\CatalogItemsController@store')->name('store');
            Route::post('/order', 'Business\CatalogItemsController@reorder')->name('reorder');

            // Location-scoped. Declared BEFORE the `{catalogItemUid}` routes so
            // the literal `locations` segment is never captured as an item uid.
            Route::get('/locations', 'Business\CatalogLocationOffersController@index')->name('locations.index');
            Route::get('/locations/{locationUid}', 'Business\CatalogLocationOffersController@show')->name('locations.show');
            Route::post('/locations/{locationUid}/items/{catalogItemUid}/enabled', 'Business\CatalogLocationOffersController@setEnabled')->name('locations.enabled');
            Route::post('/locations/{locationUid}/items/{catalogItemUid}/price', 'Business\CatalogLocationOffersController@setPrice')->name('locations.price');

            Route::get('/{catalogItemUid}', 'Business\CatalogItemsController@edit')->name('edit');
            Route::post('/{catalogItemUid}', 'Business\CatalogItemsController@update')->name('update');
            Route::post('/{catalogItemUid}/archive', 'Business\CatalogItemsController@archive')->name('archive');
            Route::post('/{catalogItemUid}/reactivate', 'Business\CatalogItemsController@reactivate')->name('reactivate');
        });

        /*
        |----------------------------------------------------------------
        | Forms / Questionnaires (Forms V1 domain foundation)
        |----------------------------------------------------------------
        |
        | A STANDALONE product surface — not under Website, and authorized by
        | its own `forms` capability and PlatformFeature::Forms, never
        | WebsiteGeneration. Definitions are Business-wide; submissions follow
        | the operational Location. Every action runs the chain in this order,
        | each gate independent of the others:
        |
        |   1. Workspace/Business tenancy        (404)
        |   2. the `forms` capability             (401 - this app renders a failed
        |      authorize() as 401, exactly like the catalog and CRM)
        |   3. the Forms entitlement              (404)
        |   4. Location-scoped actions/reads: the Location belongs to THIS
        |      Business, then LocationAccessGuard (404)
        |
        | Both controllers are thin: every write is FormManager, every
        | submission read is FormSubmissionReader. `{businessUid}` in every
        | path is what classifies these routes as Business-scoped for View As.
        | The literal `submissions` segment is declared BEFORE `{formUid}` so it
        | is never captured as a form uid.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/forms')->name('businesses.forms.')->group(function () {
            Route::get('/', 'Business\FormsController@index')->name('index');
            Route::get('/new', 'Business\FormsController@create')->name('create');
            Route::post('/', 'Business\FormsController@store')->name('store');

            Route::get('/submissions', 'Business\FormSubmissionsController@index')->name('submissions.index');
            Route::get('/submissions/{submissionUid}', 'Business\FormSubmissionsController@show')->name('submissions.show');

            Route::get('/{formUid}', 'Business\FormsController@edit')->name('edit');
            Route::post('/{formUid}', 'Business\FormsController@update')->name('update');
            Route::post('/{formUid}/activate', 'Business\FormsController@activate')->name('activate');
            Route::post('/{formUid}/deactivate', 'Business\FormsController@deactivate')->name('deactivate');
            Route::post('/{formUid}/locations/{locationUid}', 'Business\FormsController@setLocation')->name('locations.set');
            Route::post('/{formUid}/locations/{locationUid}/embed-origins', 'Business\FormsController@setEmbedOrigin')->middleware('throttle:30,1')->name('locations.embed-origins');
            Route::post('/{formUid}/locations/{locationUid}/embed-appearance', 'Business\FormsController@setEmbedAppearance')->middleware('throttle:30,1')->name('locations.embed-appearance');
            Route::post('/{formUid}/locations/{locationUid}/embed-confirmation', 'Business\FormsController@setEmbedConfirmation')->middleware('throttle:30,1')->name('locations.embed-confirmation');

            // Visual builder: autosave + preview are JSON; Notifications and
            // Analytics are read-only tabs. Submissions is the existing list
            // filtered to this form (submissions.index?form=<uid>).
            Route::post('/{formUid}/builder', 'Business\FormBuilderController@save')->name('builder.save');
            Route::post('/{formUid}/builder/preview', 'Business\FormBuilderController@preview')->name('builder.preview');
            Route::get('/{formUid}/notifications', 'Business\FormBuilderController@notifications')->name('notifications');
            Route::post('/{formUid}/notifications/{action}', 'Business\FormBuilderController@startNotification')->whereIn('action', ['team', 'sms', 'email'])->name('notifications.start');
            Route::get('/{formUid}/analytics', 'Business\FormBuilderController@analytics')->name('analytics');
        });

        /*
        |----------------------------------------------------------------
        | B2 — Business Messaging Channels (Twilio / Telnyx connect)
        |----------------------------------------------------------------
        |
        | A small, simple Business-level provider connect/manage surface
        | built entirely on the existing, unmodified SendingServer +
        | CustomerBasedSendingServer backend — never a parallel provider
        | registry. See MessagingChannelsController.
        |
        */
        /*
        |----------------------------------------------------------------
        | Website Generation + Hosting — Slice A (contract §2.1/§31.1)
        |----------------------------------------------------------------
        |
        | Business-scoped, one Website per Business. Every action runs
        | Workspace -> Business -> userCanAccessBusiness() ->
        | WebsiteGeneration entitlement -> Website scoped to that
        | Business. See Business\WebsiteController.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/website')->name('businesses.website.')->group(function () {
            // Website Builder redesign: the primary entry now renders the
            // unified Website Studio (or the empty state) via
            // WebsiteStudioController — the route NAME is unchanged, so
            // every existing internal link/redirect/test keeps working.
            // The legacy single-page /setup + POST / (WebsiteController@
            // setup/store) below are deliberately left fully intact and
            // reachable — never removed — for any caller still using the
            // older design/template picker directly; the new empty state
            // links to setup.start (the wizard) instead.
            Route::get('/', 'Business\WebsiteStudioController@show')->name('show');
            Route::get('/setup', 'Business\WebsiteController@setup')->name('setup');
            Route::post('/', 'Business\WebsiteController@store')->name('store');

            // External Website Audit Mode V1: the first-screen choice (build / use my existing website / later)
            // and the existing-website screens. Nothing under `external` publishes, edits or rebuilds a site.
            Route::post('/mode', 'Business\ExternalWebsiteController@chooseMode')->middleware('throttle:20,1')->name('mode.choose');
            Route::prefix('external')->name('external.')->group(function () {
                Route::get('/', 'Business\ExternalWebsiteController@overview')->name('overview');
                Route::get('/audit', 'Business\ExternalWebsiteController@audit')->name('audit');
                Route::get('/plan', 'Business\ExternalWebsiteController@plan')->name('plan');
                Route::post('/plan/{itemKey}', 'Business\ExternalWebsiteController@updatePlanItem')->where('itemKey', '[a-f0-9]{40}')->middleware('throttle:60,1')->name('plan.update');
                Route::get('/status', 'Business\ExternalWebsiteController@status')->middleware('throttle:120,1')->name('status');
                Route::get('/pages', 'Business\ExternalWebsiteController@pages')->name('pages');
                Route::get('/pages/{pageId}', 'Business\ExternalWebsiteController@page')->whereNumber('pageId')->name('page');
                Route::get('/settings', 'Business\ExternalWebsiteController@settings')->name('settings');
                Route::post('/settings', 'Business\ExternalWebsiteController@saveSettings')->middleware('throttle:20,1')->name('settings.update');
                Route::post('/settings/test', 'Business\ExternalWebsiteController@testConnection')->middleware('throttle:10,1')->name('settings.test');
                Route::post('/crawl', 'Business\ExternalWebsiteController@crawl')->middleware('throttle:10,1')->name('crawl');
                Route::post('/crawl/cancel', 'Business\ExternalWebsiteController@cancel')->middleware('throttle:10,1')->name('crawl.cancel');
                Route::post('/stop', 'Business\ExternalWebsiteController@stop')->middleware('throttle:10,1')->name('stop');
            });

            // Existing website -> MotionGrove-hosted website: an owner-reviewed plan (URLs, 301 redirects, titles). Never
            // publishes, never touches the live external site or a domain.
            Route::prefix('from-existing')->name('existing.')->group(function () {
                Route::get('/', 'Business\ExistingSiteRebuildController@show')->name('show');
                Route::post('/prepare', 'Business\ExistingSiteRebuildController@prepare')->middleware('throttle:10,1')->name('prepare');
                Route::post('/confirm', 'Business\ExistingSiteRebuildController@confirm')->middleware('throttle:20,1')->name('confirm');
                Route::post('/start', 'Business\ExistingSiteRebuildController@start')->middleware('throttle:10,1')->name('start');
                Route::post('/apply', 'Business\ExistingSiteRebuildController@applyToDraft')->middleware('throttle:10,1')->name('apply');
            });

            Route::prefix('studio')->name('studio.')->group(function () {
                // Declared BEFORE the {tab?} catch-all so "confirm-areas" is never read as a tab.
                Route::post('/confirm-areas', 'Business\WebsiteStudioController@confirmAreas')->middleware('throttle:20,1')->name('confirm-areas');
                Route::get('/{tab?}', 'Business\WebsiteStudioController@show')->name('show');
            });

            // URL segment is deliberately "/build", NOT "/setup" — the
            // literal /setup path above already belongs to the legacy
            // WebsiteController@setup route; reusing it here would make
            // this whole group unreachable (Laravel dispatches an
            // incoming request to whichever same-method/same-path route
            // was registered first, regardless of route name). Route
            // NAMES stay "setup.*" since that is the concept, only the
            // URL segment differs.
            // Website V1 final — the real-renderer template preview (the Review
            // screen's cards and the rebuild flow) and the one look-update POST.
            Route::get('/template-preview/{templateKey}', 'Business\WebsiteLookController@templatePreview')->name('template-preview');
            Route::post('/look', 'Business\WebsiteLookController@update')->name('look.update');

            Route::prefix('build')->name('setup.')->group(function () {
                Route::get('/', 'Business\WebsiteWizardController@start')->name('start');
                Route::get('/review', 'Business\WebsiteWizardController@reviewGenerate')->name('review');
                Route::post('/generate', 'Business\WebsiteWizardController@generate')->name('generate');
                Route::post('/template', 'Business\WebsiteWizardController@chooseTemplate')->name('template');

                Route::post('/gallery/upload', 'Business\WebsiteWizardController@uploadGalleryPhotos')->name('gallery.upload');
                Route::post('/gallery/{assetUid}/update', 'Business\WebsiteWizardController@updateGalleryPhoto')->name('gallery.update');
                Route::post('/gallery/{assetUid}/move', 'Business\WebsiteWizardController@moveGalleryPhoto')->name('gallery.move');
                Route::delete('/gallery/{assetUid}', 'Business\WebsiteWizardController@removeGalleryPhoto')->name('gallery.remove');

                Route::post('/custom-section/image', 'Business\WebsiteWizardController@uploadCustomSectionImage')->name('custom-section.upload');
                Route::delete('/custom-section/image/{assetUid}', 'Business\WebsiteWizardController@removeCustomSectionImage')->name('custom-section.remove');
                Route::post('/custom-section/improve', 'Business\WebsiteWizardController@improveCustomSection')->name('custom-section.improve');

                Route::post('/backdrop-image/upload', 'Business\WebsiteWizardController@uploadBackdropImage')->name('backdrop-image.upload');
                Route::post('/backdrop-image/remove', 'Business\WebsiteWizardController@removeBackdropImage')->name('backdrop-image.remove');
                Route::post('/logo', 'Business\WebsiteWizardController@uploadLogo')->name('logo.upload');
                Route::delete('/logo', 'Business\WebsiteWizardController@removeLogo')->name('logo.remove');
                Route::post('/service-description', 'Business\WebsiteWizardController@suggestServiceDescription')->name('service-description');

                Route::get('/service-area-suggestions', 'Business\WebsiteWizardController@areaSuggestions')->name('area-suggestions');
                Route::get('/content-default', 'Business\WebsiteWizardController@contentDefault')->name('content-default');

                Route::get('/{stepKey}', 'Business\WebsiteWizardController@show')->name('step');
                Route::post('/{stepKey}/back', 'Business\WebsiteWizardController@goBack')->name('back');
                Route::post('/{stepKey}/answers', 'Business\WebsiteWizardController@autosaveAnswer')->name('autosave');
                Route::post('/{stepKey}/draft', 'Business\WebsiteWizardController@draftAnswer')->name('draft');
                Route::post('/{stepKey}/visit', 'Business\WebsiteWizardController@visitStep')->name('visit');
            });
            Route::get('/edit-setup', 'Business\WebsiteWizardController@editSetupAnswers')->name('edit-setup');

            Route::get('/pages', 'Business\WebsiteController@pages')->name('pages.index');
            Route::get('/pages/create', 'Business\WebsiteController@createPage')->name('pages.create');
            Route::post('/pages', 'Business\WebsiteController@storePage')->name('pages.store');
            Route::post('/pages/allow-indexing', 'Business\WebsiteController@allowIndexing')->name('pages.allowIndexing');
            Route::get('/pages/{pageUid}/edit', 'Business\WebsiteController@editPage')->name('pages.edit');
            Route::put('/pages/{pageUid}', 'Business\WebsiteController@updatePage')->name('pages.update');
            Route::post('/pages/{pageUid}/suggest-description', 'Business\WebsiteController@suggestDescription')->middleware('throttle:10,1')->name('pages.suggestDescription');
            Route::delete('/pages/{pageUid}', 'Business\WebsiteController@destroyPage')->name('pages.destroy');

            Route::get('/preview/{pageUid?}', 'Business\WebsiteController@preview')->name('preview');

            Route::post('/generate', 'Business\WebsiteController@generate')->name('generate');
            Route::post('/publish', 'Business\WebsiteController@publish')->name('publish');

            Route::get('/history', 'Business\WebsiteController@history')->name('history');
            Route::post('/history/{revisionUid}/rollback', 'Business\WebsiteController@rollback')->name('history.rollback');

            Route::get('/rebuild', 'Business\WebsiteController@rebuildForm')->name('rebuild.form');
            Route::post('/rebuild', 'Business\WebsiteController@rebuild')->name('rebuild');
            Route::get('/generation', 'Business\WebsiteController@generationProgress')->name('generation.progress');
            Route::get('/generation/status', 'Business\WebsiteController@generationStatus')->name('generation.status');

            Route::post('/assets', 'Business\WebsiteController@storeAsset')->name('assets.store');
            Route::delete('/assets/{assetUid}', 'Business\WebsiteController@destroyAsset')->name('assets.destroy');

            Route::get('/photos', 'Business\WebsiteController@photos')->name('photos.index');
            Route::post('/gallery', 'Business\WebsiteController@storeGallery')->name('gallery.store');
            Route::post('/pages/{pageUid}/reuse-gallery-photos', 'Business\WebsiteController@copyGalleryPhotosToPage')->name('pages.reuseGalleryPhotos');

            Route::get('/forms', 'Business\WebsiteFormsController@home')->name('forms.index');
            Route::post('/forms', 'Business\WebsiteFormsController@store')->name('forms.store');
            Route::get('/forms/{formUid}/edit', 'Business\WebsiteFormsController@edit')->name('forms.edit');
            Route::put('/forms/{formUid}', 'Business\WebsiteFormsController@update')->name('forms.update');
            Route::get('/forms/{formUid}/submissions', 'Business\WebsiteFormsController@submissions')->name('forms.submissions');

            // Website → Analytics: native funnel analytics of the published website (read-only).
            Route::get('/analytics', 'Business\WebsiteAnalyticsController@home')->name('analytics.index');

            // Website → Tracking: site-wide and page-specific marketing/conversion tracking (published pages only).
            Route::get('/tracking', 'Business\WebsiteTrackingController@home')->name('tracking.index');
            Route::post('/tracking', 'Business\WebsiteTrackingController@save')->name('tracking.save');
            Route::delete('/tracking', 'Business\WebsiteTrackingController@destroy')->name('tracking.destroy');
            Route::get('/domains', 'Business\WebsiteDomainController@home')->name('domains.index');
            Route::post('/domains', 'Business\WebsiteDomainController@store')->name('domains.store');
            Route::post('/domains/{domainUid}/verify', 'Business\WebsiteDomainController@verify')->name('domains.verify');
            Route::post('/domains/{domainUid}/retry', 'Business\WebsiteDomainController@retry')->middleware('throttle:10,1')->name('domains.retry');
            Route::post('/domains/{domainUid}/make-primary', 'Business\WebsiteDomainController@makePrimary')->name('domains.makePrimary');
            Route::delete('/domains/{domainUid}', 'Business\WebsiteDomainController@destroy')->name('domains.destroy');
        });

        /*
        |----------------------------------------------------------------
        | Website Guided Generation — Slice 2 (contract §3.3 Option A,
        | §16 Slice 2)
        |----------------------------------------------------------------
        |
        | The Business Knowledge Profile / completeness experience. A
        | dedicated, narrow, Workspace/Business-uid-scoped surface
        | reusing the identical Workspace -> Business ->
        | userCanAccessBusiness() -> WebsiteGeneration entitlement chain
        | as businesses.website.* above -- never the legacy flat
        | Customer\BusinessController. See
        | Business\BusinessKnowledgeProfileController.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/knowledge-profile')->name('businesses.knowledge-profile.')->group(function () {
            Route::get('/', 'Business\BusinessKnowledgeProfileController@show')->name('show');
            Route::get('/edit', 'Business\BusinessKnowledgeProfileController@edit')->name('edit');
            Route::put('/', 'Business\BusinessKnowledgeProfileController@update')->name('update');
            Route::put('/locations/{locationUid}/hours', 'Business\BusinessKnowledgeProfileController@updateHours')->name('locations.hours');
        });

        /*
        |----------------------------------------------------------------
        | Advanced (BYO) provider settings — relocated by Customer
        | Experience Slice 3 §4.7
        |----------------------------------------------------------------
        |
        | This block previously lived at
        | `{workspaceUid}/businesses/{businessUid}/channels`. Slice 3
        | relocates the surface under the Business's `settings/advanced`
        | namespace and REMOVES the old path — a genuine rename, not a
        | second, permanently duplicated entry point, so a request to
        | `.../channels` now falls through to Laravel's ordinary 404 for
        | an undefined route. No redirect is added; the old path was only
        | ever reachable by an actor who finds the new one from the same
        | menu entry.
        |
        | The route NAMES are deliberately unchanged. They are internal
        | identifiers, not the surface, and two files outside Slice 3's
        | allowlist bind to them by name — CustomerMenuBuilder.php:132,222
        | (the menu entry and its active-state prefix match) and
        | ViewAsProhibitedActions.php:71 (the View-As prohibition prefix).
        | Renaming them would force this slice to edit files it is not
        | authorized to touch, for no gain: §4.7 requires that the old
        | PATH stop resolving, which changing the prefix below achieves on
        | its own. Both files keep pointing at this surface, and the
        | View-As prohibition keeps covering it, with no edit.
        |
        */
        Route::prefix('{workspaceUid}/businesses/{businessUid}/settings/advanced')->name('businesses.channels.')->group(function () {
            Route::get('/', 'Business\MessagingChannelsController@channels')->name('index');
            Route::get('/connect/{provider}', 'Business\MessagingChannelsController@connect')->name('connect');
            Route::post('/connect/{provider}', 'Business\MessagingChannelsController@storeConnect');
            Route::get('/connections/{connection}', 'Business\MessagingChannelsController@show')->name('connections.show');
            Route::match(['put', 'patch'], '/connections/{connection}', 'Business\MessagingChannelsController@update')->name('connections.update');
            Route::post('/connections/{connection}/enable', 'Business\MessagingChannelsController@enable')->name('connections.enable');
            Route::post('/connections/{connection}/disable', 'Business\MessagingChannelsController@disable')->name('connections.disable');
        });

        /*
        |----------------------------------------------------------------
        | Text messaging — the entire messaging setup/health hub
        |----------------------------------------------------------------
        |
        | Owner product decision: the customer should never need to
        | understand or configure a "messaging channel". This is the ONE
        | customer-facing Settings surface every tier (Core, Growth, and an
        | Agency Business using managed transport) sees — get a number,
        | complete messaging registration, then number/Ready status,
        | texting/picture-message availability, Delivery & usage, and a
        | link to usage & billing. No provider name, no credential field,
        | no "10DLC": those stay confined to the Agency-only Advanced
        | (BYO) surface above, which these routes do not touch, replace,
        | or gate access to.
        |
        */
        // A Business's Settings hub — the sidebar's one Settings destination.
        Route::get('{workspaceUid}/businesses/{businessUid}/settings', 'Business\BusinessSettingsController@show')->name('businesses.settings.show');

        // Customer outbound calling backend (JSON; no browser audio yet). See VoiceCallController.
        Route::post('{workspaceUid}/businesses/{businessUid}/calls', 'Business\VoiceCallController@store')->middleware('throttle:30,1')->name('businesses.calls.store');
        Route::get('{workspaceUid}/businesses/{businessUid}/calls/numbers', 'Business\VoiceCallController@numbers')->middleware('throttle:60,1')->name('businesses.calls.numbers');
        Route::post('{workspaceUid}/businesses/{businessUid}/calls/browser-session', 'Business\VoiceCallController@browserSession')->middleware('throttle:20,1')->name('businesses.calls.browser-session');
        // Inbound browser calls (flag-gated + pilot-gated server-side): availability heartbeat, ringing calls for THIS user,
        // and the one-winner answer / decline. Declared before calls/{callUid} so 'incoming' is never read as a call uid.
        Route::post('{workspaceUid}/businesses/{businessUid}/calls/presence', 'Business\VoiceCallController@presence')->middleware('throttle:6,1')->name('businesses.calls.presence');
        Route::get('{workspaceUid}/businesses/{businessUid}/calls/incoming', 'Business\VoiceCallController@incoming')->middleware('throttle:60,1')->name('businesses.calls.incoming');
        Route::post('{workspaceUid}/businesses/{businessUid}/calls/{callUid}/answer', 'Business\VoiceCallController@answer')->middleware('throttle:30,1')->name('businesses.calls.answer');
        Route::post('{workspaceUid}/businesses/{businessUid}/calls/{callUid}/decline', 'Business\VoiceCallController@decline')->middleware('throttle:30,1')->name('businesses.calls.decline');

        // Settings -> Calling: how a Business's inbound calls are routed. Mutations need the manage_inbound_calling authority.
        Route::prefix('{workspaceUid}/businesses/{businessUid}/settings/calling')->name('businesses.calling.')->group(function () {
            Route::get('/', 'Business\BusinessCallingSettingsController@show')->name('show');
            Route::put('/', 'Business\BusinessCallingSettingsController@update')->name('update');
            Route::post('/forward/verify', 'Business\BusinessCallingSettingsController@sendVerification')->middleware('throttle:5,10')->name('forward.verify');
            Route::post('/forward/confirm', 'Business\BusinessCallingSettingsController@confirmVerification')->middleware('throttle:10,10')->name('forward.confirm');
            Route::delete('/forward', 'Business\BusinessCallingSettingsController@removeForward')->name('forward.remove');
        });

        Route::get('{workspaceUid}/businesses/{businessUid}/calls/{callUid}', 'Business\VoiceCallController@show')->name('businesses.calls.show');
        Route::post('{workspaceUid}/businesses/{businessUid}/calls/{callUid}/hangup', 'Business\VoiceCallController@hangup')->middleware('throttle:60,1')->name('businesses.calls.hangup');
        Route::post('{workspaceUid}/businesses/{businessUid}/calls/{callUid}/wrapup', 'Business\VoiceCallController@wrapup')->middleware('throttle:30,1')->name('businesses.calls.wrapup');

        Route::prefix('{workspaceUid}/businesses/{businessUid}/settings/text-messaging')->name('businesses.text-messaging.')->group(function () {
            Route::get('/', 'Business\TextMessagingController@show')->name('show');

            // STATE 1 — no number yet.
            Route::post('/number/search', 'Business\TextMessagingController@searchNumber')->name('number.search');
            Route::post('/number/order', 'Business\TextMessagingController@orderNumber')->name('number.order');
            Route::get('/number/order/status', 'Business\TextMessagingController@numberOrderStatus')->middleware('throttle:60,1')->name('number-order.status');

            // Review correction — the verify-first sequence's entry point:
            // Telnyx genuinely supports completing 10DLC business
            // verification before any local number exists. Never used for
            // toll-free, whose own carrier verification always requires an
            // already-owned number.
            Route::post('/registration/start-local-verification', 'Business\TextMessagingController@startLocalVerification')->name('registration.start-local-verification');
            Route::post('/registration/leave-local-setup', 'Business\TextMessagingController@leaveLocalSetup')->name('registration.leave-local-setup');

            // STATE 2 — number acquired, messaging registration required.
            Route::post('/registration', 'Business\TextMessagingController@updateRegistration')->name('registration.update');
            Route::post('/registration/submit', 'Business\TextMessagingController@submitRegistration')->name('registration.submit');
            Route::post('/registration/refresh', 'Business\TextMessagingController@refreshRegistrationProgress')->middleware('throttle:10,1')->name('registration.refresh');

            // STATE 3 — Delivery & usage (relocated out of Business Results,
            // see AnalyticsController's own overview: operational messaging
            // metrics live here now, never on the Results page).
            Route::get('/delivery-usage', 'Business\TextMessagingController@deliveryUsage')->name('delivery-usage');

            // STATE 3 — which Locations use this number. Lets a workflow limited to
            // Locations prove its text speaks for them (see
            // BusinessMessagingIdentityResolver::numberServes).
            Route::put('/number/locations', 'Business\TextMessagingController@updateNumberLocations')->name('number.locations.update');

            // STATE 3 — port a number out (messaging contract §13.4). Records
            // and tracks the request only; see PortOutRequestManager.
            Route::post('/number/port-out', 'Business\TextMessagingController@requestPortOut')->name('number.port-out.request');
            Route::post('/number/port-out/cancel', 'Business\TextMessagingController@cancelPortOutRequest')->name('number.port-out.cancel');
        });

        /*
        |----------------------------------------------------------------
        | Agency AI Prospecting foundation
        |----------------------------------------------------------------
        |
        | Workspace-level (never Business-scoped) acquisition system —
        | the Agency itself finding/messaging external businesses to
        | acquire as clients. Deliberately a sibling of the
        | {workspaceUid}/businesses/... routes above, never nested under
        | them. See Workspace\AgencyProspectingController.
        |
        */
        // Agency Settings -> Calling: picks WHICH business's (existing, business-scoped) Calling settings to open. No calling logic here.
        Route::get('{workspaceUid}/calling', 'Workspace\AgencyCallingChooserController@choose')->name('calling.index');

        Route::prefix('{workspaceUid}/prospecting')->name('prospecting.')->group(function () {
            Route::get('/', 'Workspace\AgencyProspectingController@overview')->name('overview');

            Route::get('/prospects', 'Workspace\AgencyProspectingController@prospects')->name('prospects.index');
            Route::post('/prospects', 'Workspace\AgencyProspectingController@storeProspect')->name('prospects.store');
            // Existing clients, STOP list and the smart CSV import. Registered BEFORE /prospects/{prospect}.
            Route::get('/prospects/clients', 'Workspace\AgencyOutreachClientsController@clients')->name('prospects.clients');
            Route::post('/prospects/clients', 'Workspace\AgencyOutreachClientsController@addClient')->name('prospects.clients.store');
            Route::post('/prospects/clients/{exclusion}/remove', 'Workspace\AgencyOutreachClientsController@removeClient')->name('prospects.clients.remove');
            Route::get('/prospects/excluded', 'Workspace\AgencyOutreachClientsController@excluded')->name('prospects.excluded');
            Route::get('/prospects/import', 'Workspace\AgencyOutreachClientsController@importForm')->name('prospects.import');
            Route::post('/prospects/import', 'Workspace\AgencyOutreachClientsController@importUpload')->name('prospects.import.upload');
            Route::get('/prospects/import/{batch}', 'Workspace\AgencyOutreachClientsController@importReview')->name('prospects.import.review');
            Route::post('/prospects/import/{batch}/map', 'Workspace\AgencyOutreachClientsController@importRemap')->name('prospects.import.map');
            Route::get('/prospects/import/{batch}/done', 'Workspace\AgencyOutreachClientsController@importDone')->name('prospects.import.done');
            Route::post('/prospects/import/{batch}/commit', 'Workspace\AgencyOutreachClientsController@importCommit')->name('prospects.import.commit');
            Route::post('/prospects/{prospect}/client-won', 'Workspace\AgencyOutreachClientsController@markClientWon')->name('prospects.client-won');
            Route::get('/prospects/{prospect}', 'Workspace\AgencyProspectingController@showProspect')->name('prospects.show');
            Route::post('/prospects/{prospect}/stop', 'Workspace\AgencyProspectingController@stopProspect')->name('prospects.stop');
            Route::post('/prospects/{prospect}/mark-booked', 'Workspace\AgencyProspectingController@markProspectBooked')->name('prospects.mark-booked');
            Route::post('/prospects/{prospect}/re-engage', 'Workspace\AgencyProspectingController@reEngageProspect')->name('prospects.re-engage');

            Route::get('/campaigns', 'Workspace\AgencyProspectingController@campaigns')->name('campaigns.index');
            Route::post('/campaigns', 'Workspace\AgencyProspectingController@storeCampaign')->name('campaigns.store');
            Route::get('/campaigns/{campaign}', 'Workspace\AgencyProspectingController@showCampaign')->name('campaigns.show');
            Route::post('/campaigns/{campaign}/status', 'Workspace\AgencyProspectingController@updateCampaignStatus')->name('campaigns.status');
            Route::post('/campaigns/{campaign}/end', 'Workspace\AgencyProspectingController@endCampaign')->name('campaigns.end');
            Route::post('/campaigns/{campaign}/members', 'Workspace\AgencyProspectingController@enrollProspect')->name('campaigns.members.store');

            Route::get('/settings', 'Workspace\AgencyProspectingController@settings')->name('settings.show');
            Route::post('/settings', 'Workspace\AgencyProspectingController@updateSettings')->name('settings.update');

            // Contact-group recipients for managed Outreach campaigns.
            Route::get('/recipient-groups/summary', 'Workspace\AgencyOutreachController@groupSummary')->name('recipient-groups.summary');
            Route::post('/campaigns/{campaign}/recipients/refresh', 'Workspace\AgencyOutreachController@refreshRecipients')->name('campaigns.recipients.refresh');
            Route::post('/campaigns/{campaign}/recipients/group', 'Workspace\AgencyOutreachController@changeRecipientGroup')->name('campaigns.recipients.group');

            Route::post('/campaigns/{campaign}/config', 'Workspace\AgencyProspectingController@updateCampaignConfig')->name('campaigns.config');
            Route::post('/campaigns/{campaign}/messages', 'Workspace\AgencyOutreachController@updateCampaignMessages')->name('campaigns.messages');

            // Saved campaign templates (Workspace-owned). A campaign copies a template when it is created.
            Route::get('/templates', 'Workspace\AgencyOutreachTemplateController@templates')->name('templates.index');
            Route::post('/templates', 'Workspace\AgencyOutreachTemplateController@saveTemplate')->name('templates.store');
            Route::post('/templates/{template}/duplicate', 'Workspace\AgencyOutreachTemplateController@duplicateTemplate')->name('templates.duplicate');
            Route::post('/templates/{template}/rename', 'Workspace\AgencyOutreachTemplateController@renameTemplate')->name('templates.rename');
            Route::post('/templates/{template}', 'Workspace\AgencyOutreachTemplateController@updateTemplate')->name('templates.update');
            Route::post('/campaigns/{campaign}/start', 'Workspace\AgencyProspectingController@startCampaign')->name('campaigns.start');

            // Agency Outreach V1 — Conversations, Script & Settings, managed campaigns.
            // View-As never reaches these: every customer.workspaces.* route is Denied there.
            Route::get('/analytics', 'Workspace\AgencyOutreachAnalyticsController@dashboard')->name('analytics.index');
            Route::get('/analytics/export', 'Workspace\AgencyOutreachAnalyticsController@export')->name('analytics.export');
            Route::get('/analytics/steps/{step}', 'Workspace\AgencyOutreachAnalyticsController@step')->where('step', '[A-Za-z0-9_.:-]+')->name('analytics.step');
            Route::get('/conversations', 'Workspace\AgencyOutreachController@conversations')->name('conversations.index');
            Route::post('/conversations/{member}/pause-ai', 'Workspace\AgencyOutreachController@pauseAi')->name('conversations.pause');
            Route::post('/conversations/{member}/resume-ai', 'Workspace\AgencyOutreachController@resumeAi')->name('conversations.resume');
            Route::get('/unanswered', 'Workspace\AgencyOutreachUnansweredController@queue')->name('unanswered.index');
            Route::post('/unanswered/{item}/answer', 'Workspace\AgencyOutreachUnansweredController@addAnswer')->name('unanswered.answer');
            Route::post('/unanswered/{item}/link', 'Workspace\AgencyOutreachUnansweredController@linkAnswer')->name('unanswered.link');
            Route::post('/unanswered/{item}/dismiss', 'Workspace\AgencyOutreachUnansweredController@dismiss')->name('unanswered.dismiss');
            Route::get('/script', 'Workspace\AgencyOutreachController@script')->name('script.show');
            Route::post('/script', 'Workspace\AgencyOutreachController@updateScript')->name('script.update');
            Route::post('/script/preview', 'Workspace\AgencyOutreachController@previewScript')->name('script.preview');
            Route::post('/campaigns-managed', 'Workspace\AgencyOutreachController@storeManagedCampaign')->name('campaigns.managed.store');
            Route::post('/sending/resume', 'Workspace\AgencyOutreachController@resumeSending')->name('sending.resume');

            /*
            |----------------------------------------------------------------
            | Runtime pass — Prospecting Channels (Workspace-owned Twilio/
            | Telnyx sending identity). See
            | Workspace\AgencyProspectingChannelController.
            |----------------------------------------------------------------
            */
            Route::get('/phone-messaging', 'Workspace\AgencyProspectingChannelController@phoneMessaging')->name('phone-messaging');
            Route::post('/phone-messaging/sender', 'Workspace\AgencyProspectingChannelController@setSender')->name('phone-messaging.sender');

            Route::prefix('channels')->name('channels.')->group(function () {
                Route::get('/', 'Workspace\AgencyProspectingChannelController@channels')->name('index');
                Route::get('/connect/{provider}', 'Workspace\AgencyProspectingChannelController@connect')->name('connect');
                Route::post('/connect/{provider}', 'Workspace\AgencyProspectingChannelController@storeConnect');
                Route::get('/{channel}', 'Workspace\AgencyProspectingChannelController@show')->name('show');
                Route::match(['put', 'patch'], '/{channel}', 'Workspace\AgencyProspectingChannelController@update')->name('update');
                Route::post('/{channel}/enable', 'Workspace\AgencyProspectingChannelController@enable')->name('enable');
                Route::post('/{channel}/disable', 'Workspace\AgencyProspectingChannelController@disable')->name('disable');
                Route::post('/{channel}/disconnect', 'Workspace\AgencyProspectingChannelController@disconnect')->name('disconnect');
                Route::post('/{channel}/recheck', 'Workspace\AgencyProspectingChannelController@recheck')->middleware('throttle:12,1')->name('recheck');
                // Agency-owned Telnyx Voice (outbound browser calling). Explicit actions only; nothing here changes Telnyx.
                Route::put('/{channel}/voice', 'Workspace\AgencyVoiceSetupController@save')->name('voice.save');
                Route::post('/{channel}/voice/verify', 'Workspace\AgencyVoiceSetupController@verify')->name('voice.verify');
                Route::post('/{channel}/voice/enable', 'Workspace\AgencyVoiceSetupController@enable')->name('voice.enable');
                Route::post('/{channel}/voice/disable', 'Workspace\AgencyVoiceSetupController@disable')->name('voice.disable');
            });
        });
    });



// Conversational onboarding (off unless GUIDED_SETUP_ENABLED).
require __DIR__.'/guided_setup.php';
