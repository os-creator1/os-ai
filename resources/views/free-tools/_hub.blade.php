{{-- The "Free tools hub (main site)" board. Receives: $tools (url per tool slug). Wrapped in .lp by the caller. --}}
<div class="wrap" style="padding-top:56px;padding-bottom:72px;display:flex;flex-direction:column;gap:32px">
<div style="display:flex;flex-direction:column;gap:14px;max-width:760px">
    <span class="eyebrow">Free tools for photo booth owners</span>
    <h1>Find out what's holding your bookings back.</h1>
    <p class="lead">One instant check you can do now, and two reviews Matt prepares for you personally. All free. No commitment.</p>
</div>
<div class="tools3">
    <div class="tc" id="booking-check"><span class="kind k-i">Instant · about 2 minutes</span><h3>Booking check</h3><p>What's getting in the way of more bookings?</p><p class="cap">Answer five short questions. See your result on screen straight away, with one fix and a free tool to make it.</p>
        <div style="display:flex;flex-direction:column;gap:6px;font-size:15.5px;color:#2E2826"><b style="font-size:12.5px;letter-spacing:.07em;text-transform:uppercase;color:#6B625E">You get</b><span>Our read on what to fix first</span><span>One action for this week</span><span>A matching tool, ready to use</span></div>
        <a class="cta" href="{{ $tools['booking-check'] }}">Check my bookings</a></div>
    <div class="tc" id="local-search-review"><span class="kind k-m">Prepared by Matt · sent by email</span><h3>Local search review</h3><p>Can a planner find your booth?</p><p class="cap">Matt searches the way your customer would and reviews one city, one event type, and one booking page.</p>
        <div style="display:flex;flex-direction:column;gap:6px;font-size:15.5px;color:#2E2826"><b style="font-size:12.5px;letter-spacing:.07em;text-transform:uppercase;color:#6B625E">You get</b><span>What a planner sees for that search</span><span>How well your page answers it</span><span>One specific change to try</span></div>
        <a class="cta" href="{{ $tools['local-search-review'] }}">Request a local search review</a></div>
    <div class="tc" id="google-ads-review"><span class="kind k-m">Prepared by Matt · for current advertisers</span><h3>Google Ads review</h3><p>Already running Google Ads?</p><p class="cap">Send Matt a report from your account. He reviews your search terms, spend, and recorded conversions.</p>
        <div style="display:flex;flex-direction:column;gap:6px;font-size:15.5px;color:#2E2826"><b style="font-size:12.5px;letter-spacing:.07em;text-transform:uppercase;color:#6B625E">You get</b><span>Search terms worth keeping or cutting</span><span>Whether conversions are recorded properly</span><span>One change to make first</span></div>
        <a class="cta" href="{{ $tools['google-ads-review'] }}">Request an ads review</a></div>
</div>
<p class="terms"><span>Instant tools show your result on the page. Reviews are done by a person, so they arrive by email rather than instantly. Nothing here shows automated rankings or scores.</span></p>
</div>
