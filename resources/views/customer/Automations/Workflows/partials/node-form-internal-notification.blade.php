{{-- Automations V2 (contract §10, V2-D) — "Notify your team" step editor. Recipients are the Business owner and
     active members with access, never a chosen field. The message is an editable surface with inline merge-field
     chips; the canonical `{{group.key}}` text is kept in the hidden textarea [data-field="message"], which is what
     save reads, so the saved syntax and the 255-character limit are unchanged. --}}
<template id="wf-node-form-internal_notification">
    <div class="wf-notify" data-role="wf-notify">
        <section class="wf-notify__section" aria-labelledby="wf-notify-message-label">
            <div class="wf-notify__row">
                <span class="wf-notify__label" id="wf-notify-message-label">{{ __('automations.v2.internal_notification_form.message') }}</span>
                <span class="wf-counter wf-notify__counter" data-role="wf-message-counter" aria-live="polite"></span>
            </div>
            <div class="wf-notify__editor" data-role="wf-notify-editor">
                <div class="wf-notify__text" data-role="wf-notify-text" contenteditable="true" role="textbox" aria-multiline="true"
                     aria-labelledby="wf-notify-message-label" data-placeholder="{{ __('automations.v2.internal_notification_form.placeholder') }}" spellcheck="true"></div>
                <textarea class="d-none" id="wf-notify-message" maxlength="255" data-field="message" tabindex="-1" aria-hidden="true"></textarea>
                <div class="wf-notify__toolbar">
                    <x-merge-field-picker :picker="$mergeFieldPicker ?? ['groups' => [], 'extra' => []]" target="[data-merge-none]" :label="__('automations.v2.internal_notification_form.insert_field')" />
                    <span class="wf-notify__hint">{{ __('automations.v2.internal_notification_form.lead_details_short') }}</span>
                </div>
            </div>
            <div class="wf-notify__included" data-role="wf-notify-included">
                <span class="wf-notify__muted">{{ __('automations.v2.internal_notification_form.always_included') }}</span>
                <span class="wf-notify__inc">{{ __('automations.v2.internal_notification_form.included_name') }}</span>
                <span class="wf-notify__inc">{{ __('automations.v2.internal_notification_form.included_phone') }}</span>
                <span class="wf-notify__inc">{{ __('automations.v2.internal_notification_form.included_email') }}</span>
                <span class="wf-notify__inc">{{ __('automations.v2.internal_notification_form.included_event') }}</span>
            </div>
        </section>

        <section class="wf-notify__section" data-role="wf-staff-alert" aria-labelledby="wf-notify-channels-label">
            <span class="wf-notify__label" id="wf-notify-channels-label">{{ __('automations.v2.internal_notification_form.channels_heading') }}</span>
            <div class="wf-notify__channels" role="group" aria-labelledby="wf-notify-channels-label">
                @foreach ([
                    'in_app' => '<rect x="4" y="4" width="16" height="16" rx="4"></rect><path d="M4 9h16"></path>',
                    'email' => '<rect x="3.5" y="5.5" width="17" height="13" rx="2"></rect><path d="M4 7l8 6 8-6"></path>',
                    'sms' => '<path d="M4 5h16v11H9l-5 4z"></path>',
                ] as $channel => $glyph)
                    <label class="wf-notify__channel" data-channel="{{ $channel }}">
                        <input type="checkbox" class="wf-notify__sr" data-role="wf-staff-channel" value="{{ $channel }}">
                        <span class="wf-notify__check" aria-hidden="true"><svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"></path></svg></span>
                        <svg class="wf-notify__channel-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $glyph !!}</svg>
                        <span>{{ __('automations.v2.internal_notification_form.card_' . $channel) }}</span>
                    </label>
                @endforeach
            </div>
            <p class="wf-notify__note" data-role="wf-notify-sms-note" hidden>{{ __('automations.v2.internal_notification_form.sms_note') }}</p>
        </section>

        <section class="wf-notify__section" aria-labelledby="wf-notify-who-label">
            <span class="wf-notify__label" id="wf-notify-who-label">{{ __('automations.v2.internal_notification_form.staff_heading') }}</span>
            <div class="wf-notify__people" data-role="wf-staff-list" role="group" aria-labelledby="wf-notify-who-label"></div>
            <p class="wf-notify__note" data-role="wf-staff-empty" hidden>{{ __('automations.v2.internal_notification_form.staff_none') }}</p>
            <p class="wf-notify__note" data-role="wf-staff-default" hidden>{{ __('automations.v2.internal_notification_form.staff_default') }}</p>
            <p class="wf-notify__note wf-notify__note--warn" data-role="wf-staff-orphans" hidden></p>
        </section>

        <section class="wf-notify__section" aria-labelledby="wf-notify-preview-label">
            <div class="wf-notify__row">
                <span class="wf-notify__label" id="wf-notify-preview-label">{{ __('automations.v2.internal_notification_form.preview_heading') }}</span>
                <div class="wf-notify__formats" data-role="wf-notify-formats" role="group" aria-label="{{ __('automations.v2.internal_notification_form.preview_format') }}" hidden></div>
            </div>
            <div class="wf-notify__preview" data-role="wf-notify-preview" aria-live="polite">
                <span class="wf-notify__preview-meta">
                    <span class="wf-notify__brand" aria-hidden="true"><svg viewBox="0 0 64 64" width="12" height="12"><path d="M15 46V24l15 15 18-19M38 19h11v11" fill="none" stroke="#fff" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"></path></svg></span>
                    <span data-role="wf-notify-preview-meta"></span>
                </span>
                <b class="wf-notify__preview-title" data-role="wf-notify-preview-title"></b>
                <span class="wf-notify__preview-body" data-role="wf-notify-preview-body"></span>
            </div>
            <p class="wf-notify__note">{{ __('automations.v2.internal_notification_form.preview_sample') }}</p>
        </section>
    </div>
</template>
