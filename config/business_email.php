<?php

/*
|--------------------------------------------------------------------------
| Business Email foundation — connected-mailbox OAuth + send limits
|--------------------------------------------------------------------------
|
| Credentials for the Business-scoped connected email account (Google /
| Gmail / Workspace and Microsoft / Outlook / 365). Deliberately its OWN
| config file and env prefix, separate from `calendar_external` (per-User
| Calendar grant), `google_business_profile` (Business Profile grant) and
| `google` (Socialite sign-in): a different consent, different scopes, a
| different token record. A Calendar or Business Profile grant is never
| reused as permission to send mail.
|
| Every value is validated at the point of use (BusinessEmailOAuthConfig)
| and never trusted as a raw env string.
|
*/

return [

    'google' => [
        'client_id' => env('BUSINESS_EMAIL_GOOGLE_CLIENT_ID'),
        'client_secret' => env('BUSINESS_EMAIL_GOOGLE_CLIENT_SECRET'),
        'redirect' => env('BUSINESS_EMAIL_GOOGLE_REDIRECT'),
        // Identify the mailbox, send, and read incoming mail. gmail.readonly
        // is a Google RESTRICTED scope: public production use requires Google
        // OAuth app verification (and a security assessment). Until then only
        // test users on the OAuth consent screen can grant it. Mailboxes
        // connected before this scope existed keep sending and are asked to
        // reauthorize before inbound sync starts.
        'scopes' => [
            'openid',
            'email',
            'https://www.googleapis.com/auth/gmail.send',
            'https://www.googleapis.com/auth/gmail.readonly',
        ],
    ],

    'microsoft' => [
        'client_id' => env('BUSINESS_EMAIL_MICROSOFT_CLIENT_ID'),
        'client_secret' => env('BUSINESS_EMAIL_MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('BUSINESS_EMAIL_MICROSOFT_REDIRECT'),
        'tenant' => env('BUSINESS_EMAIL_MICROSOFT_TENANT', 'common'),
        // Identify the mailbox (User.Read), send (Mail.Send) and read incoming
        // mail (Mail.Read, delegated: only the signed-in user's own mailbox).
        // Connections made before Mail.Read existed keep sending and are asked
        // to reauthorize before inbound sync starts.
        'scopes' => ['offline_access', 'User.Read', 'Mail.Send', 'Mail.Read'],
    ],

    // "Other email": any standard IMAP/SMTP mailbox. TLS and certificate
    // verification are mandatory; only these ports are accepted.
    'imap' => [
        'imap_ports' => [993, 143],
        'smtp_ports' => [465, 587],
        'connect_timeout_seconds' => 8,
        'io_timeout_seconds' => 20,
    ],

    // Outbound SMTP for "Other email" goes through a shared HTTPS gateway when
    // the app host cannot reach customers' SMTP servers itself (DigitalOcean
    // blocks 25/465/587). `url` set => gateway mode; `serve` true => THIS
    // deployment is the gateway (stateless, no mailbox data). See
    // docs/business-email-smtp-gateway.md.
    'smtp_gateway' => [
        'url' => env('BUSINESS_EMAIL_SMTP_GATEWAY_URL'),
        'secret' => env('BUSINESS_EMAIL_SMTP_GATEWAY_SECRET'),
        // Accepted during key rotation only.
        'previous_secret' => env('BUSINESS_EMAIL_SMTP_GATEWAY_PREVIOUS_SECRET'),
        'serve' => (bool) env('BUSINESS_EMAIL_SMTP_GATEWAY_SERVE', false),
        'client_timeout_seconds' => 45,
        'clock_skew_seconds' => 60,
        'max_request_bytes' => 131072,
        'send_per_mailbox_per_hour' => 120,
        'test_per_mailbox_per_hour' => 20,
        'send_global_per_hour' => 2000,
    ],

    'oauth' => [
        // Pending-connection nonce TTL, clamped to [60, 3600] by the signer.
        'state_ttl_seconds' => env('BUSINESS_EMAIL_STATE_TTL_SECONDS', 600),
    ],

    'http' => [
        'connect_timeout_seconds' => env('BUSINESS_EMAIL_CONNECT_TIMEOUT', 5),
        'request_timeout_seconds' => env('BUSINESS_EMAIL_REQUEST_TIMEOUT', 20),
    ],

    'inbound' => [
        // Bounded first sync: only recent inbox mail, never full history.
        'initial_days' => 7,
        'initial_max_messages' => 50,
        // Messages fetched per sync run; more is picked up by the next run.
        'max_messages_per_run' => 50,
        'sync_every_minutes' => 5,
        'max_body_length' => 20000,
        // Hard storage bound (bytes) for one stored body; body_text is a TEXT column.
        'max_body_bytes' => 60000,
    ],

    'send' => [
        // Message content bounds (plain text only in this slice).
        'max_subject_length' => 200,
        'max_body_length' => 20000,

        // A bounded retry budget per logical send (operation key). A
        // retryable provider failure (rate limited / temporary) may be
        // re-attempted by calling the sender again with the SAME operation
        // key, but never before next_attempt_at and never beyond this many
        // attempts. There is no automatic infinite retry anywhere.
        'max_attempts' => 3,
        'backoff_seconds' => [60, 300],

        // A `sending` row older than this is presumed to have crashed
        // mid-call. Because the provider may or may not have accepted the
        // message, it is NEVER re-sent: it becomes `unconfirmed`.
        'claim_lease_seconds' => 300,

        // Abuse bounds, counted over the last hour from the message
        // ledger itself. They stop one bad workflow (or one impatient
        // user) from turning into thousands of emails.
        'per_business_per_hour' => 200,
        'per_contact_per_hour' => 5,

        // Newsletters are bulk by nature: their own hourly bound, counted separately.
        'newsletter_per_business_per_hour' => 5000,

        // A newsletter queue job stops taking new recipients after this long, leaving room to queue the next batch.
        'newsletter_batch_seconds' => 60,
    ],

];
