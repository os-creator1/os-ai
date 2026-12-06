# Modern Moments Studios on the Kaleb template

Status: **written, not run.** No test, command or capture in this folder has been executed yet.

The customer's info, copy and photos are poured into the existing Kaleb template through the wizard, with only the colours changed
(navy `#06111E`, gold `#C59A54`, cream `#F6F4ED`; see `ModernMomentsReferenceInputs::THEME`).

## Still to do before it can be seeded

1. Capture the live site (needs the network allow-list to include `modernmomentsstudios.com` and `theocdn.com`):
   `python3 capture_site.py <new empty folder>` writes each page's text, every theocdn.com photo and `photos/SHA256SUMS`.
2. Fill `tests/Support/WebsiteAcceptance/modern-moments-copy.json` and `modern-moments-pages.json` from the captured text.
   Use the customer's real words only; leave the reviews empty (the site has none). `ModernMomentsReferenceInputs::missingCopy()` lists what is empty,
   and the command refuses `--apply` until it is empty.
3. Run the acceptance test and render the pages (`MODERN_MOMENTS_ASSETS=<folder>/photos MODERN_MOMENTS_DUMP=<dir>`), then fix mapping/CSS.

## Owner commands on production (after the PR is merged and the photos are uploaded)

Dry run, then `--apply` (add `--replace` only if the business already has a generated site), then click Generate:

    php artisan website:seed-kaleb 6af19425c55ca --inputs=ModernMoments --assets=<photos folder>
    php artisan website:seed-kaleb 6af19425c55ca --inputs=ModernMoments --assets=<photos folder> --apply
