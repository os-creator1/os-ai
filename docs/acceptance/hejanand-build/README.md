# Hejanand (The Photo Dump Co.) on the Kaleb template

Inputs: `tests/Support/WebsiteAcceptance/HejanandReferenceInputs.php`, `hejanand-copy.json`, `hejanand-pages.json`.
Command: `php artisan website:seed-kaleb 6af1d3226a6dc --inputs=Hejanand --assets=<photos folder> [--apply]` (reuses the generalized command from the Modern Moments branch).
Until photos and the logo are in `hejanand-copy.json` (file names) and listed in `SHA256SUMS`, `HejanandReferenceInputs::missingCopy()` is not empty and `--apply` is refused.
Questions for the owner: `WHAT-I-NEED.md`.
