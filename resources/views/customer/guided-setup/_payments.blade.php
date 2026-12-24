@php
    $p = $paymentTerms;
    // Only ever pre-filled from what the owner saved or confirmed on a card; never guessed.
    $found = $cards->get('policy.deposit')?->first(fn ($c) => in_array($c->status, ['confirmed', 'edited'], true))?->value ?? [];
    $type = old('deposit_type', $p?->deposit_type ?? (isset($found['percent']) ? 'percent' : (isset($found['amount_minor']) ? 'fixed' : (($found['required'] ?? null) === false ? 'none' : ''))));
    $cancel = old('cancellation_terms', $p?->cancellation_terms ?? ($cards->get('policy.cancellation')?->first(fn ($c) => in_array($c->status, ['confirmed', 'edited'], true))?->value['text'] ?? ''));
@endphp
<div class="card" id="gs-payments">
    <div class="card-body">
        <h4 class="card-title">How you get paid @if($p)<span class="badge bg-light-success">Saved</span>@endif</h4>
        @if($p)<p class="small mb-50">{{ app(\App\Library\GuidedSetup\Finance\PaymentPreferences::class)->sentence($p) }}</p>@endif
        <details data-keep="payment-terms" @unless($p) open @endunless>
            <summary class="small mb-50">{{ $p ? 'Change my terms' : 'Set my terms' }}</summary>
            <form method="POST" action="{{ route('customer.guided-setup.payment-terms', ['session' => $setup->uid]) }}" class="row g-50">
                @csrf
                <div class="col-sm-4">
                    <label class="form-label" for="gs-deposit-type">Deposit</label>
                    <select class="form-select form-select-sm" id="gs-deposit-type" name="deposit_type" required>
                        <option value="">Choose…</option>
                        <option value="percent" @selected($type === 'percent')>A percentage</option>
                        <option value="fixed" @selected($type === 'fixed')>A fixed amount</option>
                        <option value="none" @selected($type === 'none')>No deposit</option>
                    </select>
                </div>
                <div class="col-sm-4"><label class="form-label" for="gs-deposit-percent">Percent</label><input class="form-control form-control-sm" id="gs-deposit-percent" type="number" name="deposit_percent" min="1" max="99" value="{{ old('deposit_percent', $p?->deposit_percent ?? $found['percent'] ?? '') }}"></div>
                <div class="col-sm-4"><label class="form-label" for="gs-deposit-amount">Amount ({{ $business->currency_code }})</label><input class="form-control form-control-sm" id="gs-deposit-amount" type="number" name="deposit_amount" min="0.01" step="0.01" value="{{ old('deposit_amount', ($minor = $p?->deposit_amount_minor ?? $found['amount_minor'] ?? null) === null ? '' : number_format($minor / 100, 2, '.', '')) }}"></div>
                <div class="col-sm-8">
                    <label class="form-label" for="gs-balance">Remaining balance is due</label>
                    <select class="form-select form-select-sm" id="gs-balance" name="balance_due">
                        <option value="">Choose…</option>
                        <option value="after_deposit" @selected(old('balance_due', $p?->balance_due) === 'after_deposit')>After the deposit is paid</option>
                        <option value="days_before_event" @selected(old('balance_due', $p?->balance_due) === 'days_before_event')>A number of days before the event</option>
                    </select>
                </div>
                <div class="col-sm-4"><label class="form-label" for="gs-days">Days before</label><input class="form-control form-control-sm" id="gs-days" type="number" name="balance_days_before" min="0" max="365" value="{{ old('balance_days_before', $p?->balance_days_before) }}"></div>
                <div class="col-12"><label class="form-label" for="gs-terms">Payment terms</label><textarea class="form-control form-control-sm" id="gs-terms" name="payment_terms" rows="2" maxlength="1000">{{ old('payment_terms', $p?->payment_terms) }}</textarea></div>
                <div class="col-12"><label class="form-label" for="gs-notes">Invoice notes</label><textarea class="form-control form-control-sm" id="gs-notes" name="invoice_notes" rows="2" maxlength="1000">{{ old('invoice_notes', $p?->invoice_notes) }}</textarea></div>
                <div class="col-12"><label class="form-label" for="gs-cancel">Cancellation terms</label><textarea class="form-control form-control-sm" id="gs-cancel" name="cancellation_terms" rows="2" maxlength="1500">{{ $cancel }}</textarea></div>
                <div class="col-12">
                    <label class="form-label" for="gs-tax">Tax note</label>
                    <input class="form-control form-control-sm" id="gs-tax" name="tax_note" maxlength="500" value="{{ old('tax_note', $p?->tax_note) }}" placeholder="For example: prices include sales tax">
                    <span class="small text-muted">Wording for your contract only. MotionGrove doesn't calculate or collect tax.</span>
                </div>
                <div class="col-12"><span class="small text-muted">Currency: {{ $business->currency_code }} (change it in business settings).</span></div>
                <div class="col-12"><label class="d-flex gap-50"><input type="checkbox" class="form-check-input" name="confirm" value="1" required><span>These are my terms</span></label></div>
                <div class="col-12"><button class="btn btn-primary btn-sm">Save terms</button></div>
            </form>
        </details>
    </div>
</div>
