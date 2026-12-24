@php $saved = \App\Models\BusinessPaymentPreference::query()->where('business_id', $document->business_id)->first(); @endphp
@if($saved)
    <form method="POST" action="{{ route('customer.guided-setup.documents.saved-terms', [$workspaceUid, $businessUid, $document->uid]) }}" class="border rounded p-1 mb-1">
        @csrf
        <p class="dd-muted mb-50">{{ app(\App\Library\GuidedSetup\Finance\PaymentPreferences::class)->sentence($saved) }}</p>
        @if($saved->balance_due === 'days_before_event')
            <label class="dd-field">Event date <input type="date" name="event_date" required></label>
        @endif
        <button class="dd-btn" type="submit">Use my saved terms</button>
    </form>
@endif
