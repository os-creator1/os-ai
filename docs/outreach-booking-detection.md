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
* **Cancel / no-show**: the appointment state changes; the conversion and suppression stay. No automatic re-engagement.

## Historical reconciliation (read-only by default)

```bash
php artisan outreach:reconcile-bookings --workspace-name="MotionGrove" --campaign-name="23"
```

The campaign name is looked up inside the resolved Workspace and refused unless exactly one campaign matches; it is never
treated as a database id. If the Workspace name does not match exactly, similar names are listed. `--apply` writes only
booking rows, conversion stamps and suppression; it never sends, notifies or creates appointments, and is idempotent.
