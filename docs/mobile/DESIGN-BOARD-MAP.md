# Mobile design export → app: board map

Source: `Business OS — Search keywords redesign (2).html` (35 boards: 2 wide reference boards + 33 phone boards at 390 × 844).
Branch `claude/zen-pascal-dfbaka`, **base SHA `d459b8153c1720fde53510a04b868c5a7e3b7d3d`**. Package `com.motiongrove.mobile` (unchanged).

States: **F** already functional (verify only) · **V** functional, needs visual/behaviour update · **I** needs implementation
(API + screen). The "Result" column is updated as work lands; anything not green is listed in the PR report.

| # | Board | Start | Module | Result |
|---|---|---|---|---|
| 0 | Mobile design system | F (tokens in `src/theme`) | 1 | see PR |
| 1 | App icon, splash & notification | V (assets exist; icon/splash config) | 1 | see PR |
| 2 | Choose a business | F | 1 | see PR |
| 3 | Conversations | V (bell → Activity, pencil → New message, filter button) | 2 | see PR |
| 4 | Conversations — empty & no results | F | 2 | see PR |
| 5 | Conversations — error | F | 2 | see PR |
| 6 | No network + loading | F | 1 | see PR |
| 7 | Conversation thread | V (notes, assignment events, attachments) | 2 | see PR |
| 8 | Contact profile | V (actions row, copy, custom fields) | 2 | see PR |
| 9 | Calls — coming soon | F (kept as the fallback when calling is unavailable) | 6 | see PR |
| 10 | Settings | V (About row, notification preferences row) | 1 | see PR |
| 11 | Session restore error | F | 1 | see PR |
| 12 | New conversation | I | 2 | see PR |
| 13 | Attachments + photo messages | I | 2 | see PR |
| 14 | Templates sheet | I | 2 | see PR |
| 15 | Thread actions | I | 2 | see PR |
| 16 | Internal notes in thread | I | 2 | see PR |
| 17 | Email message | I | 2 | see PR |
| 18 | Inbox filters | I | 2 | see PR |
| 19 | Activity centre | I | 3 | see PR |
| 20 | Notification preferences | I | 3 | see PR |
| 21 | Notifications explainer | V (permission flow exists as a banner) | 3 | see PR |
| 22 | Settings — About | I | 1 | see PR |
| 23 | Calendar — agenda | I | 4 | see PR |
| 24 | Calendar — day | I | 4 | see PR |
| 25 | Appointment detail | I | 4 | see PR |
| 26 | New appointment | I | 4 | see PR |
| 27 | Opportunities — pipeline | I | 5 | see PR |
| 28 | Opportunity detail | I | 5 | see PR |
| 29 | New opportunity | I | 5 | see PR |
| 30 | Dialer | I | 6 | see PR |
| 31 | Call history | I | 6 | see PR |
| 32 | Incoming call | I | 6 | see PR |
| 33 | In call | I | 6 | see PR |
| 34 | Voicemail | I | 6 | see PR |

## Where things live

* Mobile client: `mobile/` (Expo SDK 58 / React Native 0.88, React Navigation native stack + bottom tabs, Jest).
* Backend API: `routes/mobile.php` → `app/Http/Controllers/Mobile/*`, authorization in `app/Library/Mobile/MobileBusinessAccess.php`.
* Tests: `mobile/__tests__/*` (Jest, no network) and `tests/Feature/Mobile/*` (PHPUnit, disposable MySQL).
* `mobile/src/gallery` is the earlier dev-only static preview of these boards (fake data, `__DEV__` only). Screens become real
  and the matching preview is removed from the registry when they land.
