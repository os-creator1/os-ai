# Conversation components

`public/js/ai-workspace/components.js` renders what the server sends and nothing else. All text is
set with `textContent`; links and buttons accept same-origin URLs only.

## Status words

`suggested`, `drafted` (also `handed_off`), `pending`→Waiting for approval, `authorized`/`queued`,
`executing`→Running, plan steps `waiting`→Suggested, `proposed`→Waiting for approval, `done`→Completed, `completed`, `failed`, `stale`/`declined`/`expired`→Cancelled.

## Message

`{uid, role, kind, body, payload, proposal}`. `kind`: `error` shows a failure card (retry when
`payload.retryable`), `notice` is collapsed, `limit` may carry `payload.upgrade`, `outcome` is not
repeated. `payload`: `title`, `facts[{label,value}]`, `limitations[]`, `links[{label,url}]`,
`plan{uid,title?,status,steps[{title,status}]}`, `suggestions[]`, `options[]`, `blocks[]`.

## Proposal (approval)

`{uid, status, canConfirm, retry, risk, confirmation_token, canUndo, resultMessage, resultUrl,
preview{title, lines[{label,value}], effects[], recipients[], cost, confirmLabel}}`.
A second confirmation dialog appears when `risk` is `high` or there is a cost or a recipient.
`requires_password` adds a password field. A confirmation response's `follow_up` message is appended at
once. A plan card shows the server's step states, marks the current step, and offers Resume and Cancel;
"Edit message" (only when the screen holds the preview's `tool` and `args`) prepares a new preview and
cancels the old one.

## Blocks (`payload.blocks[]`; Grove contract §5.6 is the source of truth, the legacy assistant sends none)

| `type` | Fields |
|---|---|
| `contacts` | `title?`, `items[{name, phone?, email?, detail?, url?, status_label?}]` |
| `opportunities` | `items[{title, stage?, value?, detail?, url?}]` |
| `appointments` | `items[{with, when, type?, location?, url?}]` |
| `financials` | `totals[{label,value}]`, `items?[{name, amount, due?, url?}]` |
| `table` | `title?`, `columns[]`, `rows[][]`, `note?` |
| `chart` | `title?`, `points[{label, value, display?}]`, `note?` (one bar series) |
| `progress` | `title`, `status`, `done?`, `total?` (no bar without both counts) |
| `email_draft`, `sms_draft` | `subject?`, `body`, `recipients?`, `status?`, `url?`, `tool?`, `args?` |
| `workflow` | `title?`, `steps[{kind, label}]`, `url?` |
| `website_preview` | `title?`, `sections[{heading, text}]`, `url?` |
| `profile_compare` | `title?`, `changes[{field, before, after}]` |
| `auth`, `oauth` | `title?`, `body?`, `permissions[]`, `url`, `label?`, `connected?` |
| `attachment` | `name`, `detail?`, `url?` |
| `csv_preview` | `uid`, `name`, `rows`, `columns[]`, `suggested_mapping{}` (same as `POST /files`) |

A draft is editable only when it carries `tool` and the Grove API is in use: the edit asks the
server for a new preview, so what is approved is what runs. Unknown types are skipped.

## Adding "Ask Grove" to a screen

Every Business screen already has it. To give a page its own button and questions, add its
route to `App\Library\AiWorkspace\PageContext::PAGES`. An element with
`data-ask-grove="question"` asks that question.
