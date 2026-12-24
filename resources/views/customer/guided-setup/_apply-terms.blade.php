@php $saved = \App\Models\BusinessPaymentPreference::query()->where('business_id', $document->business_id)->first(); @endphp
@if($saved && ! session()->has(\App\Library\ViewAs\ViewAsManager::SESSION_KEY))
    @php $draftVersion = $document->versions()->where('state', 'draft')->first(); @endphp
    <form method="POST" action="{{ route('customer.guided-setup.documents.saved-terms', [$workspaceUid, $businessUid, $document->uid]) }}" class="border rounded p-1 mb-1">
        @csrf
        <p class="dd-muted mb-50">{{ app(\App\Library\GuidedSetup\Finance\PaymentPreferences::class)->sentence($saved) }}</p>
        @if($saved->balance_due === 'days_before_event')
            <label class="dd-field">Event date <input type="date" name="event_date" required></label>
        @endif
        <input type="hidden" name="expected_lock_version" value="{{ $draftVersion?->lock_version }}">
        @if(! empty($draftVersion?->content['payment_plan']))
            <label class="dd-field"><input type="checkbox" name="replace" value="1"> Replace the payment plan already on this draft</label>
        @endif
        <button class="dd-btn" type="submit">Use my saved terms</button>
    </form>
@endif
