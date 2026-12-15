# Outreach booking detection, attribution and suppression

A confirmed Calendar appointment on the Agency's own Business ends the sales sequence for that person at once.
`AppointmentScheduled / Rescheduled / Cancelled / Completed / NoShow` are handled by
`App\Listeners\Outreach\SyncOutreachBookingFromAppointment` -> `OutreachBookingDetector`. Every automatic send also
re-checks the Calendar for a live appointment (`OutreachEligibility`, reason `prospect_booked`), so a lost or delayed event
cannot let a queued message through.

* **Identity**: Contact imported from (`source_contact_id`) / the bot's own appointment uid, then normalised phone, then a
  valid email. Never by name. Conflicting or shared identities store the booking with no prospect and change nothing.
* **Attribution**: one conversion per prospect, credited to the member whose scheduling exchange created the appointment
  (`explicit`), else the member whose campaign most recently texted the prospect within
  `outreach.booking_attribution_window_days` (default 30) before the booking (`window`). Ties / outside the window are
  kept but not credited. Later appointments, retries, reschedules and other memberships never add a conversion.
* **Suppression**: prospect becomes Booked (opt-outs stay opted out), follow-up timers close, unsent automated ledger
  rows fail with `prospect_booked`. Owner messages and the bot's own `outreach:booked:*` confirmation are untouched.
* **Unresolved bookings** (conflict / unattributed / ambiguous, or no prospect yet) are re-considered whenever the appointment
  is processed again (event replay, reconciliation). Only missing information is filled in, with the booking's ORIGINAL
  timestamp; a valid attribution is never rewritten, names never match, and nothing crosses a business.
* **Cancel / no-show**: the appointment state changes; the conversion and suppression stay. Nothing automatic re-engages. An
  owner can press **Re-engage** on the prospect page (confirmation required, recorded in the booking history). It is refused
  while another appointment is upcoming, for opted-out / stopped prospects, existing clients, pending or paused automated
  messages, or when no active managed campaign exists. It keeps the conversion and sends nothing; stale timers stay closed.
* **Times** on the prospect page are shown in the Business timezone with its abbreviation; UTC stays internal.
* **Dispatch-time check**: one indexed query (`contacts(business_id, phone)`) per send, last in the eligibility chain, never cached.
* **Notifications** (confirmation, reminders, reschedule/cancel notices) and owner messages are unaffected by suppression.

## Historical reconciliation (read-only by default)

Production, read-only (dry run is the default; this writes nothing and sends nothing). Run it only after this change is
deployed, since the command does not exist before then:

```bash
cd /home/forge/getmotiongrove.com/current && php8.3 artisan outreach:reconcile-bookings --workspace-name="MotionGrove" --campaign-name="23"
```

The campaign name is looked up inside the resolved Workspace and refused unless exactly one campaign matches; it is never
treated as a database id. If the Workspace name does not match exactly, similar names are listed.

The report shows exact, separate counts: appointments examined, newly attributed bookings, newly suppressed prospects,
status/time refreshes, already-correct records, identity conflicts, unattributed and ambiguous bookings, and prospects
credited in several campaigns with the demonstrably wrong legacy credits. A dry run and a first `--apply` report the same
counts; a second `--apply` reports zero writes.

* `--apply` writes only booking rows, conversion stamps and suppression. It never sends, notifies or creates appointments.
* `--correct-legacy-credits` (only together with `--apply`) additionally removes old, unstamped stage-Booked credits that
  are provably extra (the booking's holder is its credited booking row, else the single most recent texting campaign inside
  the window). Stamped extras and ties are only listed for a person to decide.
* `--workspace`, `--campaign`, `--from`, `--to` narrow the scope.
