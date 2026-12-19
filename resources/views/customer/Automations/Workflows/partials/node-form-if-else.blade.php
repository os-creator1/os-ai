{{--
    Automations V2 (contract §11) — If / Else form. Subjects are exactly
    ConditionSubjectRegistry's: V2-F's "Customer replied"
    (`contact.replied_since_enrollment`, offered now that its inbound producer
    has shipped), the contact's identity fields, subscription, group membership
    the Business's custom fields, and "has tag" / "does not have tag" for the
    Business's own tags. Nothing outside that set — no Lead, Booking, Form,
    Payment or Pipeline subject — is ever offered, because none is registered.

    Custom-field subjects reuse the writable-field catalog the Update contact
    field form uses (workflow-builder/drawer.js's `catalogs.writableFields`):
    it never under-offers a canonical field, and only withholds `is_phone`.
--}}
<template id="wf-node-form-if_else">
    <div class="wf-field">
        <label class="wf-field__label">{{ __('automations.v2.if_else_form.match') }}</label>
        <select class="form-select" data-field="match">
            <option value="all">{{ __('automations.v2.if_else_form.match_all') }}</option>
            <option value="any">{{ __('automations.v2.if_else_form.match_any') }}</option>
        </select>
    </div>

    <div class="wf-field">
        <p class="wf-field__label">{{ __('automations.v2.if_else_form.conditions') }}</p>
        <div class="wf-conditions" data-role="wf-conditions-list"></div>
        <button type="button" class="wf-add-condition" data-role="wf-add-condition">
            <x-ds-icon name="plus" size="16" />
            <span>{{ __('automations.v2.if_else_form.add_condition') }}</span>
        </button>
        <p class="wf-help mb-0" data-role="wf-condition-limit" hidden>{{ __('automations.v2.if_else_form.limit_reached', ['count' => \App\Library\Automation\Workflow\WorkflowLimits::MAX_CONDITIONS_PER_BRANCH]) }}</p>
    </div>

    <p class="wf-help mb-0">{{ __('automations.v2.if_else_form.paths_help') }}</p>
</template>

<template id="wf-if-else-condition-row">
    <div class="wf-condition" data-role="wf-condition-row">
        <span class="wf-condition__join" data-role="wf-condition-join" hidden></span>
        <div class="wf-condition__card">
            <div class="wf-condition__head">
                <label class="wf-field__label mb-0">{{ __('automations.v2.if_else_form.subject') }}</label>
                <button type="button" class="wf-icon-button wf-icon-button--small" data-role="wf-remove-condition" aria-label="{{ __('automations.v2.if_else_form.remove_condition') }}" title="{{ __('automations.v2.if_else_form.remove_condition') }}">
                    <x-ds-icon name="x" size="16" />
                </button>
            </div>
            <select class="form-select" data-role="wf-condition-subject">
                <optgroup label="{{ __('automations.v2.if_else_form.group_conversation') }}">
                    <option value="contact.replied_since_enrollment">{{ __('automations.v2.if_else_form.subject_replied') }}</option>
                </optgroup>
                <optgroup label="{{ __('automations.v2.if_else_form.group_contact') }}">
                    <option value="contact.first_name">{{ __('automations.v2.if_else_form.subject_first_name') }}</option>
                    <option value="contact.last_name">{{ __('automations.v2.if_else_form.subject_last_name') }}</option>
                    <option value="contact.email">{{ __('automations.v2.if_else_form.subject_email') }}</option>
                    <option value="contact.company">{{ __('automations.v2.if_else_form.subject_company') }}</option>
                    <option value="contact.subscribed">{{ __('automations.v2.if_else_form.subject_subscribed') }}</option>
                    <option value="contact.in_group">{{ __('automations.v2.if_else_form.subject_in_group') }}</option>
                </optgroup>
                <optgroup label="{{ __('automations.v2.if_else_form.group_business') }}">
                    @foreach (['contact.has_open_deal', 'business.open_now', 'business.quiet_hours_now', 'business.review_link_set', 'business.questionnaire_link_set'] as $businessFact)
                        <option value="{{ $businessFact }}">{{ __('automations.v2.if_else_form.subject_' . str_replace('.', '_', $businessFact)) }}</option>
                    @endforeach
                </optgroup>
                <optgroup label="{{ __('automations.v2.if_else_form.group_tags') }}" data-role="wf-condition-tag-group"></optgroup>
                <optgroup label="{{ __('automations.v2.if_else_form.group_facts') }}" data-role="wf-condition-fact-group">
                    @foreach (array_keys(\App\Library\Automation\Workflow\Conditions\ConditionSubjectRegistry::FACT_SUBJECTS) as $factSubject)
                        <option value="{{ $factSubject }}">{{ __('automations.v2.if_else_form.subject_' . str_replace('.', '_', $factSubject)) }}</option>
                    @endforeach
                </optgroup>
                <optgroup label="{{ __('automations.v2.if_else_form.group_custom_fields') }}" data-role="wf-condition-custom-field-group"></optgroup>
            </select>
            <div class="mg-newtag" data-role="wf-condition-newtag" hidden>
                <button type="button" class="mg-newtag__open" data-role="wf-condition-newtag-open">+ Create a tag</button>
                <div class="mg-newtag__form" data-role="wf-condition-newtag-form" hidden>
                    <input type="text" class="form-control" maxlength="191" autocomplete="off" data-role="wf-condition-newtag-name" aria-label="New tag name" placeholder="New tag name">
                    <button type="button" class="btn btn-primary btn-sm" data-role="wf-condition-newtag-save">Create and use</button>
                    <button type="button" class="btn btn-flat-secondary btn-sm" data-role="wf-condition-newtag-cancel">Cancel</button>
                </div>
                <p class="mg-newtag__error" role="alert" data-role="wf-condition-newtag-error" hidden></p>
            </div>
            <p class="wf-help" data-role="wf-condition-help" hidden>{{ __('automations.v2.if_else_form.replied_help') }}</p>

            <select class="form-select" data-role="wf-condition-operator" aria-label="{{ __('automations.v2.if_else_form.operator') }}"></select>

            <div data-role="wf-condition-operand-wrapper">
                <input type="text" class="form-control" maxlength="255" data-role="wf-condition-operand" aria-label="{{ __('automations.v2.if_else_form.operand') }}" placeholder="{{ __('automations.v2.if_else_form.operand_placeholder') }}">
            </div>
            <div data-role="wf-condition-operand-group-wrapper" hidden>
                <select class="form-select" data-role="wf-condition-operand-group" aria-label="{{ __('automations.v2.if_else_form.operand') }}"></select>
            </div>
        </div>
    </div>
</template>
