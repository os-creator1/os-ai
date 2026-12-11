{{--
    Automations — Send email form. A subject and a body, nothing about who
    sends: the action reaches a mailbox only through the Business Email
    foundation's send seam, which resolves the Business's own connected sender
    and attributes the Location. There is no account, provider or address
    picker to persist here — persisting one would go stale or cross Businesses.

    THREE STYLES. "Plain text" is the original action and keeps its subject/body
    exactly. "Simple email" and "Designed email" use the shared email editor
    (public/js/newsletters/email-editor.js); the step stores its OWN copy of the
    content in the hidden `email_json` field, so a saved template changing later
    never rewrites this step. Audience and scheduling are not here: timing and
    enrollment stay with the workflow engine.
--}}
<template id="wf-node-form-send_email">
    @include('customer.Automations.Workflows.partials.snippet-mode', ['channel' => 'email'])
    <div class="wf-field" data-mgs-write>
        <label class="wf-field__label" for="wf-email-subject">{{ __('automations.v2.send_email_form.subject') }}</label>
        <input type="text" class="form-control" id="wf-email-subject" maxlength="200" data-field="subject" placeholder="{{ __('automations.v2.send_email_form.subject_placeholder') }}">
    </div>

    <div data-role="ee-automation" data-mgs-write>
        <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Email style">
            <button type="button" class="btn btn-outline-primary" data-ee-style="plain" data-role="ee-style-plain">Plain text</button>
            <button type="button" class="btn btn-outline-primary" data-ee-style="simple" data-role="ee-style-simple">Simple email</button>
            <button type="button" class="btn btn-outline-primary" data-ee-style="designed" data-role="ee-style-designed">Designed email</button>
        </div>
        <input type="hidden" data-field="email_json" value="">

        <div data-role="ee-rich" hidden>
            <div class="wf-field">
                <label class="wf-field__label" for="wf-email-design">Start from a saved design</label>
                <select class="form-select form-select-sm" id="wf-email-design" data-role="ee-design"><option value="">Choose a design…</option></select>
                <p class="wf-help mb-0">Your step gets its own copy. Changing the design later will not change this step.</p>
            </div>
            <div data-role="ee-mount"></div>
            <div class="form-check mt-2">
                <input class="form-check-input" type="checkbox" id="wf-email-unsub" data-role="ee-unsub" checked>
                <label class="form-check-label" for="wf-email-unsub">Include an unsubscribe link and skip contacts who unsubscribed</label>
            </div>
        </div>
    </div>

    <div data-role="ee-plain" data-mgs-write-plain>
        <div class="wf-field">
            <label class="wf-field__label" for="wf-email-body">{{ __('automations.v2.send_email_form.body') }}</label>
            <textarea class="form-control" id="wf-email-body" rows="8" maxlength="20000" data-field="body" placeholder="{{ __('automations.v2.send_email_form.placeholder') }}"></textarea>
        </div>
        <div class="wf-field">
            <p class="wf-field__label">{{ __('automations.v2.send_sms_form.personalise') }}</p>
            <x-merge-field-picker :picker="$mergeFieldPicker ?? ['groups' => [], 'extra' => []]" target='[data-field="body"]' />
            <p class="wf-help mb-0">{{ __('automations.v2.send_email_form.sender_note') }}</p>
        </div>
    </div>
</template>
