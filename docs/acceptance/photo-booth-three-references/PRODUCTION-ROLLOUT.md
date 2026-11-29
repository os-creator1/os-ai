# Production rollout — three Photo Booth reference templates

MotionGrove has **one environment: production**. Nothing here is run by automation; the owner runs each step deliberately.
Merging, deploying, rebuilding and publishing are four separate decisions.

## What a deploy changes (and does not)

* **Code only, for every existing site, immediately:** shared Blade components, `public/css/website-design.css` (496 added lines,
  0 changed or removed; every added rule is scoped to `.wd-reference-*` or is a new class such as `.wd-marquee*`), the reference
  fonts in `public/fonts/website-reference/`, and the Website generator/validator code.
* **Data (two migrations):** they publish the *next* Photo Booth setup-questionnaire version. Versions are immutable; every existing
  response stays pinned to the version it started on. No website, page, revision, form, contact or automation row is written.
* **Not changed by a deploy:** published revisions, draft pages, Forms deployments, CRM, automations, SMS/email.
* **Evidence that existing published canonical sites are unaffected** (fixture publish of `photo_booth_modern`, `photo_booth_luxury`
  and `photo_booth_emerald` on the PR base `8042fc9` and on this PR's code): 36 public pages — markup identical apart from random
  CSRF/analytics tokens; 48 full-page screenshots (home, contact, packages, a service page at 1440/768/390/320px) pixel-identical;
  same button counts; 0 broken images; 0 horizontal overflow.

## Reference-only template installation (use this, never the full seeder)

`WebsiteTemplateSeeder::run()` upserts **every** template row and would overwrite existing definitions and operator edits.
Do **not** run `db:seed --class=WebsiteTemplateSeeder` in production. Use:

```bash
php artisan website:install-reference-templates --dry-run   # report only
php artisan website:install-reference-templates             # create the three missing rows
```

It creates only `photo_booth_reference_kaleb`, `photo_booth_reference_booths`, `photo_booth_reference_greenbelt` when missing, from
the single shipped definitions. It never updates, deactivates or deletes any row (canonical designs, Emerald Gold, Dog Boarding,
Tutoring, or an already-present reference row), is idempotent, and exits non-zero while reporting — without changing anything —
an existing reference row whose niche, header/footer variant or active flag is incompatible.

## Ordered commands

Run from the application root on the production server. Replace `<MERGE_SHA>` and `<PREVIOUS_SHA>` (record `git rev-parse HEAD` first).

```bash
# 0. Record the rollback target and take a backup (read-only for the site)
git rev-parse HEAD > ~/rollout-previous-sha.txt
mysqldump --single-transaction --routines --triggers "$DB_DATABASE" | gzip > ~/motiongrove-pre-reference-$(date +%Y%m%d%H%M).sql.gz
```

```bash
# 1. Deploy the merged code (after the owner merges PR #726)
git fetch origin && git checkout <MERGE_SHA>
composer install --no-dev --optimize-autoloader
```

```bash
# 2. Migrations (data-only; publishes the next questionnaire version)
php artisan migrate --status
php artisan migrate --force
```

```bash
# 3. Safe, additive template installation
php artisan website:install-reference-templates --dry-run
php artisan website:install-reference-templates
```

```bash
# 4. Refresh caches and restart workers (generation runs on the `default` queue)
php artisan optimize:clear
php artisan queue:restart
```

### Smoke checks (read-only)

1. Open the live public homepage and one inner page of each of the three accounts; compare with the screenshots taken before step 1.
2. Run this read-only query; it must return three active rows:

   ```sql
   select `key`, is_active from website_templates where `key` like 'photo_booth_reference_%';
   ```
3. Open the Website → Rebuild screen of one account (GET only): the three new looks are listed and nothing is changed.
4. Check the application and queue logs for errors; confirm a worker is serving `default`.

## Per account (Kaleb, then Booths, then Greenbelt)

1. Website → Setup: start a new setup edit only if the owner will supply the new optional answers (hero copy, badge images,
   announcement, event photos). Complete or cancel it — an open edit blocks generation.
2. Website → Rebuild with a different template → choose the look → read the "rewrite / create / keep" summary → confirm.
   Use the **full rebuild**, not "Change the look only". The draft is replaced; the published site is untouched.
   An established site (published, or generated before) is rebuilt by the deterministic builder. A site that was never generated or
   published and has no completed guided setup would instead use the AI-written path (a real AI call) — check this before rebuilding.
3. Review the private, noindexed Preview at 1440/768/390/320px; check photos, navigation, CTAs and the Forms-module form.
4. Publishing is a separate decision: it fires the publish event (platform automations, SEO audit, growth evaluation).

## Two different rollbacks

| What | Undoes | How |
| --- | --- | --- |
| **Published-site revision rollback** | A published website version → the earlier revision serves again (byte-identical public output, page identities kept) | Website → History → Rollback to that revision. Does **not** change code. |
| **Code rollback** | The deployed Blade/CSS/PHP | After the ordering rule below: `git checkout <PREVIOUS_SHA>`, `composer install --no-dev --optimize-autoloader`, `php artisan optimize:clear`, `php artisan queue:restart`. Does **not** change any website revision or the data below. |

The two migrations and the three template rows are data-only and are intentionally not reversed by a code rollback (published
questionnaire versions are immutable and harmless; the extra template rows are simply unused). To hide the looks again without
deleting anything:

```sql
update website_templates set is_active = 0 where `key` like 'photo_booth_reference_%';
```

Hiding the template rows does **not** protect a site that is already published with a reference look.

**Order matters once any account has published a reference look.** A published snapshot stores theme tokens and section data, but the
page is still drawn by the deployed design registry, Blade components and CSS. The pre-PR release (`8042fc9`) does not recognise the
three reference designs, so a code rollback would make those published pages render generically. Therefore:

1. First roll **each affected site** back to a compatible (pre-reference) revision: Website → History → Rollback. Confirm the public
   site renders as before.
2. Only then perform the code rollback above.
3. If any site must stay on its reference look, do **not** roll the code back; fix forward instead.

Before anything has been published with a reference look, a code rollback is safe and needs no revision rollback.
