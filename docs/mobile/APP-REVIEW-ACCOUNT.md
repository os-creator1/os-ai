# App-store reviewer account

Google Play and the App Store review the **store build** of the mobile app, and the store build talks to production
(`https://getmotiongrove.com`, see `mobile/eas.json`). Reviewers need a login there. This command creates one:
a fictional **BrightFrame Photo Booths** business, the same made-up company as the staging sales demo
(`docs/automation/BRIGHTFRAME-DEMO-ACCOUNT.md`), with only what the app shows.

```
php artisan demo:provision-play-reviewer
```

## What it creates

- A login, `app-review@brightframe-photobooths.example` by default (`--login-email` to change). **Two-factor is off**,
  because a reviewer cannot receive the emailed code. A re-run switches it off again if someone turned it on.
- Its own Workspace, `BrightFrame Photo Booths (App Review Demo)`, with one active Business, a complimentary Growth plan
  (no subscription, card or Stripe object), 24 fictional contacts (`@example.com`, `+1 704 555-01xx`) and 10 text
  conversations with history.
- Nothing else: no website, CRM pipeline, calendar, forms, automations, payments, SEO or ads.

## Why it is safe on production

- **It can't send anything.** The Business has no messaging number, sender, email account, provider token or Stripe
  charge path, and `DemoSafetyAudit` proves that from the database after every run. A reply from the app is refused with
  *"Mobile replies require a connected managed or BYO messaging sender"*, so nothing is stored or sent.
- **It contacts no outside service.** Queue, mail and notifications are faked for the command's own process, and any
  outbound HTTP call fails.
- **It only adds.** It never edits or deletes rows it didn't create, never touches another Business, and refuses an
  email that belongs to an existing user it doesn't own (so a real customer's password can't be reset).
- **Small footprint.** The conversation history is also written to `reports`, the message log, as delivered or received
  rows for this Business only (as the sales demo does), so it appears in platform-wide message counts.

## Guard (`PlayReviewerProvisioningGuard`)

All of these must hold:

1. `PLAY_REVIEWER_PROVISIONING_ENABLED=true` is set on the command line itself. A value in `.env` does not count once
   config is cached, and the sales-demo switch `DEMO_PROVISIONING_ENABLED` does not count either.
2. The site's `APP_URL` host is on the allow-list. The default is `getmotiongrove.com`; to change it, set
   `PLAY_REVIEWER_ALLOWED_HOSTS` on the command line.
3. `--confirm-host` equals that host exactly.
4. `--confirm-database` equals the connected database name exactly.

## Running it (Forge → site → Commands, or the server terminal)

1. **Look first.** This is read-only:
   ```
   cd /home/forge/getmotiongrove.com/current && php8.3 artisan demo:provision-play-reviewer --inspect
   ```
   Check that `app_host` is `getmotiongrove.com`, and note `db_name`.
2. **Create the account:**
   ```
   cd /home/forge/getmotiongrove.com/current && PLAY_REVIEWER_PROVISIONING_ENABLED=true php8.3 artisan demo:provision-play-reviewer --confirm-host=getmotiongrove.com --confirm-database=<db_name from step 1>
   ```
   It prints a generated password **once**. Put it straight into Play Console → App content → App access, together
   with the login email. To choose your own password, run it from an SSH terminal instead and add
   `--password-env=REVIEW_PW` after `read -rsp "Password: " REVIEW_PW && export REVIEW_PW`.
3. Re-running is safe: it changes nothing it already made and keeps the password. Add `--rotate-password` for a new one.

## Tests

`tests/Feature/Demo/PlayReviewerProvisionerTest.php`, run in CI by `.github/workflows/demo-provisioning-tests.yml`.
They cover:
- the guard refusals;
- inspect being read-only;
- the reduced footprint and two-factor off;
- a real mobile sign-in that lists the Business and its 10 conversations, while a reply is refused and nothing is stored;
- an idempotent re-run;
- the one-time generated password;
- isolation from other businesses and users.
