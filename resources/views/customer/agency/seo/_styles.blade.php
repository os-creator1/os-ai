{{-- Built from docs/seo/prototype/client-seo-prototype.html and the MotionGrove theme tokens. Scoped to .mgseo. --}}
<style>
.mgseo{color-scheme:light;--bg:#F6F4F1;--card:#FFFFFF;--card2:#FBF9F7;--line:#E9E4DF;--line2:#F0EBE6;--ink:#1F1A19;--ink2:#4A4340;--mute:#6B625E;--faint:#9A918B;--red:#B4514A;--redh:#A34840;--redd:#8F3B35;--redbg:#FBF0EE;--redln:#F0D3CF;--grn:#17693F;--grnbg:#E3F3EA;--amb:#7A4A05;--ambbg:#FDF1DC;--blu:#1F5682;--blubg:#E4EEF6;--org:#A4520E;--orgbg:#FCE9D9;--gry:#F1EDE9;--side:#FFFFFF;--down:#B03A2E;--danger:#A3352A;--map:#EDE9E2;--water:#CFE0EA;--road:#FFFFFF;--road2:#FFFFFF;--maplbl:#8A817C;--waterlbl:#6E93AB;--serpbg:#FFFFFF;--serpt:#1A0DAB;--serpu:#202124;--serpu2:#4D5156;--serpd:#4D5156;--scrim:rgba(20,15,14,.38);--shadow:0 1px 2px rgba(31,26,25,.05);color:var(--ink);font-size:14.5px;line-height:1.5;display:flex;flex-direction:column;gap:18px;padding-bottom:90px}
.dark-layout .mgseo{color-scheme:dark;--bg:#121212;--card:#1C1C1E;--card2:#18181A;--line:#323236;--line2:#27272A;--ink:#F2F2F3;--ink2:#CBCBD0;--mute:#9B9BA1;--faint:#75757B;--red:#B4514A;--redh:#C25C55;--redd:#F0938B;--redbg:#35201F;--redln:#5C3431;--grn:#7FD1AE;--grnbg:#183326;--amb:#F2C46D;--ambbg:#3A2F14;--blu:#9CC4E8;--blubg:#1B2A38;--org:#F5A35B;--orgbg:#3A2816;--gry:#2A2A2D;--side:#161618;--down:#F09085;--danger:#F09085;--map:#1E1E20;--water:#1B2733;--road:#3A3A3E;--road2:#2C2C30;--maplbl:#77777D;--waterlbl:#5C7A8C;--serpbg:#202124;--serpt:#8AB4F8;--serpu:#BDC1C6;--serpu2:#9AA0A6;--serpd:#BDC1C6;--scrim:rgba(0,0,0,.55);--shadow:0 1px 2px rgba(31,26,25,.05)}
html.mocha-layout .mgseo{color-scheme:dark;--bg:#171312;--card:#211B19;--card2:#1C1715;--line:#3A302D;--line2:#2E2624;--ink:#F3EEEA;--ink2:#CFC6C0;--mute:#A39A94;--faint:#7E7570;--red:#B4514A;--redh:#C25C55;--redd:#E59A93;--redbg:#3A2421;--redln:#5A3330;--grn:#7FD1AE;--grnbg:#1D3328;--amb:#F2C46D;--ambbg:#3A2D16;--blu:#9CC4E8;--blubg:#1C2A36;--org:#F5A35B;--orgbg:#3A2717;--gry:#2C2523;--side:#1C1715;--down:#F09085;--danger:#F09085;--map:#231E1B;--water:#1E2C36;--road:#3A302D;--road2:#2E2624;--maplbl:#7E7570;--waterlbl:#5C7A8C;--serpbg:#202124;--serpt:#8AB4F8;--serpu:#BDC1C6;--serpu2:#9AA0A6;--serpd:#BDC1C6;--scrim:rgba(10,6,5,.55);--shadow:0 1px 2px rgba(31,26,25,.05)}
.mgseo *{box-sizing:border-box;min-width:0}
.mgseo h1,.mgseo h2,.mgseo h3,.mgseo h4,.mgseo b,.mgseo strong,.mgseo table{color:var(--ink)}
.mgseo th{color:var(--mute)}.mgseo table{margin:0}.mgseo .table>:not(caption)>*>*{background:transparent}
.mgseo a{color:inherit;text-decoration:none}
.mgseo button,.mgseo input,.mgseo select,.mgseo textarea{font:inherit;color:inherit}
.mgseo button{cursor:pointer}
.mgseo :focus-visible{outline:2px solid var(--red);outline-offset:2px}
.mgseo svg.i{width:16px;height:16px;flex:none;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.mgseo h1{margin:0;font-size:28px;line-height:1.1;font-weight:800;letter-spacing:-.02em}
.mgseo h2{margin:0;font-size:16.5px;font-weight:700}
.mgseo h3{margin:0;font-size:14.5px;font-weight:700}
.mgseo .mut{color:var(--mute)}
.mgseo .sm{font-size:13px}
.mgseo .xs{font-size:12.5px}
.mgseo .mgrow{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.mgseo .sp{flex:1}
.mgseo .ph{display:flex;align-items:flex-end;gap:14px;flex-wrap:wrap}
.mgseo .ph>div:first-child{flex:1 1 320px;display:flex;flex-direction:column;gap:5px}
.mgseo .card{background:var(--card);border:1px solid var(--line);border-radius:14px;box-shadow:var(--shadow)}
.mgseo .pad{padding:16px 18px}
.mgseo .ch{display:flex;align-items:center;gap:10px;padding:14px 18px;border-bottom:1px solid var(--line2)}
.mgseo .btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:38px;padding:0 14px;border-radius:9px;border:1px solid var(--line);background:var(--card);font-size:14px;font-weight:600;white-space:nowrap;color:var(--ink)}
.mgseo .btn:hover{border-color:var(--faint)}
.mgseo .btn.p{background:#B4514A;border-color:#B4514A;color:#FFF}
.mgseo .btn.p:hover{background:#A34840}
.mgseo .btn.g{background:#1F8A55;border-color:#1F8A55;color:#FFF}
.mgseo .btn.q{border-color:transparent;background:transparent}
.mgseo .btn.q:hover{background:var(--gry)}
.mgseo .btn.d{color:var(--danger);border-color:var(--redln)}
.mgseo .btn.s{min-height:32px;padding:0 10px;font-size:13px;border-radius:8px}
.mgseo .btn[disabled]{opacity:.45;cursor:not-allowed}
.mgseo .ib{width:34px;height:34px;padding:0}
.mgseo .pill{display:inline-flex;align-items:center;gap:5px;height:22px;padding:0 8px;border-radius:999px;font-size:12px;font-weight:700;white-space:nowrap;background:var(--gry);color:var(--ink2)}
.mgseo .pill.g{background:var(--grnbg);color:var(--grn)}
.mgseo .pill.a{background:var(--ambbg);color:var(--amb)}
.mgseo .pill.r{background:var(--redbg);color:var(--redd)}
.mgseo .pill.b{background:var(--blubg);color:var(--blu)}
.mgseo .pill.o{background:var(--orgbg);color:var(--org)}
.mgseo .dot{width:8px;height:8px;border-radius:50%;flex:none;display:inline-block}
.mgseo .seg{display:inline-flex;padding:3px;border-radius:10px;background:var(--gry);gap:2px;flex-wrap:wrap}
.mgseo .seg button{border:0;background:transparent;height:32px;padding:0 11px;border-radius:8px;font-size:13.5px;font-weight:600;color:var(--mute);white-space:nowrap}
.mgseo .seg button.on{background:var(--card);color:var(--ink);box-shadow:0 1px 3px rgba(31,26,25,.12)}
.mgseo .tabs{display:flex;gap:22px;border-bottom:1px solid var(--line);overflow-x:auto;scrollbar-width:none}
.mgseo .tabs a{flex:none;padding:11px 0;font-size:14.5px;font-weight:600;color:var(--mute);border-bottom:2px solid transparent;margin-bottom:-1px;white-space:nowrap}
.mgseo .tabs a.on{color:var(--redd);border-color:var(--red)}
.mgseo .chips{display:flex;gap:6px;flex-wrap:wrap}
.mgseo .chip{display:inline-flex;align-items:center;gap:6px;height:32px;padding:0 12px;border-radius:16px;border:1px solid var(--line);background:var(--card);font-size:13.5px;font-weight:600;color:var(--ink2);white-space:nowrap}
.mgseo .chip.on{background:var(--ink);color:var(--bg);border-color:var(--ink)}
.mgseo .chip i{font-style:normal;font-size:12px;opacity:.7}
.mgseo .in{height:38px;border-radius:9px;border:1px solid var(--line);background:var(--card);padding:0 11px;font-size:14px;display:inline-flex;align-items:center;gap:8px}
.mgseo input.in,.mgseo select.in,.mgseo textarea.in{font-size:15px}
.mgseo textarea.in{height:auto;padding:10px 12px;width:100%;line-height:1.5;resize:vertical}
.mgseo .av{width:30px;height:30px;border-radius:8px;flex:none;display:inline-flex;align-items:center;justify-content:center;font-size:11.5px;font-weight:800;color:#FFF}
.mgseo .av.l{width:46px;height:46px;border-radius:12px;font-size:16px}
.mgseo .scroll{overflow-x:auto}
.mgseo table{width:100%;border-collapse:collapse;font-size:13.5px}
.mgseo th{text-align:left;font-size:12px;font-weight:700;color:var(--mute);padding:10px 12px;border-bottom:1px solid var(--line);white-space:nowrap;background:var(--card2)}
.mgseo th.s{cursor:pointer}
.mgseo th.s:hover{color:var(--ink)}
.mgseo td{padding:11px 12px;border-bottom:1px solid var(--line2);vertical-align:middle;white-space:nowrap}
.mgseo tr.hov:hover td{background:var(--card2)}
.mgseo td.num,.mgseo th.num{text-align:right;font-variant-numeric:tabular-nums}
.mgseo .cb{width:18px;height:18px;accent-color:#B4514A;cursor:pointer}
.mgseo .up{color:var(--grn);font-weight:700}
.mgseo .dn{color:var(--down);font-weight:700}
.mgseo .kpis{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}
.mgseo .kpi{padding:14px 16px;border-left:1px solid var(--line2);display:flex;flex-direction:column;gap:2px}
.mgseo .kpi:first-child{border-left:0}
.mgseo .kpi b{font-size:24px;font-weight:800;letter-spacing:-.02em;font-variant-numeric:tabular-nums;line-height:1.15}
.mgseo .kpi span{font-size:13px;color:var(--mute)}
.mgseo .kpi.hot b{color:var(--redd)}
.mgseo .g2{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:18px;align-items:start}
.mgseo .g3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.mgseo .list>*{border-top:1px solid var(--line2)}
.mgseo .list>*:first-child{border-top:0}
.mgseo .chk{display:flex;align-items:center;gap:10px;padding:9px 18px;font-size:14px}
.mgseo .chk[data-authorization],.mgseo .chk[data-connection]{flex-wrap:wrap}
.mgseo .chk[data-authorization]>.sp,.mgseo .chk[data-connection]>.sp{flex:1 1 240px;min-width:0}
.mgseo select[data-handling-filter]{width:auto;flex:0 1 auto;max-width:100%}
.mgseo .chk .ok{width:20px;height:20px;border-radius:50%;background:var(--grnbg);color:var(--grn);display:flex;align-items:center;justify-content:center;flex:none}
.mgseo .bar{height:8px;border-radius:4px;background:var(--gry);overflow:hidden}
.mgseo .bar i{display:block;height:100%;border-radius:4px;background:var(--red)}
.mgseo .hb{display:grid;grid-template-columns:120px minmax(0,1fr) 34px;gap:10px;align-items:center;font-size:13.5px}
.mgseo table.est{width:100%}.mgseo table.est td{white-space:normal}.mgseo table.est td.num{white-space:nowrap}
.mgseo circle.chdot{fill:var(--red);stroke:var(--card)}.mgseo circle.gdot{stroke:var(--card)}
.mgseo .note{font-size:12.5px;color:var(--faint)}
.mgseo .empty{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:48px 20px;text-align:center}
.mgseo .empty .e{width:56px;height:56px;border-radius:50%;background:var(--grnbg);color:var(--grn);display:flex;align-items:center;justify-content:center}
.mgseo .sk{background:linear-gradient(90deg,var(--gry),var(--line2),var(--gry));background-size:200% 100%;border-radius:8px;animation:mgsk 1.2s linear infinite}
@@keyframes mgsk{to{background-position:-200% 0}}
@@media(prefers-reduced-motion:reduce){.mgseo .sk{animation:none}
.mgseo *{transition:none!important}}
.mgseo .banner{display:flex;align-items:center;gap:12px;padding:12px 16px;border-radius:12px;font-size:14px;flex-wrap:wrap}
.mgseo .banner.a{background:var(--ambbg);color:var(--amb)}
.mgseo .banner.r{background:var(--redbg);color:var(--redd)}
.mgseo .banner.g{background:var(--grnbg);color:var(--grn)}
.mgseo .banner.b{background:var(--blubg);color:var(--blu)}
.mgseo .banner b{color:inherit}
.mgseo .banner>svg{flex:none}
.mgseo .banner>span{flex:1 1 0;min-width:180px}
.mgseo .backq{display:none!important;align-self:flex-start}
.mgseo .aq{display:grid;grid-template-columns:minmax(300px,400px) minmax(0,1fr);gap:0;min-height:640px;overflow:hidden}
.mgseo .aql{border-right:1px solid var(--line);display:flex;flex-direction:column;min-height:0}
.mgseo .ai{display:grid;grid-template-columns:22px minmax(0,1fr);gap:10px;padding:12px 14px;border-top:1px solid var(--line2);cursor:pointer;align-items:start}
.mgseo .ai:first-child{border-top:0}
.mgseo .ai:hover{background:var(--card2)}
.mgseo .ai.on{background:var(--redbg);box-shadow:inset 3px 0 0 #B4514A}
.mgseo .ai.done{opacity:.55}
.mgseo .ai b{font-size:14px;font-weight:700;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mgseo .ai .m{display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:12.5px;color:var(--mute);margin-top:3px}
.mgseo .aqd{padding:20px 24px;display:flex;flex-direction:column;gap:16px;min-height:0;overflow:auto}
.mgseo .cmp{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}
.mgseo .cmp>div{border:1px solid var(--line);border-radius:12px;padding:12px 14px;display:flex;flex-direction:column;gap:6px}
.mgseo .cmp>div.new{border-color:#B4514A;background:var(--redbg)}
.mgseo .cmp small{font-size:11.5px;font-weight:800;letter-spacing:.06em;color:var(--mute)}
.mgseo .cmp .new small{color:var(--redd)}
.mgseo .serp{border:1px solid var(--line);border-radius:12px;padding:14px 16px;background:var(--serpbg);font-family:Arial,sans-serif}
.mgseo .serp .u{font-size:12.5px;color:var(--serpu);display:flex;align-items:center;gap:8px}
.mgseo .serp .t{font-size:19px;color:var(--serpt);margin:4px 0 2px;line-height:1.3}
.mgseo .serp .d{font-size:13.5px;color:var(--serpd);line-height:1.5}
.mgseo .why{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}
.mgseo .why>div{background:var(--card2);border-radius:12px;padding:12px 14px;font-size:14px}
.mgseo .why h3{font-size:12.5px;color:var(--mute);margin-bottom:4px}
.mgseo .acts{display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding-top:14px;border-top:1px solid var(--line2)}
.mgseo .kbd{display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 4px;border-radius:4px;border:1px solid var(--line);font-size:10.5px;font-weight:700;color:var(--mute);margin-left:4px}
.mgseo .btn.p .kbd,.mgseo .btn.g .kbd{border-color:rgba(255,255,255,.4);color:rgba(255,255,255,.85)}
.mgseo .bulk{position:fixed;left:50%;bottom:20px;transform:translateX(-50%);z-index:40;background:#1F1A19;color:#FFF;border-radius:14px;padding:10px 12px 10px 18px;display:flex;align-items:center;gap:12px;box-shadow:0 18px 40px rgba(0,0,0,.28);width:min(760px,calc(100% - 32px));flex-wrap:wrap}
.mgseo .bulk .btn{border-color:rgba(255,255,255,.2);background:transparent;color:#FFF}
.mgseo .bulk .btn.p{background:#B4514A;border-color:#B4514A}
.mgseo .scrim{position:fixed;inset:0;background:rgba(20,15,14,.38);z-index:50}
.mgseo .drw{position:fixed;top:0;right:0;bottom:0;width:min(560px,100%);background:var(--card);z-index:51;display:flex;flex-direction:column;box-shadow:-20px 0 40px rgba(0,0,0,.18)}
.mgseo .drw .dh{display:flex;align-items:center;gap:10px;padding:16px 20px;border-bottom:1px solid var(--line)}
.mgseo .drw .db{flex:1;overflow:auto;padding:18px 20px;display:flex;flex-direction:column;gap:14px}
.mgseo .drw .df{display:flex;gap:8px;padding:14px 20px;border-top:1px solid var(--line);flex-wrap:wrap}
.mgseo .modal{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);width:min(460px,calc(100% - 32px));background:var(--card);border-radius:16px;z-index:51;padding:22px;display:flex;flex-direction:column;gap:12px;box-shadow:0 30px 60px rgba(0,0,0,.25)}
.mgseo .toast{position:fixed;left:50%;bottom:90px;transform:translateX(-50%);background:#1F1A19;color:#FFF;padding:11px 16px;border-radius:12px;z-index:60;display:flex;align-items:center;gap:10px;font-size:14px;box-shadow:0 10px 30px rgba(0,0,0,.25);max-width:calc(100% - 32px)}
.mgseo .toast button{border:0;background:transparent;color:#F6D27A;font-weight:700}
.mgseo .tg{position:relative;width:40px;height:23px;flex:none;appearance:none;-webkit-appearance:none;border-radius:12px;background:var(--line);cursor:pointer;margin:0;transition:background .15s}
.mgseo .tg::after{content:"";position:absolute;top:3px;left:3px;width:17px;height:17px;border-radius:50%;background:#FFF;transition:left .15s;box-shadow:0 1px 2px rgba(0,0,0,.2)}
.mgseo .tg:checked{background:#B4514A}
.mgseo .tg:checked::after{left:20px}
.mgseo .set{display:flex;align-items:center;gap:14px;padding:14px 18px;border-top:1px solid var(--line2)}
.mgseo .set:first-child{border-top:0}
.mgseo .set>div{flex:1;display:flex;flex-direction:column;gap:2px}
.mgseo .set b{font-size:14.5px;font-weight:600}
.mgseo .mx td{white-space:normal}
.mgseo .mx input[type=radio]{width:18px;height:18px;accent-color:#B4514A;cursor:pointer}
.mgseo .cal{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));border-top:1px solid var(--line2)}
.mgseo .cal>div{min-height:104px;border-right:1px solid var(--line2);border-bottom:1px solid var(--line2);padding:6px;display:flex;flex-direction:column;gap:4px}
.mgseo .cal>div:nth-child(7n){border-right:0}
.mgseo .cal .dn{font-size:12.5px;font-weight:700;color:var(--mute);background:none}
.mgseo .cal .hd{min-height:0;padding:8px;font-size:12px;font-weight:700;color:var(--mute);background:var(--card2)}
.mgseo .ci{display:flex;align-items:center;gap:5px;font-size:12px;font-weight:600;padding:3px 6px;border-radius:6px;border:0;text-align:left;width:100%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer}
.mgseo .ci.gbp{background:var(--blubg);color:var(--blu)}
.mgseo .ci.art{background:var(--redbg);color:var(--redd)}
.mgseo .ci.cs{background:var(--ambbg);color:var(--amb)}
.mgseo .ci.ph{background:var(--grnbg);color:var(--grn)}
.mgseo .ci.sv{background:var(--gry);color:var(--ink2)}
.mgseo .ci.loc{background:var(--orgbg);color:var(--org)}
.mgseo .mapw{position:relative;border-radius:12px;overflow:hidden;border:1px solid var(--line);background:var(--map)}
.mgseo .mapw svg{display:block;width:100%;height:auto}
.mgseo .gp{cursor:pointer}
.mgseo .gp:hover circle{stroke:#1F1A19;stroke-width:2}
.mgseo .legend{display:flex;gap:12px;flex-wrap:wrap;font-size:12.5px;color:var(--mute)}
.mgseo .legend span{display:inline-flex;align-items:center;gap:5px}
.mgseo .tl{display:flex;flex-direction:column}
.mgseo .tli{display:grid;grid-template-columns:28px minmax(0,1fr);gap:12px;position:relative;padding-bottom:16px}
.mgseo .tli::before{content:"";position:absolute;left:13px;top:28px;bottom:0;width:2px;background:var(--line2)}
.mgseo .tli:last-child::before{display:none}
.mgseo .tli .d{width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center}
.mgseo .wcol{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px}
.mgseo .wc{background:var(--card2);border-radius:12px;padding:12px;display:flex;flex-direction:column;gap:8px}
.mgseo .wc h3{display:flex;align-items:center;gap:7px;font-size:13px}
.mgseo .wc .it{background:var(--card);border:1px solid var(--line2);border-radius:9px;padding:8px 10px;font-size:13px;line-height:1.35}
.mgseo .wc .it small{display:block;color:var(--mute);font-size:12px;margin-top:2px}
.mgseo .paper{background:#FFF;color:#1F1A19;border-radius:6px;box-shadow:0 10px 30px rgba(0,0,0,.12);padding:34px 38px;max-width:720px;margin:0 auto;display:flex;flex-direction:column;gap:18px}
.mgseo .paper .rk{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.mgseo .paper .rk div{background:#F6F4F1;border-radius:10px;padding:12px}
.mgseo .paper .rk b{font-size:22px;font-weight:800;display:block}
.mgseo .paper .rk span{font-size:12.5px;color:#6B625E}
@@media(max-width:1180px){.mgseo .kpis{grid-template-columns:repeat(3,minmax(0,1fr))}
.mgseo .kpi:nth-child(4){border-left:0}
.mgseo .kpi:nth-child(n+4){border-top:1px solid var(--line2)}
.mgseo .wcol{grid-template-columns:repeat(2,minmax(0,1fr))}}
@@media(max-width:980px){.mgseo .g2{grid-template-columns:minmax(0,1fr)}
.mgseo .aq{grid-template-columns:minmax(0,1fr)}
.mgseo .aql{border-right:0;border-bottom:1px solid var(--line)}
.mgseo .aq.det .aql{display:none}
.mgseo .aq .backq{display:inline-flex!important}
.mgseo .aq:not(.det) .aqd{display:none}
.mgseo .g3{grid-template-columns:minmax(0,1fr)}}
@@media(max-width:860px){.mgseo .bulk{bottom:76px}
.mgseo .toast{bottom:150px}}
@@media(max-width:640px){.mgseo .hint{display:none!important}
.mgseo .rv{width:100%}
.mgseo h1{font-size:24px}
.mgseo .kpis{grid-template-columns:repeat(2,minmax(0,1fr))}
.mgseo .kpi{border-left:0!important;border-top:1px solid var(--line2)}
.mgseo .kpi:nth-child(-n+2){border-top:0}
.mgseo .kpi:nth-child(even){border-left:1px solid var(--line2)!important}
.mgseo .cmp,.mgseo .why{grid-template-columns:minmax(0,1fr)}
.mgseo .wcol{grid-template-columns:minmax(0,1fr)}
.mgseo .cal>div{min-height:64px}
.mgseo .cal .ci span{display:none}
.mgseo .paper{padding:20px}
.mgseo .paper .rk{grid-template-columns:repeat(2,minmax(0,1fr))}
.mgseo .hb{grid-template-columns:96px minmax(0,1fr) 30px}}
.mgseo .card{margin:0;background:var(--card);color:var(--ink)}
@@media(min-width:1181px){.mgseo .kpi:nth-child(6n+1){border-left:0}.mgseo .kpi:nth-child(n+7){border-top:1px solid var(--line2)}}
.mgseo .kpi b{color:var(--ink)}.mgseo .kpi.hot b{color:var(--redd)}
.mgseo .seg a{display:inline-flex;align-items:center;height:32px;padding:0 11px;border-radius:8px;font-size:13.5px;font-weight:600;color:var(--mute)}
.mgseo .seg a.on{background:var(--card);color:var(--ink);box-shadow:0 1px 3px rgba(31,26,25,.12)}
.mgseo a.chip.on,.mgseo button.chip.on{background:var(--ink);color:var(--bg)}
.mgseo .in{color:var(--ink)}.mgseo select.in option{background:var(--card);color:var(--ink)}
.mgseo tr.attn td:first-child{box-shadow:inset 3px 0 0 #C2463B}
.mgseo [hidden]{display:none!important}
.mgseo .ring{width:46px;height:46px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:var(--ink);background:conic-gradient(var(--rc) calc(var(--v)*1%),var(--gry) 0);position:relative;flex:none}
.mgseo .ring::before{content:"";position:absolute;inset:5px;border-radius:50%;background:var(--card)}.mgseo .ring i{position:relative;font-style:normal}
</style>
