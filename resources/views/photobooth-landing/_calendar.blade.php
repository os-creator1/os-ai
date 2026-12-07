{{--
    The landing page's bottom booking section (#book): the SAME date-first embedded scheduler as getmotiongrove.com/photobooth#book,
    driven by the agency's own booking type (see Library\FreeTools\AgencyCalendar). Rendered once, below both layouts, so its element
    ids exist a single time. Dates come first; contact details are asked only after a time is chosen.
    Receives: $calendar (the AgencySiteBookingService::embed() payload).
--}}
@include('public.booking._scheduler-styles')
{{-- The scheduler's step CSS (.js .pb-app[data-step=...]) only hides the other steps when <html> carries .js, as on /book/{uuid} and the marketing layout. --}}
<script>document.documentElement.classList.add('js');</script>
<section class="wrap" id="book" aria-labelledby="book-h" style="padding-top:8px;padding-bottom:72px"@if (! empty($hidden)) hidden @endif>
    <div class="cal-card">
        <div class="cal-head">
            <span class="eyebrow">Free consultation · {{ (int) $calendar['config']['durationMinutes'] }} minutes</span>
            <h2 id="book-h">Pick a time that suits you.</h2>
            <p class="lead">Choose a date, then a time. We’ll ask for your details once you’ve picked.</p>
        </div>
        @include('agency-site.booking-embed', ['embed' => $calendar, 'singleName' => ! empty($singleName)])
    </div>
</section>
@include('public.booking._scheduler-script')
