# Seamless form embed: acceptance evidence

Base SHA `35930da05dd12f8067549f6b44b96298449e18f1`. Disposable DB `ultimatesms_testing` (MariaDB 10.11, local, fake data, no outbound calls).

Setup: the parent pages were `https://toronto.test:8443` (near-black `#0b0b0b`) and `https://solid.test:8443` (`#1a3a5c`). MotionGrove was served from a different origin, `https://app.test:9443`. Both parent origins were saved as the form's exact external origins. The iframe code came from `FormEmbedSnippet::html()`. Chromium (Playwright) ran at 1280px and 390px.

| Step | Toronto (transparent, light text, dark fields) | Solid `#1a3a5c` (light text, light fields) |
|---|---|---|
| Form, first paint | 475px, first visible item is "Name" | 475px |
| One server validation error (answers + consent retained) | 535px | 535px |
| Accepted submission, confirmation | desktop 227px / mobile 250px | desktop 227px / mobile 250px |
| Focus after confirmation | `#pf-confirmation` | `#pf-confirmation` |
| Frame body/html background | `rgba(0,0,0,0)` (host `#0b0b0b` sampled through) | `rgb(26,58,92)` exactly |
| Gap between frame bottom and host footer | 24px (the host footer's own margin) | 24px |

`compare-desktop.png` / `compare-mobile.png`: the Toronto and solid confirmations beside the submitted HTML export (reference).
The export's summary rows, "What happens next" steps and buttons are mockup content with no configured source, so they are not rendered.

## Full confirmation (summary rows, next steps, buttons)

Fixture: a local Toronto-style form (accent `#D9B47A`) with the export's own wording configured on the deployment. Fields: Name, Email, Event date, Venue, Event, Phone, consent. Summary rows: Event date, Venue, Event. Three steps. Buttons: "Browse our booths" (https) and "Text us a question" (sms:).

- `full-confirmation-desktop.png` / `full-confirmation-mobile.png`: the embed (transparent, near-black host) beside the submitted export, at 1440px and 390px. The embed is 620px wide on desktop and 342px on mobile (the export card's width).
- Measured heights (iframe = content = scroll height, no inner or horizontal scroll): reference answers 717px desktop / 889px mobile. The long answers case (a 3-line venue and a 2-line button label) is 792px desktop / 1007px mobile, shown in `long-wrap-mobile.png`.
- A refresh keeps the visitor's own answers and the same height.

The earlier `compare-*.png` show the compact confirmation (thank-you message only), the state for owners who configure nothing extra.
