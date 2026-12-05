{{-- Automations V2 (contract §10, V2-D) — Internal notification form. Recipients are
     the Business owner and active members with access, never a chosen field. --}}
<template id="wf-node-form-internal_notification">
    <div class="wf-field">
        <div class="d-flex justify-content-between align-items-baseline">
            <label class="wf-field__label" for="wf-notify-message">{{ __('automations.v2.internal_notification_form.message') }}</label>
            <span class="wf-counter" data-role="wf-message-counter"></span>
        </div>
        <textarea class="form-control" id="wf-notify-message" rows="4" maxlength="255" data-field="message" placeholder="{{ __('automations.v2.internal_notification_form.placeholder') }}"></textarea>
        <x-merge-field-picker :picker="$mergeFieldPicker ?? ['groups' => [], 'extra' => []]" target='[data-field="message"]' />
        <p class="wf-help mb-0">{{ __('automations.v2.internal_notification_form.recipients') }}</p>
    </div>

    {{-- Chosen staff + channels. Left untouched (nothing selected), the step keeps notifying owner and members in-app as before. --}}
    <div class="wf-field" data-role="wf-staff-alert">
        <span class="wf-field__label">{{ __('automations.v2.internal_notification_form.staff_heading') }}</span>
        <p class="wf-help">{{ __('automations.v2.internal_notification_form.staff_help') }}</p>
        <div data-role="wf-staff-list"></div>
        <p class="wf-help" data-role="wf-staff-empty" hidden>{{ __('automations.v2.internal_notification_form.staff_none') }}</p>
        <span class="wf-field__label mt-2">{{ __('automations.v2.internal_notification_form.channels_heading') }}</span>
        <div class="d-flex flex-wrap gap-3">
            @foreach (['in_app', 'email', 'sms'] as $channel)
                <label class="d-flex align-items-center gap-1 mb-0">
                    <input type="checkbox" data-role="wf-staff-channel" value="{{ $channel }}">
                    {{ __('automations.v2.internal_notification_form.channel_' . $channel) }}
                </label>
            @endforeach
        </div>
        <p class="wf-help mb-0">{{ __('automations.v2.internal_notification_form.lead_details') }}</p>
    </div>
</template>
