# Guided setup reporting for the Owner App (PR #895)

Session 4 owns the service; Session 2 owns the screen and its API route.

```php
$report = app(\App\Library\GuidedSetup\Analytics\PlatformOnboardingReport::class)
    ->report($request->user()->id, $from /* ?Carbon, default 90 days ago */, $to /* ?Carbon */, helpLimit: 50);
```

* **Permission:** the service re-reads `users.is_admin` through `PlatformOwnerAuthority::assertAdministrator()` and
  throws `AuthorizationException` otherwise. The caller's route must still apply the Owner App's own boundary
  (which also refuses View As).
* **Read-only:** it only runs `SELECT`s.
* **Scope:** setups started in the window (at most 5,000). Unclaimed agency drafts are excluded.

| Key | Meaning |
|---|---|
| `started`, `completed`, `activated` | counts; completed = account built |
| `completion_rate` | 0–1, `null` when nothing started |
| `average_minutes`, `median_minutes` | start to built, `null` when none |
| `drop_off[]` | `{after, label, sessions}` for unbuilt setups idle 3+ days, most common first |
| `missing_integrations` | `{businesses, missing: {email, google_profile, payments, phone}}` over built businesses |
| `failed_extraction` | `{total, by_reason: [{source, reason, total}]}` |
| `needs_help[]` | `{business_id, business, owner_user_id, reasons[], last_activity_at}`; reasons: `part_of_setup_failed`, `could_not_read_what_they_shared`, `stopped_before_building` |
| `first_action` | `{businesses, median_hours_after_build}`: first contact or opportunity after the build |

It returns no contact details, message text, uploaded content or credentials.
