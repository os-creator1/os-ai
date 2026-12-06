<?php

    // Email unsubscribe (Newsletters): GET confirms, POST records. Throttled per visitor.
    Route::get('email/unsubscribe/{token}', 'EmailUnsubscribeController@show')->middleware('throttle:30,1')->name('email.unsubscribe.show');
    Route::post('email/unsubscribe/{token}', 'EmailUnsubscribeController@store')->middleware('throttle:20,1')->name('email.unsubscribe.store');

    Route::get('book/{bookingTypeUuid}', 'Customer\PublicBookingController@show')
        ->whereUuid('bookingTypeUuid')->middleware('attribution.capture')->name('public.booking.show');
    // The scheduler's two read-only questions while a guest browses. Sized for a
    // real visitor paging months and trying days, far above the 10/minute write.
    Route::get('book/{bookingTypeUuid}/dates', 'Customer\PublicBookingController@dates')
        ->whereUuid('bookingTypeUuid')->middleware('throttle:60,1')->name('public.booking.dates');
    Route::get('book/{bookingTypeUuid}/slots', 'Customer\PublicBookingController@slots')
        ->whereUuid('bookingTypeUuid')->middleware('throttle:60,1')->name('public.booking.slots');
    // Public mutation: 10 attempts per minute matches the lower end of the
    // existing customer write limits while allowing a real guest to retry a slot.
    Route::post('book/{bookingTypeUuid}', 'Customer\PublicBookingController@store')
        ->whereUuid('bookingTypeUuid')->middleware('throttle:10,1')->name('public.booking.store');
    Route::get('book/{bookingTypeUuid}/confirmed', 'Customer\PublicBookingController@confirmed')
        ->whereUuid('bookingTypeUuid')->name('public.booking.confirmed');

    /*
    | MotionGrove "Book a Demo" — a fixed, stable address for the marketing site
    | that adapts the same public booking engine to one designated internal
    | Booking Type (config demo_booking.*). Same limits as /book/{uuid}; every
    | route 404s unless a Booking Type is designated and Turnstile is configured.
    */
    Route::get('book-demo', 'Customer\DemoBookingController@page')
        ->middleware('attribution.capture')->name('demo.booking.show');
    Route::get('book-demo/dates', 'Customer\DemoBookingController@demoDates')
        ->middleware('throttle:60,1')->name('demo.booking.dates');
    Route::get('book-demo/slots', 'Customer\DemoBookingController@demoSlots')
        ->middleware('throttle:60,1')->name('demo.booking.slots');
    Route::post('book-demo/details', 'Customer\DemoBookingController@details')
        ->middleware('throttle:30,1')->name('demo.booking.details');
    Route::post('book-demo', 'Customer\DemoBookingController@submit')
        ->middleware('throttle:10,1')->name('demo.booking.store');
    Route::get('book-demo/confirmed', 'Customer\DemoBookingController@demoConfirmed')
        ->name('demo.booking.confirmed');
    // Guest cancel / reschedule: authority is the signed, expiring link (checked in the controller, which
    // ignores only the browsing `date`), retired when the appointment moves. Same limits as the booking write.
    Route::get('book-demo/manage/{appointmentUid}', 'Customer\DemoBookingManageController@manage')
        ->middleware('throttle:60,1')->name('demo.booking.manage');
    Route::post('book-demo/manage/{appointmentUid}', 'Customer\DemoBookingManageController@act')
        ->middleware('throttle:10,1')->name('demo.booking.manage.act');

    /*
    | Forms V1 — a form's own public link. {deploymentUid} is the persisted
    | FormDeployment uid: the deterministic evidence of WHICH Location a
    | submission belongs to. Every action re-runs the full authority stack and
    | answers any refusal with the same 404. The POST is the one public mutation
    | and is held to the same 10/minute the public booking and document-sign
    | mutations use; the GET is sized for a real visitor who reloads.
    */
    Route::get('forms/{deploymentUid}', 'Public\PublicFormController@show')
        ->whereUuid('deploymentUid')->middleware(['throttle:60,1', 'attribution.capture', 'forms.frame'])->name('public.forms.show');
    // A questionnaire page. The token (nonce.version.hmac) is part of the address:
    // it is the visitor's bearer for ONE in-progress, version-pinned flow, in the
    // same two-segment spirit as the secure document link. A stale, skipped or
    // invented page is a 404.
    Route::get('forms/{deploymentUid}/s/{token}/{pageKey}', 'Public\PublicFormController@page')
        ->whereUuid('deploymentUid')
        ->where('token', '[0-9a-f]{32}\.[1-9][0-9]{0,18}\.[0-9a-f]{64}')
        ->where('pageKey', '[a-z][a-z0-9_]{0,31}')
        ->middleware(['throttle:60,1', 'forms.frame'])->name('public.forms.page');
    Route::post('forms/{deploymentUid}', 'Public\PublicFormController@submit')
        ->whereUuid('deploymentUid')->middleware(['throttle:10,1', 'forms.frame'])->name('public.forms.submit');
    Route::get('forms/{deploymentUid}/thanks', 'Public\PublicFormController@thanks')
        ->whereUuid('deploymentUid')->middleware(['throttle:60,1', 'forms.frame'])->name('public.forms.thanks');

    /*
    | Implementation Contract 17 §6.3 — the secure document link.
    |
    | Two segments, and the split is load-bearing: {uid} LOCATES the row and
    | {token} AUTHENTICATES it, because the token is stored as a bcrypt hash
    | and therefore cannot be a lookup key. Mirrors client_workspace_invitations.
    |
    | NO IMPLICIT ROUTE-MODEL BINDING, deliberately. Both segments arrive as
    | plain strings and the controller resolves them itself, so the failure
    | the §6.3 `->missing()` delta exists to prevent — an unresolved binding
    | rendering a 500, as PublicContactOptInTest documents happening on the
    | opt-in route — is structurally impossible here rather than patched. No
    | segment is constrained either: a malformed uid must reach the same
    | uniform refusal as an unknown one, never a differently-shaped router
    | 404 that an attacker could distinguish.
    |
    | THROTTLED (§6.3 delta 1). This is an unauthenticated, high-value target
    | — the link both signs and, from Sub-slice E, pays. The GET is sized for
    | a real recipient who opens, refreshes and revisits the page, including
    | on a shared office IP, while refusing the volume a token-guessing sweep
    | needs: 30/minute. The POST is a deliberate, once-per-document human act
    | and is held to the same 10/minute the public booking mutation uses.
    */
    Route::get('documents/{uid}/{token}', 'Public\PublicDocumentController@show')
        ->middleware('throttle:30,1')->name('public.documents.show');
    Route::post('documents/{uid}/{token}/sign', 'Public\PublicDocumentController@sign')
        ->middleware('throttle:public-document-sign')->name('public.documents.sign');

    /*
    | Sub-slice E §6.3.2 — the ONE payment-start endpoint. Same {uid}/{token}
    | possession, same §6.3.1 rechecks, and §7.2's PAY START behind it. Its
    | request schema carries no card data and no Stripe account: the connected
    | account is server-derived from the payment row (§7.2.2).
    |
    | Held to the same 10/minute as signing — it is a deliberate human act,
    | and re-driving an existing attempt is idempotent anyway.
    */
    Route::post('documents/{uid}/{token}/pay', 'Public\PublicDocumentController@payStart')
        ->middleware('throttle:public-document-pay')->name('public.documents.pay');

    /*
    | Payment STATUS for the return from Stripe and for bounded polling. Same
    | {uid}/{token} possession; read-only for the customer, creates nothing, and
    | only reconciles the EXISTING attempt through the shared finalizer. Bounded
    | at 30/minute, comfortably above the page's own capped polling.
    */
    Route::get('documents/{uid}/{token}/pay/status', 'Public\PublicDocumentController@payStatus')
        ->middleware('throttle:public-document-pay-status')->name('public.documents.pay.status');

    /*
    | Sub-slice E §5.8/§8.2 — money lane B's OWN Connect webhook, at its own
    | path with its own secret, deliberately separate from lane D's
    | `stripe/webhook/usage-billing`. CSRF-exempt (VerifyCsrfToken::$except)
    | because Stripe signs the raw body instead; that signature is verified
    | before a single row is inserted.
    |
    | Generously throttled rather than tightly: Stripe retries on 5xx and one
    | platform endpoint receives events for every connected account, so the
    | bound must sit well above real delivery-plus-retry volume while still
    | refusing a resource-exhaustion attempt.
    */
    Route::post('stripe/webhook/business-payments', 'Public\BusinessPaymentWebhookController@handle')
        ->middleware('throttle:600,1')->name('public.business-payments.webhook');

    /*
    | Implementation Contract 21 §2/§12 — money lane A's OWN webhook, at its
    | own path with its own secret. Three lanes, three endpoints, three
    | secrets: lane B's Connect endpoint above and lane D's usage-billing
    | endpoint below are deliberately separate, so a platform-subscription
    | event can never be verified by, or resolved against, another lane.
    |
    | CSRF-exempt (VerifyCsrfToken::$except) because Stripe signs the raw body
    | instead; that signature is verified before a single row is inserted.
    | Throttled on the same generous basis: Stripe retries on 5xx, so the bound
    | sits well above real delivery-plus-retry volume while still refusing a
    | resource-exhaustion attempt.
    */
    Route::post('stripe/webhook/platform-subscriptions', 'Public\PlatformSubscriptionWebhookController@handle')
        ->middleware('throttle:600,1')->name('public.platform-subscriptions.webhook');

    /*
    |--------------------------------------------------------------------------
    | Lane C §C4.1 — money lane C's OWN webhook endpoint and signing secret.
    |
    | The fourth of four. A client's subscription to an AGENCY is a different
    | economic relationship from the Agency's own subscription to us (lane A
    | above), from a Business's customer revenue (lane B) and from usage funding
    | (lane D). Four lanes, four endpoints, four secrets, so an event for one
    | can never be verified by, or resolved against, another.
    |
    | These are CONNECT events: one endpoint receives them for every Agency's
    | connected account and each carries its own `account`, which the job proves
    | belongs to a known Agency connection AND matches the subscription the
    | event claims to be about.
    |
    | CSRF-exempt (VerifyCsrfToken::$except) because Stripe signs the raw body
    | instead; that signature is verified before a single row is inserted.
    |--------------------------------------------------------------------------
    */
    Route::post('stripe/webhook/agency-subscriptions', 'Public\AgencySubscriptionWebhookController@handle')
        ->middleware('throttle:600,1')->name('public.agency-subscriptions.webhook');

    /*
    |--------------------------------------------------------------------------
    | White Label — an Agency's published marketing site, on the platform host.
    | Public and read-only; the id is the site's own unguessable public id, never
    | a workspace uid. Signup/checkout routes sit beside it (AgencySiteSignupController).
    |--------------------------------------------------------------------------
    */
    Route::get('w/{publicId}', 'Public\AgencySiteController@home')->whereUuid('publicId')->name('agency.site.home');
    Route::get('w/{publicId}/css/marketing.css', 'Public\AgencySiteController@css')->whereUuid('publicId')->name('agency.site.css');
    Route::get('w/{publicId}/login', 'Public\AgencySiteLoginController@show')
        ->whereUuid('publicId')->middleware('throttle:60,1')->name('agency.site.login');
    Route::get('w/{publicId}/signup/{planUid}', 'Public\AgencySiteSignupController@show')
        ->whereUuid('publicId')->whereUuid('planUid')->name('agency.site.signup');
    Route::post('w/{publicId}/signup/{planUid}', 'Public\AgencySiteSignupController@store')
        ->whereUuid('publicId')->whereUuid('planUid')->middleware('throttle:10,1')->name('agency.site.signup.store');
    Route::get('w/{publicId}/{page}', 'Public\AgencySiteController@page')
        ->whereUuid('publicId')->where('page', 'product|solutions|how-it-works|customers|pricing')->name('agency.site.page');

    /**
     * All public routes listed here. No middleware will not affect these routes
     */
    Route::get('contacts/{contact}/subscribe-url', 'Customer\ContactsController@subscribeURL')->name('contacts.subscribe_url');
    Route::post('contacts/{contact}/subscribe-url', 'Customer\ContactsController@insertContactBySubscriptionForm')
        ->middleware('throttle:public-contact-consent')->name('contacts.subscribe_url.store');
    Route::any('dlr/twilio', 'Customer\DLRController@dlrTwilio')->name('dlr.twilio');
    Route::any('inbound/twilio/{gateway?}', 'Customer\DLRController@inboundTwilio')->name('inbound.twilio');

    Route::any('inbound/twilio-copilot/{gateway?}', 'Customer\DLRController@inboundTwilioCopilot')->name('inbound.twilio_copilot');
    Route::any('dlr/routemobile', 'Customer\DLRController@dlrRouteMobile')->name('dlr.routemobile');
    Route::any('dlr/textlocal', 'Customer\DLRController@dlrTextLocal')->name('dlr.textlocal');
    Route::any('inbound/textlocal/{gateway?}', 'Customer\DLRController@inboundTextLocal')->name('inbound.textlocal');
    Route::any('dlr/plivo', 'Customer\DLRController@dlrPlivo')->name('dlr.plivo');
    Route::any('inbound/plivo/{gateway?}', 'Customer\DLRController@inboundPlivo')->name('inbound.plivo');
    Route::any('inbound/plivo-powerpack/{gateway?}', 'Customer\DLRController@inboundPlivoPowerPack')->name('inbound.plivo_powerpack');
    Route::any('dlr/smsglobal', 'Customer\DLRController@dlrSMSGlobal')->name('dlr.smsglobal');
    Route::any('dlr/bulksms', 'Customer\DLRController@dlrBulkSMS')->name('dlr.bulksms');
    Route::any('inbound/bulksms/{gateway?}', 'Customer\DLRController@inboundBulkSMS')->name('inbound.bulksms');
    Route::any('dlr/vonage', 'Customer\DLRController@dlrVonage')->name('dlr.vonage');
    Route::any('inbound/vonage/{gateway?}', 'Customer\DLRController@inboundVonage')->name('inbound.vonage');
    Route::any('inbound/bird/{gateway?}', 'Customer\DLRController@inboundBird')->name('inbound.bird');
    Route::any('dlr/infobip', 'Customer\DLRController@dlrInfobip')->name('dlr.infobip');
    Route::any('inbound/signalwire/{gateway?}', 'Customer\DLRController@inboundSignalwire')->name('inbound.signalwire');
    Route::any('inbound/telnyx/{gateway?}', 'Customer\DLRController@inboundTelnyx')->name('inbound.telnyx');
    // Customer Experience Slice 3 §4.6.1 — the managed Telnyx inbound
    // route. Distinct from the legacy BYO route above, which §4.6.5
    // disables for Business-facing BYO connections.
    //
    // THROTTLED (audit P8). This endpoint is public and unauthenticated
    // until its Ed25519 signature is verified, so an attacker can drive it
    // as hard as they like. The bound is deliberately generous rather than
    // tight: it has to sit comfortably above a real provider's delivery AND
    // retry rate — Telnyx redelivers on 5xx, which §4.6's early-DLR budget
    // now deliberately relies on — while still refusing the volume a
    // resource-exhaustion attempt needs. 600/minute is roughly ten webhooks
    // a second sustained, far past this platform's real inbound rate and
    // far below what an attacker would want.
    Route::post('inbound/telnyx-managed', 'Customer\DLRController@inboundTelnyxManaged')
        ->middleware('throttle:600,1')
        ->name('inbound.telnyx_managed');
    // Telnyx porting-order status webhooks (number port-in). Ed25519-verified, idempotent by event id.
    Route::post('webhooks/telnyx-porting', 'Messaging\TelnyxPortingWebhookController@handle')
        ->middleware('throttle:120,1')
        ->name('webhooks.telnyx_porting');
    // Telnyx Call Control voice status events (admin test call). Ed25519-verified, idempotent by event id.
    Route::post('webhooks/telnyx-voice', 'Voice\TelnyxVoiceWebhookController@handle')
        ->middleware('throttle:120,1')
        ->name('webhooks.telnyx_voice');
    // An agency's OWN Telnyx account's Call Control events: one channel per URL (opaque uid + HMAC token), signed with that
    // agency's own public key, applied only to that channel's calls. Outbound browser calling only.
    Route::post('webhooks/voice/{channelUid}/{token}/telnyx', 'Voice\AgencyByoTelnyxVoiceWebhookController@handle')
        ->middleware('throttle:120,1')
        ->name('voice.webhooks.agency_telnyx');
    Route::any('inbound/teletopiasms/{gateway?}', 'Customer\DLRController@inboundTeletopiasms')->name('inbound.teletopiasms');
    Route::any('inbound/flowroute/{gateway?}', 'Customer\DLRController@inboundFlowRoute')->name('inbound.flowroute');
    Route::any('dlr/easysendsms', 'Customer\DLRController@dlrEasySendSMS')->name('dlr.easysendsms');
    Route::any('inbound/easysendsms/{gateway?}', 'Customer\DLRController@inboundEasySendSMS')->name('inbound.easysendsms');
    Route::any('inbound/skyetel/{gateway?}', 'Customer\DLRController@inboundSkyetel')->name('inbound.skyetel');
    Route::any('inbound/chatapi/{gateway?}', 'Customer\DLRController@inboundChatApi')->name('inbound.chatapi');

    Route::any('dlr/callr', 'Customer\DLRController@dlrCallr')->name('dlr.callr');
    Route::any('inbound/callr/{gateway?}', 'Customer\DLRController@inboundCallr')->name('inbound.callr');

    Route::any('dlr/cm', 'Customer\DLRController@dlrCM')->name('dlr.cm');
    Route::any('inbound/cm/{gateway?}', 'Customer\DLRController@inboundCM')->name('inbound.cm');

    Route::any('dlr/africastalking', 'Customer\DLRController@dlrAfricasTalking')->name('dlr.africastalking');
    Route::any('dlr/1s2u', 'Customer\DLRController@dlr1s2u')->name('dlr.1s2u');

    Route::any('inbound/bandwidth/{gateway?}', 'Customer\DLRController@inboundBandwidth')->name('inbound.bandwidth');

    Route::any('inbound/solucoesdigitais/{gateway?}', 'Customer\DLRController@inboundSolucoesdigitais')->name('inbound.solucoesdigitais');

    Route::any('dlr/keccelsms', 'Customer\DLRController@dlrKeccelSMS')->name('dlr.keccelsms');

    Route::any('dlr/gatewayapi', 'Customer\DLRController@dlrGatewayApi')->name('dlr.gatewayapi');

    // Legacy Provider Webhook Measurement Contract §4 (S1): this route was
    // registered twice, identical URI/verb/controller/method/name. Laravel's
    // later registration always won, so the earlier declaration was already
    // unreachable dead code. Removed; the surviving line below is the one
    // that was already serving traffic — behaviour is unchanged.
    Route::any('inbound/gatewayapi/{gateway?}', 'Customer\DLRController@inboundGatewayApi')->name('inbound.gatewayapi');
    Route::any('dlr/smsvas', 'Customer\DLRController@dlrSMSVas')->name('dlr.smsvas');

    Route::any('dlr/advancemsgsys', 'Customer\DLRController@dlrAdvanceMSGSys')->name('dlr.advancemsgsys');

    /*Version 3.5*/
    Route::any('dlr/d7networks', 'Customer\DLRController@dlrD7networks')->name('dlr.d7networks');

    Route::any('inbound/teleapi/{gateway?}', 'Customer\DLRController@inboundTeleAPI')->name('inbound.teleapi');

    /*Version 3.6*/
    Route::any('dlr/amazon-sns', 'Customer\DLRController@dlrAmazonSNS')->name('dlr.amazon-sns');
    Route::any('dlr/nimbuz', 'Customer\DLRController@dlrNimbuz')->name('dlr.nimbuz');

    Route::any('inbound/whatsender/{gateway?}', 'Customer\DLRController@inboundWhatsender')->name('inbound.Whatsender');

    Route::any('dlr/gatewaysa', 'Customer\DLRController@dlrGatewaySa')->name('dlr.gatewaysa');

    Route::any('inbound/cheapglobalsms/{gateway?}', 'Customer\DLRController@inboundCheapglobalsms')->name('inbound.cheapglobalsms');

    Route::any('dlr/smsmode', 'Customer\DLRController@dlrSMSMode')->name('dlr.smsmode');
    Route::any('inbound/smsmode/{gateway?}', 'Customer\DLRController@inboundSMSMode')->name('inbound.smsmode');

    Route::any('inbound/infobip/{gateway?}', 'Customer\DLRController@inboundInfobip')->name('inbound.infobip');

    /*Version 3.7*/
    Route::any('inbound/voximplant/{gateway?}', 'Customer\DLRController@inboundVoximplant')->name('inbound.voximplant');
    Route::any('inbound/inteliquent/{gateway?}', 'Customer\DLRController@inboundInteliquent')->name('inbound.inteliquent');

    /*Version 3.8*/
    Route::any('dlr/hutch', 'Customer\DLRController@dlrHutchLK')->name('dlr.hutch');
    Route::any('inbound/clicksend/{gateway?}', 'Customer\DLRController@inboundClickSend')->name('inbound.clicksend');
    Route::any('dlr/moceanapi', 'Customer\DLRController@dlrMoceanAPI')->name('dlr.moceanapi');
    Route::any('dlr/airtel-india', 'Customer\DLRController@dlrAirtelIndia')->name('dlr.airtel-india');
    Route::any('inbound/clickatell/{gateway?}', 'Customer\DLRController@inboundClickatell')->name('inbound.clickatell');
    Route::any('dlr/simpletexting', 'Customer\DLRController@dlrSimpleTexting')->name('dlr.simpletexting');
    Route::any('inbound/simpletexting/{gateway?}', 'Customer\DLRController@inboundSimpleTexting')->name('inbound.simpletexting');
    Route::any('dlr/dinstar', 'Customer\DLRController@dlrDinstar')->name('dlr.dinstar');

    /*Version 3.9*/
    Route::any('dlr/mp', 'Customer\DLRController@dlrMP')->name('dlr.mp');
    Route::any('dlr/broadbased', 'Customer\DLRController@dlrBasedBroad')->name('dlr.broadbased');
    Route::any('inbound/smsdenver/{gateway?}', 'Customer\DLRController@inboundSmsdenver')->name('inbound.smsdenver');
    Route::any('dlr/smsdenver', 'Customer\DLRController@dlrSmsdenver')->name('dlr.smsdenver');
    Route::any('dlr/topying', 'Customer\DLRController@dlrTopying')->name('dlr.topying');
    Route::any('dlr/smsto', 'Customer\DLRController@dlrSmsTO')->name('dlr.smsto');
    Route::any('inbound/textbelt/{gateway?}', 'Customer\DLRController@inboundTextbelt')->name('inbound.textbelt');
    Route::any('inbound/burstsms/{gateway?}', 'Customer\DLRController@inboundBurstSMS')->name('inbound.burstsms');
    Route::any('inbound/800com/{gateway?}', 'Customer\DLRController@inbound800com')->name('inbound.800com');
    Route::any('inbound/sinch/{gateway?}', 'Customer\DLRController@inboundSinch')->name('inbound.sinch');


    /*Version 3.10.0*/
    Route::any('inbound/notifyre/{gateway?}', 'Customer\DLRController@inboundNotifyre')->name('inbound.notifyre');
    Route::any('inbound/smsgateway/{gateway?}', 'Customer\DLRController@inboundSMSGateway')->name('inbound.smsgateway');
    Route::any('inbound/ejoin/{gateway?}', 'Customer\DLRController@inboundEjoin')->name('inbound.ejoin');
    Route::any('inbound/txtria/{gateway?}', 'Customer\DLRController@inboundTxTRIA')->name('inbound.txtria');

    /*Version 3.11.0*/
    Route::any('inbound/d7networks/{gateway?}', 'Customer\DLRController@inboundD7networks')->name('inbound.d7networks');
    Route::any('inbound/diafaan/{gateway?}', 'Customer\DLRController@inboundDiafaan')->name('inbound.diafaan');

    Route::get('contacts/{contact}/unsubscribe-url', 'Customer\ContactsController@unsubscribeURL')->name('contacts.unsubscribe_url');
    Route::post('contacts/{contact}/unsubscribe-url', 'Customer\ContactsController@postUnsubscribeURL')
        ->middleware('throttle:public-contact-consent')->name('contacts.unsubscribe_url.store');

    Route::any('inbound/webhook/{user}', 'Customer\DLRController@inboundReceiveWebhook')->name('inbound.webhook');


    /*Version 3.12.0*/
    Route::any('dlr/closum', 'Customer\DLRController@dlrClosum')->name('dlr.closum');
    Route::any('inbound/demo/{gateway?}', 'Customer\DLRController@inboundDemo')->name('inbound.demo');


    /*Version 3.13.0*/
    Route::any('inbound/textgrid/{gateway?}', 'Customer\DLRController@inboundTextGrid')->name('inbound.textgrid');
    Route::any('dlr/fortytwo', 'Customer\DLRController@dlrFortyTwo')->name('dlr.fortytwo');
    Route::any('dlr/arkesel', 'Customer\DLRController@dlrArkesel')->name('dlr.arkesel');


    /*Version 3.15*/
    Route::any('inbound/linkmobility/{gateway?}', 'Customer\DLRController@inboundLinkmobility')->name('inbound.linkmobility');
    Route::any('dlr/dotgo', 'Customer\DLRController@dlrDotgo')->name('dlr.dotgo');
    Route::any('inbound/whatsapp/{gateway?}', 'Customer\DLRController@inboundWhatsapp')->name('inbound.whatsapp');
    Route::any('dlr/smsala', 'Customer\DLRController@dlrSMSala')->name('dlr.smsala');

    /*Version 3.16*/

    Route::any('inbound/evolution-api/{gateway?}', 'Customer\DLRController@inboundEvolutionApi')->name('inbound.evolution.api');

    /*
    |--------------------------------------------------------------------------
    | RFC-005 Milestone 3 (Correction Round 1, item 108): Stripe webhook
    |--------------------------------------------------------------------------
    |
    | Unauthenticated, signature-verified — no CSRF (VerifyCsrfToken.php's
    | own $except array, item 102), no session, no authenticated-user
    | assumption. StripePaymentProviderGateway::verifyWebhookSignature()
    | rejects any request before any row is inserted or any mutation occurs.
    |
    */
    Route::post('stripe/webhook/usage-billing', 'StripeWebhookController@handle')->name('webhooks.stripe.usage-billing');

    /*
    |--------------------------------------------------------------------------
    | Privacy Policies & Terms of Use
    |--------------------------------------------------------------------------
    |
    |
    |
    */

    Route::get('terms-of-use', 'PublicController@termsOfUse')->name('terms-of-use');
    Route::get('privacy-policy', 'PublicController@privacyPolicy')->name('privacy-policy');

    /*
     * Platform theme active font (Design System Milestone 2)
     *
     * docs/automation/DESIGN-SYSTEM-M2-CONTRACT.md §9 item 31. Resolves
     * "the active font" via platform_theme_presets WHERE status='active'
     * (§3.7) -- the requested {safeId} is never trusted alone; it must
     * match whatever font the active preset actually references.
     */
    Route::get('theme-font/{safeId}', 'Admin\PlatformThemeFontController@serveActive')->name('theme-font.active');

    /*
     * Agency AI Prospecting runtime pass — dedicated inbound webhook path,
     * entirely separate from the legacy inbound/* -> DLRController
     * pipeline above (never touches Contacts/ChatBox/Reports/
     * LegacyBusinessResolver). The URL identifies an exact
     * AgencyProspectingChannel by opaque uid plus an unguessable
     * application-key-backed HMAC token (AgencyProspectingWebhookToken) —
     * never a bare sequential database ID. See
     * Prospecting\AgencyProspectingWebhookController.
     */
    Route::post('webhooks/prospecting/{channelUid}/{token}/twilio', 'Prospecting\AgencyProspectingWebhookController@twilio')->name('prospecting.webhooks.twilio');
    Route::post('webhooks/prospecting/{channelUid}/{token}/telnyx', 'Prospecting\AgencyProspectingWebhookController@telnyx')->name('prospecting.webhooks.telnyx');

    // An agency's OWN Telnyx account feeding its Conversations/Outreach/Automations
    // (not the AI Prospecting engine above). Throttled like the managed route: public
    // until the agency's Ed25519 signature is verified.
    Route::post('webhooks/agency-telnyx/{channelUid}/{token}', 'Prospecting\AgencyByoTelnyxWebhookController@handle')
        ->middleware('throttle:600,1')
        ->name('prospecting.webhooks.agency_telnyx');

    /*
     * Implementation Contract 15 §11/§12.F — inbound Google/Outlook calendar
     * push notification ingestion. Same URL-embedded-HMAC-token precedent as
     * the Agency Prospecting webhooks immediately above: the connection uid
     * plus ExternalCalendarWebhookToken identify and authenticate the
     * connection, verified before any parsing or database read. A verified
     * webhook is a TRIGGER, never a payload — see
     * Calendar\ExternalCalendarWebhookController.
     */
    Route::post('webhooks/calendar/{connectionUid}/{token}/google', 'Calendar\ExternalCalendarWebhookController@google')
        ->middleware('throttle:600,1')
        ->name('public.calendar.webhooks.google');
    Route::post('webhooks/calendar/{connectionUid}/{token}/outlook', 'Calendar\ExternalCalendarWebhookController@outlook')
        ->middleware('throttle:600,1')
        ->name('public.calendar.webhooks.outlook');

    /*
     * Website Generation + Hosting Slice A (contract §3.3/§31.2). The
     * ONLY public identifier is Website.public_id — a dedicated,
     * independently generated UUID, never Business.uid (contract §3.1
     * found Business.uid unsafe: it is generated via uniqid(), not a
     * real UUID, despite its column type). {website:public_id} binds
     * Laravel's implicit route-model-binding to that column specifically
     * (never the model's default uid route key); whereUuid() additionally
     * constrains the route parameter itself before any query runs. The
     * sitemap route is deliberately extensionless — the root .htaccess
     * rewrites any *.xml request straight to a public/ static-file
     * lookup before Laravel's router ever runs (contract §21).
     *
     * Each route's own ->missing() callback fires when implicit
     * {website} route-model binding fails to resolve a row, letting it
     * abort(404) directly instead of letting the unresolved
     * ModelNotFoundException reach the global exception Handler (which
     * maps that exception to a 500 response outside the local
     * environment, per its own pre-existing, unmodified behavior —
     * mirroring routes/admin.php's identical {business} precedent).
     */
    /*
     * The platform host's robots.txt (everything allowed). A route, not a static file, so the web server
     * can never serve a file ahead of a customer domain's own, Sitemap-carrying robots.txt
     * (ResolveCustomDomainWebsite). Byte for byte what public/robots.txt used to say.
     */
    Route::get('robots.txt', 'Public\RobotsController@show')->name('public.robots');

    // Native website analytics (Agency landing pages + Growth websites): the one anonymous collection endpoint. CSRF-exempt
    // (see VerifyCsrfToken) because it is called from a customer's own domain; it trusts nothing but an opaque property key.
    Route::post('analytics/collect', 'Public\WebsiteAnalyticsCollectController@collect')
        ->middleware('throttle:analytics-collect')->name('public.analytics.collect');
    // The opaque, single-use, destination-scoped visit handoff to /book-demo from a photo booth domain (AnalyticsHandoff).
    Route::post('analytics/handoff', 'Public\WebsiteAnalyticsHandoffController@issue')
        ->middleware('throttle:analytics-handoff')->name('public.analytics.handoff.issue');
    Route::post('analytics/handoff/redeem', 'Public\WebsiteAnalyticsHandoffController@redeem')
        ->middleware('throttle:analytics-handoff')->name('public.analytics.handoff.redeem');

    // A generated site that has no real domain yet, by its short numeric code: /preview48213, /preview48213/gallery (see WebsitePreviewController).
    Route::get('preview{code}', 'Public\WebsitePreviewController@show')->where('code', '[0-9]{5,12}')->middleware('throttle:120,1')->name('public.website.preview');
    Route::get('preview{code}/{slug}', 'Public\WebsitePreviewController@show')->where('code', '[0-9]{5,12}')->where('slug', '[A-Za-z0-9._~-]+')->middleware('throttle:120,1')->name('public.website.preview.page');

    Route::prefix('sites')->group(function () {
        Route::get('{website:public_id}', 'Public\WebsiteController@home')->whereUuid('website')->middleware('attribution.capture')->name('public.website.home')
            ->missing(fn () => abort(404));
        Route::get('{website:public_id}/sitemap', 'Public\WebsiteController@sitemap')->whereUuid('website')->name('public.website.sitemap')
            ->missing(fn () => abort(404));
        // SEO Content Engine V1 — declared BEFORE the {slug} page route so /blog is never read as a page slug.
        Route::get('{website:public_id}/blog', 'Public\WebsiteBlogController@index')->whereUuid('website')->middleware('attribution.capture')->name('public.website.blog.index')
            ->missing(fn () => abort(404));
        Route::get('{website:public_id}/blog/{slug}', 'Public\WebsiteBlogController@show')->whereUuid('website')->middleware('attribution.capture')->name('public.website.blog.show')
            ->missing(fn () => abort(404));
        Route::get('{website:public_id}/{slug}', 'Public\WebsiteController@page')->whereUuid('website')->middleware('attribution.capture')->name('public.website.page')
            ->missing(fn () => abort(404));

        // Forms slice — the one public mutation. 10/minute matches the
        // existing public booking and document-sign mutation limits.
        // {pageUid} names the exact page the visitor was actually on — the
        // same form can appear on more than one page, so the form_uid
        // alone cannot identify which one a given submission came from.
        Route::post('{website:public_id}/forms/{formUid}/{pageUid}', 'Public\WebsiteFormController@submit')->whereUuid('website')
            ->middleware('throttle:10,1')->name('public.website.form.submit')
            ->missing(fn () => abort(404));
    });
