{{--
    Scoped styles for the two first-build screens only: "building" and "draft ready". Everything lives under `.wb-fb`,
    so nothing leaks into the rest of the Website builder or the app. Values (type scale, radii, borders, colours,
    spacing, shadows) are taken from the supplied design exports; the `--wb-*` tokens come from studio/_styles.
--}}
<style>
    .wb-fb { display: flex; flex-direction: column; gap: 20px; min-width: 0; }
    .wb-fb .fb-row { display: flex; flex-wrap: wrap; gap: 20px; align-items: flex-start; }
    .wb-fb [hidden] { display: none !important; }
    .wb-fb h1:focus { outline: none; }
    .wb-fb .fb-ic { width: 16px; height: 16px; flex: none; stroke: currentColor; fill: none; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

    /* ---------- Building ---------- */
    .wb-fb .fb-head { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 16px; }
    .wb-fb .fb-head-text { flex: 1 1 420px; min-width: 0; display: flex; flex-direction: column; gap: 8px; }
    .wb-fb .fb-eyebrow-row { display: flex; align-items: center; gap: 14px; }
    .wb-fb .fb-eyebrow { font-size: 13px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--wb-brand-ink); }
    .wb-fb h1.fb-title { margin: 0; font-size: 32px; font-weight: 800; letter-spacing: -.02em; line-height: 1.2; }
    .wb-fb .fb-lede { margin: 0; font-size: 15px; color: var(--wb-text-2); }
    .wb-fb .fb-meter { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; min-width: 260px; max-width: 100%; }
    .wb-fb .fb-meter-count { display: flex; align-items: baseline; gap: 6px; }
    .wb-fb .fb-meter-count b { font-size: 30px; font-weight: 800; }
    .wb-fb .fb-meter-count span { font-size: 15px; color: var(--wb-muted); }
    .wb-fb .fb-track { position: relative; width: 260px; max-width: 100%; height: 8px; border-radius: 999px; background: #EEE9E4; overflow: hidden; }
    .wb-fb .fb-track span { position: absolute; top: 0; bottom: 0; width: 40%; border-radius: 999px; background: linear-gradient(90deg, #B4514A, #D9958E); animation: fb-slide 1.4s ease-in-out infinite; }

    .wb-fb .fb-loader { display: inline-flex; align-items: flex-end; gap: 6px; height: 40px; }
    .wb-fb .fb-loader i { display: block; width: 10px; border-radius: 4px; background: var(--wb-brand); transform-origin: bottom; animation: fb-bars 1s ease-in-out infinite; }
    .wb-fb .fb-loader i:nth-child(1) { height: 18px; }
    .wb-fb .fb-loader i:nth-child(2) { height: 30px; animation-delay: .15s; }
    .wb-fb .fb-loader i:nth-child(3) { height: 40px; animation-delay: .3s; }

    .wb-fb .fb-pages { flex: 1 1 340px; max-width: 400px; background: #fff; border: 1px solid var(--wb-border); border-radius: 16px; padding: 16px 16px 12px; display: flex; flex-direction: column; gap: 2px; }
    .wb-fb .fb-pages > b { font-size: 15px; padding: 0 4px 8px; }
    .wb-fb .fb-page { display: flex; align-items: center; gap: 12px; min-height: 40px; padding: 0 4px; }
    .wb-fb .fb-page i { width: 22px; height: 22px; border-radius: 50%; border: 2px solid #E0DAD4; flex: none; }
    .wb-fb .fb-page span { flex: 1; min-width: 0; font-size: 14px; font-weight: 500; color: var(--wb-faint); overflow-wrap: anywhere; }

    .wb-fb .fb-stage { flex: 2 1 520px; min-width: 0; display: flex; flex-direction: column; gap: 14px; }
    .wb-fb .fb-notes { display: flex; flex-wrap: wrap; gap: 12px; }
    .wb-fb .fb-note { flex: 1 1 240px; display: flex; gap: 10px; align-items: flex-start; padding: 14px 16px; border-radius: 12px; background: #fff; border: 1px solid var(--wb-border); font-size: 13px; line-height: 1.5; color: var(--wb-text-2); }
    .wb-fb .fb-note .fb-ic { margin-top: 2px; }
    .wb-fb .fb-note b { color: var(--wb-text); }

    /* ---------- The site mock (shared by both screens) ---------- */
    .wb-fb .fb-site { border-radius: 14px; overflow: hidden; border: 1px solid var(--wb-border); background: #fff; box-shadow: 0 14px 36px rgba(31, 26, 25, .08); }
    .wb-fb .fb-chrome { display: flex; align-items: center; gap: 6px; height: 32px; padding: 0 12px; background: #F4F0EC; border-bottom: 1px solid var(--wb-border); }
    .wb-fb .fb-chrome i { width: 9px; height: 9px; border-radius: 50%; flex: none; }
    .wb-fb .fb-chrome i:nth-child(1) { background: #E0A0A0; } .wb-fb .fb-chrome i:nth-child(2) { background: #E8CF8F; } .wb-fb .fb-chrome i:nth-child(3) { background: #A6D3B5; }
    .wb-fb .fb-chrome span { flex: 1; min-width: 0; margin: 0 40px; height: 18px; border-radius: 6px; background: #fff; font-size: 11px; color: var(--wb-faint); display: flex; align-items: center; justify-content: center; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    .wb-fb .fb-bar { height: 36px; background: #0E1A33; display: flex; align-items: center; justify-content: center; gap: 10px; color: #fff; font-size: 10px; font-weight: 700; letter-spacing: .06em; padding: 0 8px; overflow: hidden; white-space: nowrap; }
    .wb-fb .fb-bar em { font-style: normal; color: #F2C230; }
    .wb-fb .fb-nav { height: 44px; display: flex; align-items: center; gap: 14px; padding: 0 18px; border-bottom: 1px solid var(--wb-hairline); overflow: hidden; white-space: nowrap; }
    .wb-fb .fb-nav b { flex: 1; min-width: 0; font-family: Georgia, serif; font-size: 13px; text-transform: uppercase; overflow: hidden; text-overflow: ellipsis; }
    .wb-fb .fb-nav span { flex: 0 1 auto; min-width: 0; max-width: 96px; overflow: hidden; text-overflow: ellipsis; font-size: 10px; font-weight: 700; text-transform: uppercase; }
    .wb-fb .fb-nav span:first-of-type { color: #B08A1E; }
    .wb-fb .fb-nav .fb-nav-cta { flex: none; max-width: none; background: #F2C230; padding: 6px 10px; font-weight: 800; }
    .wb-fb .fb-hero { height: 190px; background: linear-gradient(180deg, rgba(14, 26, 51, .45), rgba(14, 26, 51, .82)), linear-gradient(120deg, #4A6A94, #1C2D4F); display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px; padding: 0 24px; text-align: center; overflow: hidden; }
    .wb-fb .fb-hero b { font-size: 20px; font-weight: 900; color: #fff; line-height: 1.1; text-transform: uppercase; overflow-wrap: anywhere; }
    .wb-fb .fb-hero span { font-size: 10.5px; color: #E8E3DD; }
    .wb-fb .fb-hero .fb-hero-cta { background: #F2C230; color: #0E1A33; font-size: 9px; font-weight: 800; padding: 7px 12px; text-transform: uppercase; }
    .wb-fb .fb-cards { padding: 18px; display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
    .wb-fb .fb-card { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
    .wb-fb .fb-card > div:not(.skl) { height: 64px; border-radius: 8px; background: linear-gradient(135deg, #4A6A94, #1C2D4F); }
    .wb-fb .fb-card:nth-child(2) > div:not(.skl) { background: linear-gradient(135deg, #7A5A8C, #3B2A4F); }
    .wb-fb .fb-card:nth-child(3) > div:not(.skl) { background: linear-gradient(135deg, #8C5A4A, #4F2A1C); }
    .wb-fb .fb-card b { font-size: 11px; overflow-wrap: anywhere; }
    .wb-fb .fb-card span { font-size: 9.5px; color: var(--wb-muted); }
    .wb-fb .skl { border-radius: 6px; background: linear-gradient(90deg, #EEE9E4 0%, #F8F5F2 50%, #EEE9E4 100%); background-size: 200% 100%; animation: fb-shimmer 1.4s linear infinite; }
    .wb-fb .fb-hero .skl { background: linear-gradient(90deg, rgba(255,255,255,.14) 0%, rgba(255,255,255,.3) 50%, rgba(255,255,255,.14) 100%); background-size: 200% 100%; }

    /* ---------- Draft ready ---------- */
    .wb-fb .fb-ready { position: relative; overflow: hidden; display: flex; flex-wrap: wrap; gap: 32px; align-items: center; padding: 36px; border-radius: 22px; background: linear-gradient(135deg, #fff 40%, #FBF0EE); border: 1px solid var(--wb-border); }
    .wb-fb .fb-confetti { position: absolute; border-radius: 2px; pointer-events: none; }
    .wb-fb .fb-ready-copy { position: relative; flex: 1 1 380px; min-width: 0; display: flex; flex-direction: column; gap: 14px; }
    .wb-fb .fb-ready-tick { width: 56px; height: 56px; border-radius: 16px; background: var(--wb-ok-bg); color: var(--wb-ok-ink); display: flex; align-items: center; justify-content: center; }
    .wb-fb .fb-ready-tick .fb-ic { width: 28px; height: 28px; stroke-width: 2.4; }
    .wb-fb h1.fb-ready-title { margin: 0; font-size: 36px; line-height: 1.05; font-weight: 900; letter-spacing: -.03em; }
    .wb-fb .fb-ready-lede { margin: 0; font-size: 16px; line-height: 1.5; color: var(--wb-text-2); max-width: 460px; }
    .wb-fb .fb-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 4px; }
    .wb-fb .fb-actions .btn { min-height: 52px; font-size: 16px; }
    .wb-fb .fb-actions .btn-primary { padding: 0 26px; box-shadow: 0 8px 20px rgba(180, 81, 74, .3); }
    .wb-fb .fb-actions .btn-outline-secondary { font-size: 14px; }
    .wb-fb .fb-lock { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--wb-text-2); }
    .wb-fb .fb-lock .fb-ic { width: 14px; height: 14px; color: var(--wb-ok-ink); }
    .wb-fb .fb-ready-site { position: relative; flex: 1 1 460px; min-width: 0; transform: rotate(1.5deg); }
    .wb-fb .fb-stats { display: flex; flex-wrap: wrap; gap: 12px; }
    .wb-fb .fb-stat { display: flex; flex-direction: column; gap: 2px; padding: 14px 16px; border-radius: 12px; background: #fff; border: 1px solid var(--wb-border); flex: 1 1 120px; }
    .wb-fb .fb-stat b { font-size: 22px; font-weight: 800; }
    .wb-fb .fb-stat span { font-size: 12.5px; color: var(--wb-muted); }
    .wb-fb .fb-todo { background: #fff; border: 1px solid var(--wb-border); border-radius: 16px; padding: 18px 20px; display: flex; flex-direction: column; gap: 6px; }
    .wb-fb .fb-todo > b { font-size: 16px; }
    .wb-fb .fb-todo-row { display: flex; align-items: center; gap: 12px; min-height: 52px; padding: 0; border-top: 1px solid var(--wb-hairline); font-size: 14px; }
    .wb-fb .fb-todo-row > i { width: 24px; height: 24px; border-radius: 50%; background: var(--wb-brand-soft); color: var(--wb-brand-ink); font-size: 12px; font-weight: 800; font-style: normal; display: flex; align-items: center; justify-content: center; flex: none; }
    .wb-fb .fb-todo-row > span { flex: 1; min-width: 0; }
    .wb-fb .fb-todo-row a { font-size: 13px; font-weight: 600; color: var(--wb-brand-ink); min-height: 44px; display: inline-flex; align-items: center; padding-left: 8px; }

    /* ---------- Failed ---------- */
    .wb-fb .fb-failed { max-width: 36rem; background: #fff; border: 1px solid var(--wb-border); border-radius: 16px; padding: 28px; display: flex; flex-direction: column; gap: 12px; align-items: flex-start; }
    .wb-fb .fb-failed h1 { margin: 0; font-size: 24px; font-weight: 800; letter-spacing: -.02em; }
    .wb-fb .fb-failed p { margin: 0; color: var(--wb-text-2); font-size: 15px; }

    @keyframes fb-slide { 0% { left: -40%; } 100% { left: 100%; } }
    @keyframes fb-bars { 0%, 100% { transform: scaleY(.45); } 50% { transform: scaleY(1); } }
    @keyframes fb-shimmer { to { background-position: -200% 0; } }

    @media (max-width: 575.98px) {
        .wb-fb h1.fb-title { font-size: 26px; }
        .wb-fb h1.fb-ready-title { font-size: 30px; }
        .wb-fb .fb-ready { padding: 24px 20px; gap: 24px; }
        .wb-fb .fb-meter { align-items: flex-start; min-width: 0; width: 100%; }
        .wb-fb .fb-pages { max-width: none; }
        .wb-fb .fb-chrome span { margin: 0 8px; }
        .wb-fb .fb-actions .btn { flex: 1 1 100%; }
        .wb-fb .fb-ready-site { transform: none; }
        .wb-fb .fb-nav .fb-nav-link { display: none; }
    }
    @media (prefers-reduced-motion: reduce) {
        .wb-fb .fb-track span, .wb-fb .fb-loader i, .wb-fb .skl { animation: none; }
        .wb-fb .fb-track span { left: 0; width: 100%; }
    }
</style>
