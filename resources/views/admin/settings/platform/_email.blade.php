{{--
    B3 Simplified Platform Settings §5. Reads exclusively from config()
    (never env() directly in a Blade — env() returns null once
    config:cache has run) so the redisplayed values survive a cached
    config deployment. The SMTP password is never rendered back into the
    form: type=password, always blank: a blank submission preserves the
    existing password (EloquentSettingsRepository::systemEmail()).
--}}

<form class="form form-vertical" action="{{ route('admin.settings.email') }}" method="post">
    @csrf
    <input type="hidden" name="tab" value="email">

    <div class="row">
        <div class="col-md-6">
            <x-select name="driver" label="{{ __('locale.settings.method_for_sending') }}" :options="['resend' => 'Resend (API)', 'sendmail' => 'Sendmail', 'smtp' => 'SMTP']" :selected="old('driver', config('mail.default'))" data-reveals="#platform-settings-smtp-fields" data-reveal-value="smtp" />

            <div id="platform-settings-smtp-fields" @if (old('driver', config('mail.default')) !== 'smtp') class="d-none" @endif>
                <x-input name="host" label="Host" value="{{ old('host', config('mail.mailers.smtp.host')) }}" />
                <x-input name="port" label="Port" value="{{ old('port', config('mail.mailers.smtp.port')) }}" />
                <x-select name="encryption" label="Encryption" :options="['tls' => 'TLS', 'ssl' => 'SSL']" :selected="old('encryption', config('mail.mailers.smtp.encryption'))" />
                <x-input name="username" label="Username" value="{{ old('username', config('mail.mailers.smtp.username')) }}" />
                <x-input type="password" name="password" label="Password" value="" help="Leave blank to keep the current password." />
            </div>
        </div>

        <div class="col-md-6">
            @if (old('driver', config('mail.default')) === 'resend')
                <p class="text-caption">Resend is configured through the server environment; the API key is not managed here.</p>
            @endif
            <x-input type="email" name="from_email" label="{{ __('locale.settings.from_email') }}" value="{{ old('from_email', config('mail.from.address')) }}" required />
            <x-input name="from_name" label="{{ __('locale.settings.from_name') }}" value="{{ old('from_name', config('mail.from.name')) }}" required />
        </div>
    </div>

    <button type="submit" class="btn btn-primary mb-1">
        <x-ds-icon name="save" size="16" /> {{ __('locale.buttons.save') }}
    </button>
</form>

<hr>

<h6 class="text-section-heading">Send test email</h6>
<p class="text-caption">Sends a short message using the mail configuration currently saved above.</p>
<form class="form form-inline d-flex gap-2 align-items-start" action="{{ route('admin.settings.email.test') }}" method="post">
    @csrf
    <div class="flex-grow-1" style="max-width: 320px;">
        <x-input type="email" name="email" placeholder="you@example.com" />
    </div>
    <x-button type="submit" variant="outline">Send test email</x-button>
</form>

<p class="text-caption mt-3">
    <a href="{{ route('admin.email-templates.index') }}">{{ __('locale.menu.Email Templates') }} &rarr;</a>
</p>

<hr>

@php
    $staffAlertSender = app(\App\Library\Messaging\PlatformStaffAlertSender::class);
    $staffAlertOptions = $staffAlertSender->optionsFor((int) auth()->id());
    $staffAlertByo = $staffAlertSender->byoOptions();
    $staffAlertSelected = $staffAlertSender->selectedByoChannelId() !== null
        ? 'byo:' . $staffAlertSender->selectedByoChannelId()
        : ($staffAlertSender->selectedNumberId() !== null ? 'managed:' . $staffAlertSender->selectedNumberId() : null);
@endphp
<h6 class="text-section-heading">Staff alert SMS number</h6>
<p class="text-caption">
    Every business sends its Notify-your-team text alerts from this one number, chosen from your active SMS numbers (MotionGrove-managed, or an agency's connected Telnyx number such as Photo Booth).
    Only you can change it. If it is missing or unavailable, the text is recorded as failed and email and in-app alerts still go out.
    Staff alert emails use the system sender above, the same one as account verification emails.
</p>
<form class="form form-inline d-flex gap-2 align-items-start" action="{{ route('admin.platform-owner.staff-alert-sms-sender.save') }}" method="post">
    @csrf
    <input type="hidden" name="tab" value="email">
    <select name="number_id" class="form-select" style="max-width: 320px;" required>
        <option value="">Choose a number</option>
        @foreach ($staffAlertOptions as $option)
            <option value="managed:{{ $option->id }}" @selected($staffAlertSelected === 'managed:' . $option->id)>{{ $option->phone_number }}</option>
        @endforeach
        @foreach ($staffAlertByo as $option)
            <option value="byo:{{ $option->id }}" @selected($staffAlertSelected === 'byo:' . $option->id)>{{ $option->sender_number }} (Telnyx connection · {{ $staffAlertSender->ownBusinessOf($option)?->name }})</option>
        @endforeach
    </select>
    <x-button type="submit" variant="outline">Save number</x-button>
</form>
@error('number_id')<div class="invalid-feedback d-block text-caption">{{ $message }}</div>@enderror
