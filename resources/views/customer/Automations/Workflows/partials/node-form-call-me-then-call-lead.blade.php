{{-- "Call me, then call the lead": one authorized staff member + one voice number of this business. The sentence under the pickers
     updates live; the mobile-calling prerequisite is shown here during setup, not discovered later. --}}
<template id="wf-node-form-call_me_then_call_lead">
    <div class="wf-field">
        <label class="wf-field__label" for="wf-call-staff">{{ __('automations.v2.call_me_form.staff_label') }}</label>
        <select class="form-select" id="wf-call-staff" data-field="staff_user_id"></select>
        <p class="wf-help" data-role="wf-call-no-staff" hidden>{{ __('automations.v2.call_me_form.staff_none') }}</p>
    </div>
    <div class="wf-field">
        <label class="wf-field__label" for="wf-call-number">{{ __('automations.v2.call_me_form.number_label') }}</label>
        <select class="form-select" id="wf-call-number" data-field="from_selector"></select>
        <p class="wf-help" data-role="wf-call-no-number" hidden>{{ __('automations.v2.call_me_form.number_none') }}</p>
    </div>
    <div class="wf-field">
        <p class="mb-0 fw-semibold" data-role="wf-call-summary" aria-live="polite"></p>
    </div>
    <div class="wf-field" data-role="wf-call-prerequisite">
        <span class="wf-field__label">{{ __('automations.v2.call_me_form.prereq_heading') }}</span>
        <p class="wf-help mb-1">{{ __('automations.v2.call_me_form.prereq_app') }}</p>
        <p class="wf-help mb-1">{{ __('automations.v2.call_me_form.prereq_permission') }}</p>
        <p class="wf-help mb-0">{{ __('automations.v2.call_me_form.how_it_works') }}</p>
    </div>
</template>
