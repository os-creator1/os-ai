{{--
    Styles for SEO > Backlinks, taken from the approved prototype (newMotionGrove SEO prototype): 14px cards, a 580px right
    drawer, a gold-barred quote, a key/value block, a dashed "no recipient" box. Everything is scoped to .bl-page / .bl-drawer;
    the `bl-` prefix is local to this page.
--}}
<style>
    /* The drawer is rendered beside the page, not inside it, so both carry the palette. */
    .bl-page, .bl-scrim {
        --bl-brand: #B4514A; --bl-brand-d: #8F3B35; --bl-ink: #1F1A19; --bl-mute: #5E5652; --bl-line: #E9E4DF; --bl-blue: #1F5FBF;
    }
    .bl-page {
        display: flex; flex-direction: column; gap: 20px; color: var(--bl-ink); font-size: 14px; line-height: 1.45;
    }
    .bl-page h1 { margin: 0; font-size: 28px; line-height: 1.2; font-weight: 700; letter-spacing: -.015em; }
    .bl-page h2 { margin: 0; font-size: 18px; font-weight: 700; }
    .bl-page h3 { margin: 0; font-size: 16px; font-weight: 700; }
    .bl-page p { margin: 0; }
    .bl-sub { color: var(--bl-mute); font-size: 15px; }
    .bl-muted { color: var(--bl-mute); }
    .bl-small { font-size: 13px; }
    .bl-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    .bl-between { justify-content: space-between; }
    .bl-stack { display: flex; flex-direction: column; gap: 10px; }
    .bl-eyebrow { font-size: 11px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--bl-mute); }

    .bl-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 0 16px; border-radius: 10px; border: 1px solid transparent; font: inherit; font-size: 14px; font-weight: 600; text-decoration: none; cursor: pointer; background: var(--bl-brand); color: #fff !important; }
    .bl-btn:hover { background: var(--bl-brand-d); color: #fff !important; text-decoration: none; }
    .bl-btn:focus-visible, .bl-link:focus-visible, .bl-drawer a:focus-visible { outline: 2px solid var(--bl-blue); outline-offset: 2px; }
    .bl-btn.bl-ghost { background: #fff; border-color: #D6CFC8 !important; color: #2E2826 !important; }
    .bl-btn.bl-ghost:hover { background: #FBF9F7; color: #2E2826 !important; }
    .bl-btn.bl-plain { background: transparent; color: #2E2826 !important; }
    .bl-btn.bl-plain:hover { background: #F4F0EC; color: #2E2826 !important; }
    .bl-btn[disabled] { opacity: .5; cursor: default; }
    .bl-link { border: 0; background: none; padding: 0; min-height: 44px; color: var(--bl-brand-d); font: inherit; font-weight: 600; text-decoration: underline; cursor: pointer; }
    .bl-url { color: var(--bl-blue); text-decoration: underline; overflow-wrap: anywhere; }

    .bl-pill { display: inline-flex; align-items: center; gap: 6px; min-height: 24px; padding: 0 10px; border-radius: 999px; font-size: 12px; font-weight: 700; background: #F0EBE6; color: #4A4340; }
    .bl-pill.bl-ok { background: #E3F3EA; color: #17693F; }
    .bl-pill.bl-warn { background: #FDF1DC; color: #7A4A05; }
    .bl-pill.bl-bad { background: #FBE4E1; color: #9A2A22; }
    .bl-pill.bl-rose { background: #F8E3E0; color: var(--bl-brand-d); }

    .bl-card { background: #fff; border: 1px solid var(--bl-line); border-radius: 14px; padding: 18px 20px; }
    .bl-opp { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 14px; }
    .bl-opp .bl-grow { flex: 1 1 380px; display: flex; flex-direction: column; gap: 6px; overflow-wrap: anywhere; min-width: 0; }
    .bl-opp.bl-first { border-color: #D8A9A3; box-shadow: 0 8px 22px rgba(181, 82, 76, .1); }
    .bl-group { display: flex; align-items: baseline; gap: 8px; margin-top: 6px; }
    .bl-summary { display: inline-flex; align-items: center; gap: 10px; align-self: flex-start; background: #fff; border: 1px solid var(--bl-line); border-radius: 12px; padding: 8px 14px; }
    .bl-summary b { font-size: 22px; }
    .bl-empty { padding: 14px 16px; border: 1px dashed #D6CFC8; border-radius: 12px; color: var(--bl-mute); }
    .bl-note { display: flex; gap: 10px; padding: 10px 14px; border-radius: 10px; background: #FDF1DC; color: #7A4A05; font-size: 13.5px; }
    .bl-note.bl-error { background: #FBE4E1; color: #9A2A22; }
    .bl-kv { display: grid; grid-template-columns: 118px minmax(0, 1fr); gap: 4px 12px; font-size: 13.5px; margin: 0; }
    .bl-kv dt { color: var(--bl-mute); }
    .bl-kv dd { margin: 0; overflow-wrap: anywhere; }
    .bl-off { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; align-items: center; }

    .bl-add summary { cursor: pointer; font-weight: 600; color: var(--bl-brand-d); min-height: 44px; display: flex; align-items: center; }
    .bl-add form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; align-items: end; }
    .bl-add .bl-add-actions { grid-column: 1 / -1; display: flex; justify-content: flex-end; gap: 8px; }
    .bl-field { display: flex; flex-direction: column; gap: 5px; font-size: 13px; font-weight: 600; }
    .bl-field input, .bl-field textarea { width: 100%; border: 1px solid #D6CFC8; border-radius: 10px; padding: 10px 12px; font: inherit; font-size: 14px; font-weight: 400; color: var(--bl-ink); line-height: 1.45; background: #fff; }
    .bl-field textarea { resize: vertical; min-height: 90px; }

    /* drawer */
    .bl-scrim { position: fixed; inset: 0; z-index: 1090; background: rgba(31, 26, 25, .42); display: flex; justify-content: flex-end; }
    .bl-scrim-close { position: absolute; inset: 0; z-index: 0; }
    .bl-drawer { position: relative; z-index: 1; width: 580px; max-width: 100%; height: 100%; background: #fff; display: flex; flex-direction: column; box-shadow: -18px 0 50px rgba(0, 0, 0, .2); color: var(--bl-ink); font-size: 14px; line-height: 1.45; }
    .bl-drawer h2, .bl-drawer h3, .bl-drawer p { margin: 0; }
    .bl-drawer h2 { font-size: 20px; font-weight: 700; }
    .bl-drawer h3 { font-size: 15px; font-weight: 700; }
    .bl-drawer > header { display: flex; align-items: flex-start; gap: 12px; padding: 18px 22px 12px; border-bottom: 1px solid #EEEAE5; }
    .bl-drawer > header .bl-grow { flex: 1; min-width: 0; }
    .bl-drawer .bl-dc { flex: 1; min-height: 0; overflow: auto; padding: 18px 22px; display: flex; flex-direction: column; gap: 20px; }
    .bl-drawer > footer { border-top: 1px solid #EEEAE5; padding: 12px 22px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; }
    .bl-drawer > footer .bl-right { display: flex; flex-wrap: wrap; gap: 8px; margin-left: auto; }
    .bl-x { width: 44px; height: 44px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; color: var(--bl-ink); text-decoration: none; font-size: 22px; line-height: 1; flex: none; }
    .bl-x:hover { background: #F0EBE6; color: var(--bl-ink); text-decoration: none; }
    .bl-sec { display: flex; flex-direction: column; gap: 10px; }
    .bl-quote { border-left: 4px solid #D9A441; background: #FDF8EC; border-radius: 0 10px 10px 0; padding: 12px 14px; font-family: Georgia, serif; font-size: 15px; line-height: 1.55; overflow-wrap: anywhere; }
    .bl-contact { border: 1px solid #E9E5DF; border-radius: 12px; padding: 12px 14px; display: flex; flex-direction: column; gap: 4px; overflow-wrap: anywhere; }
    .bl-contact.bl-none { border-style: dashed; border-color: #D9A441; background: #FDF8EC; gap: 8px; }
    .bl-contact details > summary { list-style: none; }
    .bl-contact details > summary::-webkit-details-marker { display: none; }
    .bl-mail { border: 1px solid #E9E5DF; border-radius: 12px; overflow: hidden; }
    .bl-mail .bl-mh { padding: 10px 14px; background: #F7F4F1; font-size: 13px; display: flex; flex-direction: column; gap: 2px; overflow-wrap: anywhere; }
    .bl-mail .bl-mb { padding: 14px; white-space: pre-wrap; overflow-wrap: anywhere; }
    .bl-calm { display: flex; gap: 12px; padding: 14px; border-radius: 12px; background: #E9F5EE; }
    .bl-calm.bl-wait { background: #FDF8EC; }

    @media (max-width: 700px) {
        .bl-page h1 { font-size: 24px; }
        .bl-card { padding: 18px 16px; }
        .bl-add form { grid-template-columns: minmax(0, 1fr); }
        .bl-drawer { width: 100%; }
        .bl-drawer > footer .bl-right { margin-left: 0; width: 100%; }
        .bl-drawer > footer .bl-right .bl-btn, .bl-opp > .bl-btn { flex: 1 1 calc(50% - 8px); }
        .bl-drawer > footer .bl-right [data-role="approve"], .bl-drawer > footer .bl-right [data-role="copy-message"], .bl-drawer > footer .bl-right a.bl-btn { flex-basis: 100%; order: -1; }
        .bl-opp > .bl-btn { flex-basis: 100%; }
        .bl-kv { grid-template-columns: minmax(0, 1fr); }
    }
</style>
