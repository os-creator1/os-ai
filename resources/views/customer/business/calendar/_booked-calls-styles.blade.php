{{--
    Styles for the Calendar's "Booked calls" panel and its detail drawer. Plain inline <style> with the same runtime
    `var(--color-*)` tokens the rest of the Calendar uses (no new hex values beyond the token fallbacks), so a tenant theme
    override and dark mode still apply. Included once by _frame.blade.php for every Calendar tab, so the panel looks right
    when the schedule is reached by a section swap.

    Layout follows the panel's OWN width (container queries), not the viewport: the app shell's sidebar changes how much
    room the panel has, and the rows reflow from a table-like line (wide) to a compact three-column card (medium) to a
    stacked card (narrow). The drawer is a fixed right-hand sheet that becomes full-width on a phone.
--}}
<style>
    .calendar-upcoming-link { font-size: .8125rem; font-weight: 600; color: var(--color-link, var(--color-primary, #B5524C)); white-space: nowrap; }
    .calendar-upcoming-link:hover { text-decoration: underline; }
    .fc .fc-event.calendar-event-focus { outline: 3px solid var(--color-focus-ring, #1F5FBF); outline-offset: 1px; z-index: 5; }

    .bc-wrap { container-type: inline-size; margin: 1.5rem 0 2rem; }
    .bc { background: var(--color-surface, #fff); border: 1px solid var(--color-border, #E5E1DA); border-radius: 1rem; color: var(--color-text-primary, #262522); }
    .bc *, .bc *::before, .bc *::after { box-sizing: border-box; }
    .bc h2, .bc h3, .bc p { margin: 0; }
    .bc-title { font-size: 1.125rem; font-weight: 700; color: var(--color-text-primary, #262522); }
    .bc-sub { font-size: .8125rem; color: var(--color-text-muted, #6F6D67); }
    .bc-head { display: flex; flex-direction: column; gap: .875rem; padding: 1.25rem 1.375rem .875rem; border-bottom: 1px solid var(--color-border, #E5E1DA); }
    .bc-head__row { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: .75rem; }
    .bc-filters { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .625rem; }
    .bc-fields { display: flex; flex-wrap: wrap; flex: 1 1 22rem; justify-content: flex-end; gap: .5rem; }
    .bc-seg { display: inline-flex; gap: .25rem; padding: .1875rem; background: var(--color-surface-secondary, #EFEBE6); border-radius: .625rem; }
    .bc-seg button { min-height: 2.25rem; padding: 0 .875rem; border: 0; border-radius: .5rem; background: transparent; font-size: .84rem; font-weight: 500; color: var(--color-text-secondary, #4A4340); cursor: pointer; white-space: nowrap; }
    .bc-seg button.is-on { background: var(--color-surface, #fff); color: var(--color-text-primary, #1F1A19); font-weight: 600; box-shadow: 0 1px 3px rgba(0, 0, 0, .1); }
    .bc-seg button span { margin-left: .125rem; color: var(--color-text-muted, #6F6D67); font-weight: 600; }
    .bc-inp { height: 2.5rem; min-width: 0; padding: 0 .75rem; border: 1px solid var(--color-input-border, #D6CFC8); border-radius: .5625rem; background: var(--color-input-bg, #fff); color: var(--color-text-primary, #1F1A19); font-size: .875rem; }
    .bc-fields input.bc-inp { flex: 1 1 13rem; }
    .bc-fields select.bc-inp { flex: 0 1 11rem; }

    .bc :focus-visible, .bc-drawer :focus-visible { outline: 2px solid var(--color-focus-ring, #1F5FBF); outline-offset: 2px; }

    .bc-btn { display: inline-flex; align-items: center; justify-content: center; gap: .5rem; min-height: 2.375rem; padding: 0 .875rem; border: 1px solid var(--color-primary, #B5524C); border-radius: .5625rem; background: var(--color-primary, #B5524C); color: var(--color-text-inverse, #fff); font-size: .8125rem; font-weight: 600; text-decoration: none; cursor: pointer; white-space: nowrap; }
    .bc-btn:hover { background: var(--color-primary-hover, #9E443E); border-color: var(--color-primary-hover, #9E443E); color: var(--color-text-inverse, #fff); text-decoration: none; }
    .bc-btn.is-ghost { background: var(--color-surface, #fff); color: var(--color-primary, #B5524C); border-color: var(--color-primary-border, #E3C3BF); }
    .bc-btn.is-ghost:hover { background: var(--color-primary-soft-bg, #FDF8F7); color: var(--color-primary, #B5524C); border-color: var(--color-primary-border, #E3C3BF); }
    .bc-btn.is-plain { background: transparent; border-color: transparent; color: var(--color-text-secondary, #5E5652); }
    .bc-btn.is-plain:hover { background: var(--color-row-hover, #F0EBE6); color: var(--color-text-primary, #262522); }
    /* A link-styled button (Join call): the app's anchor rules must not repaint it — same colour as its background was unreadable. */
    a.bc-btn, a.bc-btn:visited, a.bc-btn:focus { font-size: .8125rem; color: var(--color-text-inverse, #fff); text-decoration: none; }
    a.bc-btn:hover { color: var(--color-text-inverse, #fff); }
    a.bc-btn.is-ghost, a.bc-btn.is-ghost:visited, a.bc-btn.is-ghost:hover, a.bc-btn.is-ghost:focus { color: var(--color-primary, #B5524C); }
    a.bc-btn.is-plain, a.bc-btn.is-plain:visited, a.bc-btn.is-plain:hover, a.bc-btn.is-plain:focus { color: var(--color-text-secondary, #5E5652); }
    #bc-drawer-title:focus { outline: none; } /* focus lands here so screen readers announce the dialog; it is not a control */
    .bc-btn[disabled] { opacity: .55; cursor: default; }
    .bc-link { display: inline-flex; align-items: center; gap: .375rem; min-height: 2rem; padding: 0; border: 0; background: none; color: var(--color-link, #953F39); font-size: .875rem; font-weight: 600; cursor: pointer; }
    .bc-link:hover { text-decoration: underline; }

    .bc-pill { display: inline-flex; align-items: center; gap: .375rem; min-height: 1.625rem; padding: .125rem .625rem; border: 0; border-radius: 999px; font-size: .78rem; font-weight: 600; white-space: nowrap; }
    .bc-pill.is-ok { background: var(--color-status-success-soft-bg, #E3F3EA); color: var(--color-status-success-text, #17693F); }
    .bc-pill.is-warn { background: var(--color-status-warning-soft-bg, #FDF1DC); color: var(--color-status-warning-text, #7A4A05); }
    .bc-pill.is-mute { background: var(--color-surface-secondary, #EDE8E3); color: var(--color-text-secondary, #4A4340); }
    button.bc-pill { cursor: pointer; }
    .bc-needs[hidden] { display: none; }

    .bc-group { display: flex; justify-content: space-between; padding: .625rem 1.375rem; background: var(--color-table-header, #FAF8F5); border-bottom: 1px solid var(--color-border, #EEEAE5); font-size: .72rem; font-weight: 700; letter-spacing: .07em; text-transform: uppercase; color: var(--color-text-muted, #6B625E); }
    .bc-call { display: grid; grid-template-columns: 3.25rem 8rem minmax(0, 1.4fr) minmax(0, 1fr) 8.25rem 7.375rem; gap: 1rem; align-items: center; padding: .75rem 1.375rem; border-bottom: 1px solid var(--color-border, #EEEAE5); cursor: pointer; }
    .bc-call:hover { background: var(--color-row-hover, #FDFBF9); }
    .bc-call.is-flash { animation: bc-flash 1.6s ease-out; }
    @keyframes bc-flash { from { background: var(--color-primary-soft-bg, #F8E9E6); } to { background: transparent; } }
    .bc-date { width: 3.25rem; height: 3.25rem; border-radius: .75rem; background: var(--color-primary-soft-bg, #F8E9E6); color: var(--color-primary, #953F39); display: flex; flex-direction: column; align-items: center; justify-content: center; line-height: 1.1; }
    .bc-date small { font-size: .625rem; font-weight: 700; text-transform: uppercase; }
    .bc-date b { font-size: 1.25rem; }
    .bc-date.is-old { background: var(--color-surface-secondary, #EFEBE6); color: var(--color-text-secondary, #4A4340); }
    .bc-time b, .bc-type { font-weight: 600; }
    .bc-type .bc-sub, .bc-who .bc-sub, .bc-time .bc-sub { font-weight: 400; }
    .bc-who { min-width: 0; overflow-wrap: anywhere; }
    .bc-name { max-width: 100%; padding: 0; border: 0; background: none; color: var(--color-text-primary, #1F1A19); font-size: .9rem; font-weight: 600; text-align: left; cursor: pointer; overflow-wrap: anywhere; }
    .bc-name:hover { text-decoration: underline; }
    .bc-act .bc-btn { min-height: 2.375rem; }
    .bc-more { padding: .875rem; text-align: center; }
    .bc-none { padding: 2.5rem 1.375rem; text-align: center; color: var(--color-text-secondary, #5E5652); }
    .bc-none h3 { font-size: 1rem; font-weight: 700; color: var(--color-text-primary, #262522); margin-bottom: .25rem; }
    .bc-none__act { margin-top: .75rem; }
    .bc-list.is-loading { opacity: .55; transition: opacity .15s; }
    .bc-list .bc-error { margin: 1rem 1.375rem; padding: .75rem 1rem; border-radius: .625rem; background: var(--color-status-danger-soft-bg, #FBEFED); color: var(--color-status-danger-text, #8F3B35); }

    /* Medium: three columns — date, details, status + action. */
    @container (max-width: 820px) {
        .bc-call { grid-template-columns: 3.25rem minmax(0, 1fr) auto; }
        .bc-call > .bc-date { grid-row: 1 / 4; }
        .bc-call > .bc-time { grid-column: 2; }
        .bc-call > .bc-who { grid-column: 2; grid-row: 1; }
        .bc-call > .bc-type { grid-column: 2; }
        .bc-call > .bc-status { grid-column: 3; grid-row: 1; justify-self: end; }
        .bc-call > .bc-act { grid-column: 3; grid-row: 2 / 4; justify-self: end; }
    }

    /* Narrow: one stacked card per call. */
    @container (max-width: 560px) {
        .bc-head, .bc-group, .bc-call { padding-left: .875rem; padding-right: .875rem; }
        .bc-call { grid-template-columns: 2.875rem minmax(0, 1fr); gap: .25rem .75rem; }
        .bc-call > .bc-date { width: 2.875rem; height: 2.875rem; grid-row: 1 / 6; align-self: start; }
        .bc-call > .bc-who { grid-column: 2; grid-row: 1; }
        .bc-call > .bc-time, .bc-call > .bc-type, .bc-call > .bc-status, .bc-call > .bc-act { grid-column: 2; grid-row: auto; justify-self: start; }
        .bc-fields input.bc-inp { flex-basis: 100%; }
        .bc-fields select.bc-inp { flex: 1 1 40%; }
        .bc-seg { width: 100%; display: flex; }
        .bc-seg button { flex: 1; padding: 0 .25rem; font-size: .78rem; }
        .bc-act { padding-top: .25rem; }
    }

    /* Drawer */
    .bc-scrim { position: fixed; inset: 0; z-index: 1090; display: flex; justify-content: flex-end; background: var(--color-overlay, rgba(31, 26, 25, .42)); }
    .bc-drawer { display: flex; flex-direction: column; width: 28.75rem; max-width: 100%; height: 100%; background: var(--color-modal-surface, var(--color-surface, #fff)); color: var(--color-text-primary, #262522); box-shadow: -18px 0 50px rgba(0, 0, 0, .2); }
    .bc-drawer * { box-sizing: border-box; }
    .bc-drawer h2, .bc-drawer h3, .bc-drawer p, .bc-drawer dl { margin: 0; }
    .bc-drawer > header { display: flex; align-items: flex-start; gap: .75rem; padding: 1.125rem 1.375rem .75rem; border-bottom: 1px solid var(--color-border, #EEEAE5); }
    .bc-drawer > header .bc-grow { flex: 1; min-width: 0; }
    .bc-eyebrow { display: block; font-size: .72rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; color: var(--color-text-muted, #6B625E); }
    .bc-drawer h2 { font-size: 1.125rem; font-weight: 700; overflow-wrap: anywhere; }
    .bc-x { width: 2.5rem; height: 2.5rem; flex: none; display: inline-flex; align-items: center; justify-content: center; border: 0; border-radius: .5rem; background: transparent; color: inherit; cursor: pointer; }
    .bc-x:hover { background: var(--color-row-hover, #F0EBE6); }
    .bc-dc { flex: 1; min-height: 0; overflow: auto; padding: 1.125rem 1.375rem; display: flex; flex-direction: column; gap: 1.125rem; }
    .bc-drawer > footer { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; padding: .75rem 1.375rem; border-top: 1px solid var(--color-border, #EEEAE5); }
    .bc-drawer > footer .bc-right { display: flex; flex-wrap: wrap; gap: .5rem; margin-left: auto; }
    .bc-kv { display: grid; grid-template-columns: 7.5rem minmax(0, 1fr); gap: .25rem .75rem; font-size: .84rem; }
    .bc-kv dt { color: var(--color-text-muted, #6B625E); }
    .bc-kv dd { margin: 0; overflow-wrap: anywhere; }
    .bc-kv a { color: var(--color-link, #953F39); }
    .bc-note { display: flex; gap: .75rem; padding: .875rem 1rem; border-radius: .75rem; border: 1px solid var(--color-status-warning-border, #EBD6A8); background: var(--color-status-warning-soft-bg, #FDF6E3); color: var(--color-status-warning-text, #6B4706); font-size: .875rem; }
    .bc-note.is-danger { border-color: var(--color-status-danger-border, #E7BCB7); background: var(--color-status-danger-soft-bg, #FBEFED); color: var(--color-status-danger-text, #8F3B35); }
    .bc-sec { display: flex; flex-direction: column; gap: .625rem; }
    .bc-sec h3 { font-size: .9rem; font-weight: 700; }
    .bc-pick { display: flex; flex-wrap: wrap; gap: .5rem; }
    .bc-pick button { min-height: 2.375rem; padding: 0 .875rem; border: 1px solid var(--color-border, #E0DAD4); border-radius: .5625rem; background: var(--color-surface, #fff); color: inherit; font-size: .84rem; font-weight: 600; cursor: pointer; }
    .bc-pick button[aria-pressed="true"] { background: var(--color-primary, #B5524C); border-color: var(--color-primary, #B5524C); color: var(--color-text-inverse, #fff); }
    .bc-field { display: flex; flex-direction: column; gap: .3125rem; font-size: .8125rem; font-weight: 600; }
    .bc-field .bc-inp { width: 100%; font-weight: 400; }
    .bc-toast { position: fixed; left: 50%; bottom: 1.5rem; transform: translateX(-50%); z-index: 1100; width: max-content; max-width: 90vw; padding: .75rem 1.125rem; border-radius: .625rem; background: #1F1A19; color: #fff; font-size: .875rem; font-weight: 500; pointer-events: none; }

    @media (max-width: 700px) {
        .bc-drawer { width: 100%; }
        .bc-drawer > header, .bc-dc, .bc-drawer > footer { padding-left: 1rem; padding-right: 1rem; }
        .bc-drawer > footer .bc-right { width: 100%; flex-direction: column-reverse; }
        .bc-drawer > footer .bc-btn { width: 100%; }
        .bc-kv { grid-template-columns: minmax(0, 1fr); }
        .bc-kv dd { margin-bottom: .375rem; }
    }

    @media (prefers-reduced-motion: reduce) {
        .bc-call.is-flash { animation: none; }
        .bc-list.is-loading { transition: none; }
    }
</style>
