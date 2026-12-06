# Modern Moments Studios on the Kaleb template

Status: the inputs are complete; **nothing here has been rendered, and the real photo pack has not been downloaded.**

The customer's info, copy and photos go into the existing Kaleb template through the wizard; only the colours change
(navy `#06111E`, gold `#C59A54`, cream `#F6F4ED`; `ModernMomentsReferenceInputs::THEME`). Their words come from `captured-pages.json`
(a capture of the 17 public pages) via `tests/Support/WebsiteAcceptance/modern-moments-copy.json` and `modern-moments-pages.json`.

Known limits of the copy:
- The live FAQ page's 14 answers are collapsed accordions and were not captured. The FAQ is built only from statements elsewhere on the site.
- All-caps headings on the live site were captured as displayed (CSS capitals); they are set in normal case here.
- The founder credit line and photo are not used.
- Photo roles (which file is the cover of which service) were chosen from file names, not by looking at the pictures. Check them in the first render.

## Production steps (owner)

1. Forge SSH window, after the PR is merged and deployed: download the photo pack.
2. Dry run, then `--apply` (add `--replace` only if the business already has a generated site).
3. In the business's website setup click Generate. Deploy the "Check Availability" forms deployment for the business first.

    cd /home/forge/getmotiongrove.com && python3 docs/acceptance/modern-moments-build/fetch_photos.py /home/forge/modern-moments-photos
    php artisan website:seed-kaleb 6af19425c55ca --inputs=ModernMoments --assets=/home/forge/modern-moments-photos
    php artisan website:seed-kaleb 6af19425c55ca --inputs=ModernMoments --assets=/home/forge/modern-moments-photos --apply
