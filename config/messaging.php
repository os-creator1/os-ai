<?php

/*
|--------------------------------------------------------------------------
| Managed messaging (Customer Experience Slice 3 §4.4)
|--------------------------------------------------------------------------
|
| Non-secret behavioural configuration only. Every credential lives in
| config/services.php (and therefore in the environment), never here and
| never in a per-Business database row.
|
| managed_messaging_enabled is a platform-wide kill switch, deliberately
| independent of whether credentials happen to be present: real credentials
| existing in an environment are by themselves insufficient to activate
| production traffic. It defaults to false in every environment, including
| testing, so a test that wants to exercise the real adapter must turn it on
| visibly in that test.
|
*/

return [
    'managed_messaging_enabled' => env('MANAGED_MESSAGING_ENABLED', false),

    /*
    | PR #295 Correction Round 1, item 5 — a SEPARATE, default-OFF
    | production gate for live number purchase and carrier-registration
    | submission specifically. An installation can have
    | managed_messaging_enabled=true (ordinary managed SMS sending) without
    | wanting live provisioning to be reachable at all; normal managed
    | sending never checks this key. Both this gate AND
    | managed_messaging_enabled AND a provider key are required before any
    | real (non-fake) provisioning adapter can be constructed — see
    | ProvisioningAvailability::isConfigured() and
    | TelnyxProvisioningAdapter's own constructor.
    */
    'managed_messaging_provisioning_enabled' => env('MANAGED_MESSAGING_PROVISIONING_ENABLED', false),

    /*
    | Mixed ("Both") 10DLC campaigns. Telnyx's OpenAPI confirms the
    | `subUsecases` field and a per-use-case min/max, but which sub-use-cases
    | a brand may declare is answered per brand at runtime, and carrier
    | acceptance cannot be confirmed without a live submission. Off until
    | that has been verified; the other use cases are unaffected.
    */
    'ten_dlc_mixed_enabled' => env('MESSAGING_10DLC_MIXED_ENABLED', false),

    /*
    | Owner-approved fee schedule, in micro-units of the billing currency
    | (1,000,000 = 1.00), applied by `php artisan messaging:sync-provisioning-rates`
    | (idempotent). Nothing is invented: a fee with any value unset stays
    | unconfigured, customers see "pricing not set up", and nothing can be
    | charged for it. Toll-free verification is $0 and has no entry.
    |
    | PASS-THROUGH fees (zero markup): the carrier's real price is read at the
    | time — per number from Telnyx's search quote — and the rate here is only
    | the owner's MULTIPLIER on it. 1000000 = exactly the carrier cost (0%
    | markup); 1100000 would be +10%. Never put a dollar amount in these.
    |
    |   number_purchase          multiplier on (upfront cost + FIRST month's rental) at order
    |   number_rental_renewal    multiplier on each number's own monthly cost, from month two
    |   sms_outbound, sms_inbound, mms_outbound, mms_inbound_local, mms_inbound_toll_free
    |                            owner-approved RETAIL BASE per billable part. Outbound is held and
    |                            charged when the carrier accepts the message, then RECONCILED to
    |                            Telnyx's final record (messaging:reconcile-costs); inbound is billed
    |                            by that reconciliation.
    |   carrier_surcharge        multiplier on Telnyx's ACTUAL carrier surcharge; must be exactly
    |                            1000000 (surcharge at cost), also carries settlement debits
    |   carrier_pass_through     multiplier on an explicitly billed carrier charge (e.g. a
    |                            campaign review) — see messaging:charge-carrier-fee
    |
    | FIXED fees (carrier's published at-cost amounts; verify on invoices):
    |
    |   ten_dlc_brand_registration     carrier brand fee, charged when the brand is created
    |   ten_dlc_registration           first three campaign months (the carrier bills them
    |                                  upfront) for standard campaign types
    |   ten_dlc_campaign_renewal       monthly campaign cost after those three months
    |   ten_dlc_low_volume_registration / ten_dlc_low_volume_campaign_renewal
    |                                  the same two for the separate Low Volume Mixed type
    |
    | A paid purchase/registration is refused unless its recurring price is
    | configured too, so no ongoing carrier cost is ever left unbilled.
    */
    'rates' => [
        'currency' => env('MESSAGING_RATE_CURRENCY', 'USD'),
        'actor_user_id' => env('MESSAGING_RATE_ACTOR_USER_ID'),
        'approved_by' => env('MESSAGING_RATE_APPROVED_BY'),
        'number_purchase' => ['retail_micro' => env('MESSAGING_NUMBER_PURCHASE_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_NUMBER_PURCHASE_COST_MICRO'), 'unit' => 'per 1.00 of carrier cost'],
        // Owner-approved US retail base per BILLABLE PART (USD), before Telnyx's actual carrier surcharge.
        // cost_micro is informational (Telnyx's real per-message cost is reconciled from the message record).
        'sms_outbound' => ['retail_micro' => env('MESSAGING_SMS_OUTBOUND_RETAIL_MICRO', 7470), 'cost_micro' => env('MESSAGING_SMS_OUTBOUND_COST_MICRO', 0), 'unit' => 'per outbound SMS segment'],
        'sms_inbound' => ['retail_micro' => env('MESSAGING_SMS_INBOUND_RETAIL_MICRO', 7470), 'cost_micro' => env('MESSAGING_SMS_INBOUND_COST_MICRO', 0), 'unit' => 'per inbound SMS segment'],
        'mms_outbound' => ['retail_micro' => env('MESSAGING_MMS_OUTBOUND_RETAIL_MICRO', 22000), 'cost_micro' => env('MESSAGING_MMS_OUTBOUND_COST_MICRO', 0), 'unit' => 'per outbound MMS'],
        'mms_inbound_local' => ['retail_micro' => env('MESSAGING_MMS_INBOUND_LOCAL_RETAIL_MICRO', 16500), 'cost_micro' => env('MESSAGING_MMS_INBOUND_LOCAL_COST_MICRO', 0), 'unit' => 'per inbound MMS (local number)'],
        'mms_inbound_toll_free' => ['retail_micro' => env('MESSAGING_MMS_INBOUND_TOLL_FREE_RETAIL_MICRO', 20000), 'cost_micro' => env('MESSAGING_MMS_INBOUND_TOLL_FREE_COST_MICRO', 0), 'unit' => 'per inbound MMS (toll-free number)'],
        'carrier_surcharge' => ['retail_micro' => env('MESSAGING_CARRIER_SURCHARGE_RETAIL_MICRO', 1000000), 'cost_micro' => env('MESSAGING_CARRIER_SURCHARGE_COST_MICRO', 1000000), 'unit' => 'per 1.00 of Telnyx carrier surcharge'],
        'carrier_pass_through' => ['retail_micro' => env('MESSAGING_CARRIER_PASS_THROUGH_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_CARRIER_PASS_THROUGH_COST_MICRO'), 'unit' => 'per 1.00 of carrier cost'],
        'number_rental_renewal' => ['retail_micro' => env('MESSAGING_NUMBER_RENTAL_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_NUMBER_RENTAL_COST_MICRO'), 'unit' => 'per 1.00 of carrier cost'],
        'ten_dlc_registration' => ['retail_micro' => env('MESSAGING_10DLC_REGISTRATION_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_10DLC_REGISTRATION_COST_MICRO'), 'unit' => 'per registration'],
        'ten_dlc_brand_registration' => ['retail_micro' => env('MESSAGING_10DLC_BRAND_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_10DLC_BRAND_COST_MICRO'), 'unit' => 'per brand'],
        'ten_dlc_low_volume_registration' => ['retail_micro' => env('MESSAGING_10DLC_LOW_VOLUME_REGISTRATION_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_10DLC_LOW_VOLUME_REGISTRATION_COST_MICRO'), 'unit' => 'per registration'],
        'ten_dlc_low_volume_campaign_renewal' => ['retail_micro' => env('MESSAGING_10DLC_LOW_VOLUME_CAMPAIGN_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_10DLC_LOW_VOLUME_CAMPAIGN_COST_MICRO'), 'unit' => 'per month'],
        'ten_dlc_campaign_renewal' => ['retail_micro' => env('MESSAGING_10DLC_CAMPAIGN_RETAIL_MICRO'), 'cost_micro' => env('MESSAGING_10DLC_CAMPAIGN_COST_MICRO'), 'unit' => 'per month'],
    ],

    /**
     * Per-part carrier-surcharge ESTIMATE (micro-USD) held with an outbound message so the wallet is
     * known to cover it. Headroom only: the charge is corrected to Telnyx's actual surcharge afterwards.
     */
    'estimated_carrier_surcharge_micro' => (int) env('MESSAGING_ESTIMATED_CARRIER_SURCHARGE_MICRO', 5000),

    /**
     * Automatic reconciliation (scheduled): the platform administrator recorded as the actor on credits, the largest
     * single settlement it may apply on its own (larger variances become a visible incident), and the bound on retries.
     */
    'reconciliation' => [
        'actor_user_id' => env('MESSAGING_RECONCILIATION_ACTOR_USER_ID'),
        'max_auto_adjustment_micro' => (int) env('MESSAGING_RECONCILIATION_MAX_AUTO_ADJUSTMENT_MICRO', 1_000_000),
        'max_attempts' => (int) env('MESSAGING_RECONCILIATION_MAX_ATTEMPTS', 12),
        'retry_minutes' => (int) env('MESSAGING_RECONCILIATION_RETRY_MINUTES', 120),
    ],

    /**
     * Fail closed for paid messaging: while the managed switches are on, a managed SMS/MMS is REFUSED (before any
     * carrier contact) unless its retail meter and the carrier-surcharge meter are metered and priced. Only set this
     * to false for tests/local development, never in production - otherwise an unpriced meter sends for free.
     */
    'require_paid_billing' => (bool) env('MESSAGING_REQUIRE_PAID_BILLING', true),

    /** Largest single upfront or monthly number price (micro-USD) that will be sold; dearer special numbers are never offered. */
    'number_price_ceiling_micro' => (int) env('MESSAGING_NUMBER_PRICE_CEILING_MICRO', 25_000_000),

    /**
     * Telnyx's published pricing says "an additional charge of $0.10 per month applies to add SMS and
     * MMS capabilities to a number" on top of the listed number price, and cost_information is the
     * number's listed price; so the add-on is charged as part of the monthly price (ONE combined
     * monthly amount per number — never as a second line). The pilot invoice must confirm it: if
     * Telnyx's cost_information already includes it, set this to 0 so it is never charged twice.
     * Snapshotted on each number at purchase (sms_addon_monthly_cost_micro).
     */
    'number_sms_addon_monthly_cost_micro' => (int) env('MESSAGING_NUMBER_SMS_ADDON_MONTHLY_COST_MICRO', 100000),

    // Disclosure-only: the possible one-time carrier campaign review fee shown
    // before a customer submits. It is never charged at submit time; if the
    // carrier bills it, it is charged explicitly via messaging:charge-carrier-fee.
    'ten_dlc_review_fee_micro' => (int) env('MESSAGING_10DLC_REVIEW_FEE_DISCLOSURE_MICRO', 15000000),

    /** Months of campaign fees Telnyx bills upfront at registration (covered by the registration price). */
    // Telnyx qualification error codes (errors[0].code) CONFIRMED to mean the brand is
    // not eligible for the campaign type. Empty until confirmed from provider documentation:
    // every other refusal is treated as an uncertain, retryable submission issue.
    'qualification_ineligible_codes' => array_filter(explode(',', (string) env('MESSAGING_QUALIFICATION_INELIGIBLE_CODES', ''))),

    // Hours a brand may stay unverified before the customer is shown "Needs attention" (polling continues).
    'brand_verification_attention_hours' => (int) env('MESSAGING_BRAND_VERIFICATION_ATTENTION_HOURS', 72),

    'ten_dlc_prepaid_months' => (int) env('MESSAGING_10DLC_PREPAID_MONTHS', 3),

    /*
    | PILOT RESTRICTION. Real provisioning (searching/buying numbers, registering
    | a campaign, submitting toll-free verification) is only open to the
    | Businesses listed here — never to every customer by default. Set
    | MESSAGING_PILOT_BUSINESS_IDS to a comma-separated list of Business ids
    | (e.g. "42"). Only after the pilot is signed off, MESSAGING_PROVISIONING_OPEN_TO_ALL=true
    | opens it to everyone. This sits on top of the existing master switches
    | (managed_messaging_enabled, managed_messaging_provisioning_enabled).
    */
    'provisioning_open_to_all' => (bool) env('MESSAGING_PROVISIONING_OPEN_TO_ALL', false),
    'provisioning_pilot_business_ids' => env('MESSAGING_PILOT_BUSINESS_IDS', ''),

    /*
    | Telnyx toll-free `isvReseller`: the name of the ISV/reseller, sent ONLY when the
    | platform's Telnyx account really is an ISV account submitting for a separate end
    | business. Null (the default) omits the field; it is never guessed or hardcoded.
    */
    'toll_free_isv_reseller' => env('MESSAGING_TOLL_FREE_ISV_RESELLER') ?: null,

    /*
    | Set MESSAGING_TOLL_FREE_ISV_RESELLER_REQUIRED=true when the platform's Telnyx account
    | is an ISV/reseller account (its account domain differs from the client businesses'
    | websites/emails, which makes Telnyx hold requests at "Waiting For Customer" until an
    | `isvReseller` name is supplied). With it on, a toll-free submission is refused before
    | any provider request unless MESSAGING_TOLL_FREE_ISV_RESELLER holds the operating
    | company's legal name. Default false: a direct account omits the field.
    */
    'toll_free_isv_reseller_required' => (bool) env('MESSAGING_TOLL_FREE_ISV_RESELLER_REQUIRED', false),

    'default_provider' => 'telnyx',

    'webhook_rejection_retention_days' => env('MESSAGING_WEBHOOK_REJECTION_RETENTION_DAYS', 30),

    /*
    | Phone Numbers + A2P lane — messaging contract §13.2/§28.2. The grace
    | period is deliberately non-zero and never automatic-release: it only
    | bounds how long a Suspended number may sit before an explicit,
    | audited release DECISION becomes eligible
    | (NumberLifecycleManager::recordReleaseDecision() still refuses before
    | this elapses; nothing releases a number on its own, and even that
    | decision never itself claims the carrier has released it). The
    | advance-warning window is how far ahead of next_renewal_at this
    | platform alerts a Business whose projected balance looks insufficient
    | — a look-ahead notice, not the renewal attempt itself.
    |
    | number_release_minimum_notice_days is separate from the grace period:
    | it is how long the release notice must have been CONFIRMED DELIVERED
    | (never merely dispatched) before a release decision may be recorded,
    | so the customer has a genuinely meaningful opportunity to act — e.g.
    | to port the number out — after actually being notified, not merely
    | after this platform attempted to notify them.
    */
    'number_renewal_grace_days' => env('MESSAGING_NUMBER_RENEWAL_GRACE_DAYS', 14),

    'number_renewal_advance_warning_days' => env('MESSAGING_NUMBER_RENEWAL_ADVANCE_WARNING_DAYS', 7),

    'number_release_minimum_notice_days' => env('MESSAGING_NUMBER_RELEASE_MINIMUM_NOTICE_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | One-time Telnyx order recovery target
    |--------------------------------------------------------------------------
    |
    | Read ONLY by `messaging:recover-telnyx-order`. Deliberately a fixed,
    | source-controlled record (no env()): the command reconciles exactly this
    | already-purchased number and refuses anything else.
    */
    'telnyx_order_recovery' => [
        'business_id' => 3,
        'incident_id' => 3,
        'order_id' => '022c5e59-2fcf-46ce-a4cc-53ad70739348',
        'phone_number' => '+18446980765',
        'phone_resource_id' => '3081436796672803842',
        'messaging_profile_id' => '4001a187-e7fc-4c18-a518-7d1897b41d7e',
        'reservation_id' => 21,
        'reservation_amount_micro' => 2_100_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Telnyx Call Control — admin-only outbound TEST call (voice:test-call)
    |--------------------------------------------------------------------------
    |
    | Off by default. A test call is placed only when ALL of: this switch is on,
    | services.telnyx.mode is "live", a Voice Connection id is configured, and
    | the destination is an exact member of the allowlist. No customer-facing
    | calling, dialer, inbound handling or wallet voice billing exists yet.
    | Keys only — no phone number or credential is stored in this file.
    */
    'voice' => [
        'test_call_enabled' => env('VOICE_TEST_CALLS_ENABLED', false),
        // Telnyx Call Control Application (Voice Connection) id the number must be assigned to.
        'connection_id' => env('TELNYX_VOICE_CONNECTION_ID'),
        // Comma-separated E.164 numbers; exact match only (no prefixes, no wildcards).
        'test_call_allowlist' => env('VOICE_TEST_CALL_ALLOWLIST', ''),
        // Optional override; defaults to route('webhooks.telnyx_voice').
        'webhook_url' => env('TELNYX_VOICE_WEBHOOK_URL'),
        // Customer (workspace-user) outbound calls to CRM contacts. Off until explicitly enabled; server-enforced bounds.
        // Call Control dial only: it rings the contact but carries NO browser audio (that needs a WebRTC leg).
        'customer_calls' => [
            'enabled' => env('VOICE_CUSTOMER_CALLS_ENABLED', false),
            // How long the CONTACT's phone rings for an unanswered outgoing call (Telnyx timeout_secs, 5-600).
            'ring_timeout_secs' => (int) env('VOICE_CUSTOMER_CALL_RING_SECS', 45),
            'max_duration_secs' => (int) env('VOICE_CUSTOMER_CALL_MAX_SECS', 600),
            'max_concurrent_per_business' => (int) env('VOICE_CUSTOMER_CALL_MAX_CONCURRENT', 2),
            'max_per_hour_per_business' => (int) env('VOICE_CUSTOMER_CALL_MAX_PER_HOUR', 30),
        ],
        // Browser (WebRTC) calling for workspace users. Two bridged Call Control legs: the agent's browser (a Telnyx
        // telephony credential on a credential connection with NO outbound profile, so a browser can never dial out
        // by itself) and the contact. Off until explicitly enabled; needs customer_calls too.
        'browser' => [
            'enabled' => env('VOICE_BROWSER_CALLS_ENABLED', false),
            // The Telnyx Credential Connection (WebRTC) that telephony credentials are created on.
            'credential_connection_id' => env('TELNYX_WEBRTC_CONNECTION_ID'),
            'sip_domain' => 'sip.telnyx.com',
            // The phone's own audio leg (staff-first). It includes waking the app, the push and the WebRTC sign-in, so it is not shorter than the contact's.
            'agent_ring_timeout_secs' => (int) env('VOICE_AGENT_RING_SECS', 45),
            'credential_ttl_days' => 30,
        ],
        // Inbound calls: ring workspace users' browsers and/or forward to one verified personal phone. Available to every
        // Business when the platform is operational. `enabled` is the ONE global emergency switch (on by default; set
        // VOICE_INBOUND_CALLS_ENABLED=false to stop inbound calling everywhere). There is no per-Business approval.
        // Every limit below is enforced server-side.
        'inbound' => [
            'enabled' => env('VOICE_INBOUND_CALLS_ENABLED', true),
            'max_concurrent_per_business' => (int) env('VOICE_INBOUND_MAX_CONCURRENT', 2),
            'max_per_hour_per_business' => (int) env('VOICE_INBOUND_MAX_PER_HOUR', 40),
            'max_duration_secs' => (int) env('VOICE_INBOUND_MAX_SECS', 900),
            // Forwarding places a SECOND paid leg: separately capped per Business per day (seconds of forwarded talk time
            // and number of forwarded attempts).
            'max_forward_secs_per_day' => (int) env('VOICE_INBOUND_MAX_FORWARD_SECS_PER_DAY', 3600),
            'max_forward_attempts_per_day' => (int) env('VOICE_INBOUND_MAX_FORWARD_ATTEMPTS_PER_DAY', 40),
            'forward_ring_secs' => (int) env('VOICE_FORWARD_RING_SECS', 45),
            // After a phone claims a ringing call it has this long to bring its audio up; then the call ends as an 'answer_timeout' and both legs are released.
            // After the answered leg's audio is up, Telnyx must confirm the bridge (call.bridged) within this long, or the call is ended as a 'bridge_timeout'.
            'bridge_confirm_secs' => (int) env('VOICE_BRIDGE_CONFIRM_SECS', 15),
            'answer_connect_secs' => (int) env('VOICE_ANSWER_CONNECT_SECS', 25),
            'browser_ring_secs_min' => 10,
            'browser_ring_secs_max' => 45,
            'browser_ring_secs_default' => (int) env('VOICE_INBOUND_RING_SECS_DEFAULT', 45),
            'max_browser_fanout' => 5,
            // A browser is "available" while its page has checked in this recently.
            'presence_ttl_secs' => 75,
            // Calls that outlive their bound are closed by voice:expire-inbound-calls (backstop for lost webhooks).
            'stale_after_secs' => 150,
            // Toll-fraud guard for forwarding destinations: only these country calling codes, and never these prefixes.
            'forward_allowed_country_codes' => array_values(array_filter(explode(',', (string) env('VOICE_INBOUND_FORWARD_COUNTRY_CODES', '1')))),
            'forward_denied_prefixes' => [
                // NANP toll-free, premium-rate and the Caribbean/Pacific area codes used in toll-fraud schemes.
                '1800', '1833', '1844', '1855', '1866', '1877', '1888', '1900', '1976', '1500', '1521', '1522', '1523', '1524', '1525', '1526', '1527', '1528', '1529', '1533', '1544', '1566', '1577', '1588',
                '1242', '1246', '1264', '1268', '1284', '1340', '1345', '1441', '1473', '1649', '1658', '1664', '1670', '1671', '1684', '1721', '1758', '1767', '1784', '1787', '1809', '1829', '1849', '1868', '1869', '1876', '1939',
            ],
            'verify_max_per_day_per_business' => 5,
            'verify_max_per_day_per_destination' => 3,
            'verify_max_attempts' => 5,
            'verify_ttl_minutes' => 10,
        ],
        // Automatic recovery of failed/unconfirmed local-number voice assignments (voice:retry-number-assignments).
        // Attempts include the first one made at purchase; backoff doubles from the base, capped.
        'assignment_retry' => [
            'max_attempts' => (int) env('VOICE_ASSIGNMENT_MAX_ATTEMPTS', 6),
            'base_backoff_minutes' => (int) env('VOICE_ASSIGNMENT_BACKOFF_MINUTES', 5),
            'max_backoff_minutes' => 360,
            // An attempt claimed by one worker is not handed to another for this long (crash recovery).
            'lease_minutes' => 15,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic reconciliation of unconfirmed number orders
    |--------------------------------------------------------------------------
    |
    | `messaging:reconcile-pending-orders` (scheduled) re-verifies LOCAL number orders whose carrier outcome was unknown
    | ("order accepted but still pending") by running the same fail-closed checks as messaging:recover-pending-number
    | and, only when every one passes, finishing the setup. It never buys, charges or refunds. OFF unless enabled:
    | run it with --dry-run first.
    */
    'order_reconciliation' => [
        // ON: every future unconfirmed local purchase completes itself. Hold it off with MESSAGING_AUTO_RECONCILE_ORDERS=false.
        'enabled' => env('MESSAGING_AUTO_RECONCILE_ORDERS', true),
        'max_attempts' => (int) env('MESSAGING_RECONCILE_MAX_ATTEMPTS', 12),
        'base_backoff_minutes' => 2,
        'max_backoff_minutes' => 30,
        // A case that is still unresolved after this long is escalated to an operator (and the customer is told so).
        'escalate_after_hours' => (int) env('MESSAGING_RECONCILE_ESCALATE_HOURS', 6),
        // An attempt claimed by one run is not handed to another for this long (crash recovery).
        'lease_minutes' => 10,
        // A purchase the carrier has DEFINITIVELY failed (seen on two attempts, no number at the carrier, exactly one
        // committed charge) is credited back to the Business's wallet once, idempotently, by the platform administrator
        // named in messaging.reconciliation.actor_user_id. Without that actor, or above the cap, it is escalated instead.
        'auto_refund_failed_orders' => env('MESSAGING_AUTO_REFUND_FAILED_ORDERS', true),
        'max_auto_refund_micro' => (int) env('MESSAGING_MAX_AUTO_REFUND_MICRO', 25_000_000),
    ],
];
