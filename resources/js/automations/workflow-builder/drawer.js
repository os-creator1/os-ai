// Automations V2 (contract §13.1, §14.2, V2-D) — the step inspector.
//
// A panel docked to the right of the canvas, so the workflow stays visible and
// the selected card stays highlighted while it is being configured. Its body is
// populated per node type from the hidden `<template>` partials the Blade view
// rendered server-side (contract §13.1: "one server-rendered form partial per
// node type"). This module never invents a field NodeTypeRegistry does not
// validate, and every option list it offers (contact groups, writable fields,
// date fields) comes only from the `catalogs` this Business's page was handed —
// never another Business's row.
import { NODE_LABELS, NODE_ICONS, STEP_CATALOG, TRIGGER_TYPES, offsetLabel, triggerTypeInfo } from './constants.js'
import { BUSINESS_FIELD_PREFIX, FACT_SUBJECTS, GROUP_SUBJECTS, REPLIED_SUBJECT, factSubjectAvailable, isDateSubject, isNumberSubject, needsOperand, operatorLabel, optionSubject, subjectOperators } from './conditions.js'
import { el, icon } from './dom.js'
import { mountTagPicker, requestCreateTag } from './tag-picker.js'
import { ACTION_TYPES, populateAction, readAction } from './drawer-actions.js'
import { callNumber, callStaffName } from './summaries.js'
import { MESSAGE_LIMIT, mountNotifyEditor } from './notify-editor.js'

function fillSelect(select, options, valueKey, labelKey, placeholder) {
    select.innerHTML = ''

    if (placeholder) {
        const opt = el('option', null, placeholder)
        opt.value = ''
        select.appendChild(opt)
    }

    options.forEach((row) => {
        const opt = el('option', null, row[labelKey])
        opt.value = String(row[valueKey])
        select.appendChild(opt)
    })
}

/** Fields grouped under their contact group's name, so two "Notes" fields are told apart. */
function fillFieldSelect(select, fields, groups, placeholder) {
    select.innerHTML = ''

    const empty = el('option', null, placeholder)
    empty.value = ''
    select.appendChild(empty)

    groups.forEach((group) => {
        const rows = fields.filter((field) => String(field.contact_group_id) === String(group.id))

        if (rows.length === 0) {
            return
        }

        const optgroup = el('optgroup')
        optgroup.label = group.name
        rows.forEach((field) => {
            const opt = el('option', null, field.label)
            opt.value = String(field.id)
            optgroup.appendChild(opt)
        })
        select.appendChild(optgroup)
    })
}

function attachCounter(field, counterEl, max) {
    if (!field || !counterEl) {
        return
    }

    const sync = () => {
        const length = field.value.length
        counterEl.textContent = `${length} / ${max}`
        counterEl.classList.toggle('is-over', length > max)
    }

    field.addEventListener('input', sync)
    sync()
}

export function createDrawer({ drawerEl, catalogs, tagCreateUrl, dateOffsets, limits, locationScope, capabilities, currency, triggerType, onSave, onDelete, onClose }) {
    const data = { locationScope, capabilities: capabilities || {}, currency: currency || '', triggerType }
    const iconEl = drawerEl.querySelector('[data-role="wf-drawer-icon"]')
    const eyebrowEl = drawerEl.querySelector('[data-role="wf-drawer-eyebrow"]')
    const titleEl = drawerEl.querySelector('[data-role="wf-drawer-title"]')
    const descriptionEl = drawerEl.querySelector('[data-role="wf-drawer-description"]')
    const formEl = drawerEl.querySelector('[data-role="wf-drawer-form"]')
    const errorsEl = drawerEl.querySelector('[data-role="wf-drawer-errors"]')
    const saveButton = drawerEl.querySelector('[data-role="wf-drawer-save"]')
    const cancelButton = drawerEl.querySelector('[data-role="wf-drawer-cancel"]')
    const closeButton = drawerEl.querySelector('[data-role="wf-drawer-close"]')
    const deleteButton = drawerEl.querySelector('[data-role="wf-drawer-delete"]')

    let currentNode = null
    let readOnly = false
    let saving = false
    let notifyEditor = null

    function open(node, errorMessages, options = {}) {
        currentNode = node
        readOnly = Boolean(options.readOnly)
        saving = false
        notifyEditor = null
        drawerEl.dataset.step = node.type

        const catalogEntry = STEP_CATALOG.find((entry) => entry.type === node.type)

        iconEl.innerHTML = ''
        iconEl.appendChild(icon(NODE_ICONS[node.type] || 'zap', `wf-tone wf-tone--${node.type}`))
        eyebrowEl.textContent = node.type === 'trigger' ? 'Trigger' : 'Step'
        titleEl.textContent = node.type === 'trigger' ? 'What starts this workflow' : NODE_LABELS[node.type]
        descriptionEl.textContent = node.type === 'trigger'
            ? 'Choose the moment a contact enters this workflow.'
            : (catalogEntry && catalogEntry.description) || ''

        deleteButton.removeAttribute('aria-label')
        deleteButton.removeAttribute('title')

        if (node.type === 'internal_notification') {
            deleteButton.setAttribute('aria-label', 'Delete step')
            deleteButton.title = 'Delete step'
            // The redesigned header: the step's name over one plain line about what it is for.
            eyebrowEl.textContent = 'An alert when a lead needs you'
            descriptionEl.textContent = ''
        }

        formEl.innerHTML = ''
        const template = document.getElementById(`wf-node-form-${node.type}`)

        if (template) {
            formEl.appendChild(template.content.cloneNode(true))
        }

        populate(node)
        scopeMergeFieldGroups(options.triggerType)
        showErrors(errorMessages || [])

        deleteButton.hidden = node.type === 'trigger' || readOnly
        saveButton.hidden = readOnly
        cancelButton.textContent = readOnly ? 'Close' : 'Cancel'
        formEl.querySelectorAll('input, select, textarea, button').forEach((control) => {
            control.disabled = control.disabled || readOnly
        })

        if (readOnly) {
            formEl.querySelectorAll('[contenteditable="true"]').forEach((surface) => {
                surface.contentEditable = 'false'
            })
        }

        drawerEl.hidden = false

        // A choice list takes focus on its CHOSEN option, so the focus ring never
        // sits on a card that is not the one selected.
        const first = formEl.querySelector('input[type="radio"]:checked:not([disabled]), input:not([type="hidden"]):not([type="radio"]):not([disabled]), select:not([disabled]), textarea:not([disabled])')

        if (!options.keepFocus) {
            if (notifyEditor && !readOnly) {
                // On a narrow screen the on-screen keyboard would cover the rest of the editor the moment it opens.
                if (!window.matchMedia('(max-width: 1023.98px)').matches) {
                    notifyEditor.focus()
                }
            } else if (first) {
                first.focus({ preventScroll: true })
            }
        }
    }

    function close() {
        if (drawerEl.hidden) {
            return
        }

        drawerEl.hidden = true
        delete drawerEl.dataset.step
        const node = currentNode
        currentNode = null

        if (onClose) {
            onClose(node)
        }
    }

    function isOpen() {
        return !drawerEl.hidden
    }

    function showErrors(messages) {
        errorsEl.innerHTML = ''

        if (!messages || messages.length === 0) {
            errorsEl.classList.add('d-none')

            return
        }

        errorsEl.classList.remove('d-none')
        messages.forEach((message) => errorsEl.appendChild(el('p', 'mb-0', message)))
    }

    // The merge-field picker offers Opportunity / Appointment fields only when
    // this workflow's trigger can actually supply them (the same rule the server
    // applies at run time), so a trigger change here is reflected at once.
    function scopeMergeFieldGroups(triggerType) {
        const trigger = String(triggerType || '')
        const family = trigger.startsWith('opportunity_') ? 'opportunity' : (trigger.startsWith('appointment_') ? 'appointment' : '')

        formEl.querySelectorAll('[data-merge-requires]').forEach((group) => {
            group.hidden = group.dataset.mergeRequires !== family
        })

        formEl.dispatchEvent(new CustomEvent('merge-fields:rescan'))
    }

    function populate(node) {
        if (node.type === 'trigger') {
            populateTrigger(node)
        } else if (node.type === 'if_else') {
            populateIfElse(node)
        } else if (node.type === 'update_contact_field') {
            populateUpdateContactField(node)
        } else if (node.type === 'add_tag' || node.type === 'remove_tag') {
            populateTagAction(node)
        } else if (node.type === 'wait') {
            populateWait(node)
        } else if (node.type === 'call_me_then_call_lead') {
            populateCallMeThenCallLead(node)
        } else if (ACTION_TYPES.includes(node.type)) {
            populateAction(node.type, formEl, node, {
                catalogs,
                capabilities: data.capabilities,
                currency: data.currency,
                triggerType: data.triggerType,
            })
        } else {
            populateGeneric(node)
        }
    }

    // "Call me, then call the lead": one authorized staff member and one voice number of THIS business. A lone option is preselected.
    // The plain-English sentence updates as the choices change, and the mobile-calling prerequisite is always visible.
    function populateCallMeThenCallLead(node) {
        const staffSelect = formEl.querySelector('[data-field="staff_user_id"]')
        const numberSelect = formEl.querySelector('[data-field="from_selector"]')
        const summaryEl = formEl.querySelector('[data-role="wf-call-summary"]')
        const noStaffEl = formEl.querySelector('[data-role="wf-call-no-staff"]')
        const noNumberEl = formEl.querySelector('[data-role="wf-call-no-number"]')
        const staff = (catalogs.callStaff || []).filter((member) => member.can_call)
        const numbers = catalogs.voiceNumbers || []
        const trigger = String((typeof data.triggerType === 'function' ? data.triggerType() : data.triggerType) || '')
        const when = trigger === 'form_submitted' ? 'this form is submitted' : 'this workflow starts for a contact'
        const appName = 'MotionGrove'

        const fill = (select, rows, value, label) => {
            select.textContent = ''
            select.append(new Option('Choose…', ''))
            rows.forEach((row) => select.append(new Option(label(row), String(row.id))))
            const saved = value === undefined || value === null ? '' : String(value)
            select.value = rows.some((row) => String(row.id) === saved) ? saved : (rows.length === 1 ? String(rows[0].id) : '')
        }

        fill(staffSelect, staff, node.config.staff_user_id, (member) => member.name + (member.has_app ? '' : ' (no signed-in phone yet)'))
        fill(numberSelect, numbers, node.config.from_selector, (number) => number.phone + (number.primary ? ' (main number)' : ''))
        noStaffEl.hidden = staff.length > 0
        noNumberEl.hidden = numbers.length > 0

        const refresh = () => {
            const who = callStaffName(catalogs, staffSelect.value)
            const from = callNumber(catalogs, numberSelect.value)
            summaryEl.textContent = who && from
                ? `When ${when}, ring ${who} in ${appName}. When ${who} answers, call the lead from ${from}.`
                : 'Choose who to ring and which business number to call from.'
        }

        staffSelect.addEventListener('change', refresh)
        numberSelect.addEventListener('change', refresh)
        refresh()
    }

    function readCallMeThenCallLead() {
        const staff = Number(formEl.querySelector('[data-field="staff_user_id"]').value)
        const from = formEl.querySelector('[data-field="from_selector"]').value
        const config = {}

        if (staff > 0) {
            config.staff_user_id = staff
        }

        if (from !== '') {
            config.from_selector = from
        }

        return config
    }

    function populateGeneric(node) {
        formEl.querySelectorAll('[data-field]').forEach((field) => {
            const value = node.config[field.dataset.field]

            if (value !== undefined && value !== null) {
                field.value = value
            }
        })

        attachCounter(formEl.querySelector('[data-field="body"]'), formEl.querySelector('[data-role="wf-body-counter"]'), 1600)
        attachCounter(formEl.querySelector('[data-field="message"]'), formEl.querySelector('[data-role="wf-message-counter"]'), 255)

        if (node.type === 'internal_notification') {
            notifyEditor = mountNotifyEditor({ formEl, node, catalogs })
        }

        // Merge tags insert at the cursor rather than being typed from memory.
        formEl.querySelectorAll('[data-insert]').forEach((chip) => {
            chip.addEventListener('click', () => {
                const target = formEl.querySelector('[data-field="body"], [data-field="message"]')

                if (!target) {
                    return
                }

                const start = target.selectionStart ?? target.value.length
                const end = target.selectionEnd ?? target.value.length
                target.value = target.value.slice(0, start) + chip.dataset.insert + target.value.slice(end)
                target.focus()
                target.selectionStart = target.selectionEnd = start + chip.dataset.insert.length
                target.dispatchEvent(new Event('input'))
            })
        })
    }

    // Always the picked staff and channels (possibly empty), so save() can refuse an unusable choice.
    function readStaffAlert() {
        const recipients = Array.from(formEl.querySelectorAll('[data-role="wf-staff-member"]:checked')).map((box) => Number(box.value))
        const channels = Array.from(formEl.querySelectorAll('[data-role="wf-staff-channel"]:checked')).map((box) => box.value)

        return { recipients, channels }
    }

    function populateWait(node) {
        const modeInputs = formEl.querySelectorAll('input[name="wf-wait-mode"]')
        const durationFields = formEl.querySelector('[data-role="wf-wait-duration-fields"]')
        const datetimeFields = formEl.querySelector('[data-role="wf-wait-datetime-fields"]')

        const windowFields = formEl.querySelector('[data-role="wf-wait-window-fields"]')
        const knownModes = ['duration', 'until_datetime', 'until_send_window']
        const mode = knownModes.includes(node.config.mode) ? node.config.mode : 'duration'
        modeInputs.forEach((input) => {
            input.checked = input.value === mode
        })

        formEl.querySelector('[data-field="amount"]').value = node.config.amount != null ? node.config.amount : 1
        formEl.querySelector('[data-field="unit"]').value = node.config.unit || 'days'
        // The server accepts "YYYY-MM-DD HH:MM" or the T form a datetime-local input writes.
        formEl.querySelector('[data-field="at"]').value = node.config.at ? String(node.config.at).replace(' ', 'T').slice(0, 16) : ''

        formEl.querySelector('[data-field="business_hours"]').checked = node.config.business_hours === true

        function sync() {
            const selected = formEl.querySelector('input[name="wf-wait-mode"]:checked').value
            durationFields.hidden = selected !== 'duration'
            datetimeFields.hidden = selected !== 'until_datetime'
            windowFields.hidden = selected !== 'until_send_window'
        }

        modeInputs.forEach((input) => input.addEventListener('change', sync))
        sync()
    }

    function populateUpdateContactField(node) {
        const select = formEl.querySelector('[data-role="wf-writable-field-select"]')
        fillFieldSelect(select, catalogs.writableFields, catalogs.contactGroups, 'Choose a field')

        // The Business's own custom fields — the canonical values Forms, the Contact page and
        // merge fields read. Value "cf:<id>"; a per-list field keeps its plain id.
        const businessFields = (catalogs.customFields || []).filter((field) => !field.archived)

        if (businessFields.length > 0) {
            const optgroup = el('optgroup')
            optgroup.label = 'Business custom fields'
            businessFields.forEach((field) => {
                const opt = el('option', null, field.label)
                opt.value = 'cf:' + String(field.id)
                optgroup.appendChild(opt)
            })
            select.appendChild(optgroup)
        }

        select.value = node.config.custom_field_id != null
            ? 'cf:' + String(node.config.custom_field_id)
            : (node.config.field_id != null ? String(node.config.field_id) : '')
        formEl.querySelector('[data-field="value"]').value = node.config.value != null ? node.config.value : ''
    }

    function populateTrigger(node) {
        const typeInputs = formEl.querySelectorAll('input[name="wf-trigger-type"]')
        const sections = formEl.querySelectorAll('[data-trigger-section]')
        const groupSelect = formEl.querySelector('[data-role="wf-contact-group-select"]')
        const dateGroupSelect = formEl.querySelector('[data-role="wf-date-contact-group-select"]')
        const dateFieldSelect = formEl.querySelector('[data-role="wf-date-field-select"]')
        const offsetSelect = formEl.querySelector('[data-role="wf-offset-select"]')
        const sourceSelect = formEl.querySelector('select[data-field="source"]')
        const policySelect = formEl.querySelector('[data-role="wf-enrollment-policy"]')
        const policySourceInput = formEl.querySelector('[data-field="enrollment_policy_source"]')
        const confirmNote = formEl.querySelector('[data-role="wf-policy-confirm-note"]')

        fillSelect(groupSelect, catalogs.contactGroups, 'id', 'name', 'Any group')
        fillSelect(dateGroupSelect, catalogs.contactGroups, 'id', 'name', 'Choose a group')
        fillSelect(offsetSelect, dateOffsets.map((value) => ({ value, label: offsetLabel(value) })), 'value', 'label', null)

        const selectedType = () => {
            const checked = formEl.querySelector('input[name="wf-trigger-type"]:checked')

            return checked ? checked.value : 'contact_created'
        }

        function refreshDateFieldOptions() {
            const rows = catalogs.dateFields.filter((f) => String(f.contact_group_id) === String(dateGroupSelect.value))
            fillSelect(dateFieldSelect, rows, 'id', 'label', rows.length ? 'Choose a date field' : 'This group has no date fields')
        }

        function syncVisibility() {
            const type = selectedType()
            sections.forEach((section) => {
                // A section may serve several triggers (both tag triggers share one filter).
                section.hidden = !section.dataset.triggerSection.split(' ').includes(type)
            })
            formEl.querySelectorAll('[data-trigger-note]').forEach((note) => {
                note.hidden = note.dataset.triggerNote !== type
            })
            formEl.querySelectorAll('.wf-choice').forEach((choice) => {
                choice.classList.toggle('is-checked', choice.querySelector('input').checked)
            })
        }

        function defaultPolicyFor(triggerType) {
            const info = triggerTypeInfo(triggerType)

            return info ? info.defaultPolicy : 'once_ever'
        }

        typeInputs.forEach((input) => {
            input.addEventListener('change', () => {
                syncVisibility()
                refreshDateFieldOptions()

                // Mirrors WorkflowDraftService::withTriggerChanged(): a policy
                // still carrying its trigger's DEFAULT origin follows the new
                // trigger silently; a customer's own explicit choice is left
                // alone, with a note rather than a silent override (§7.5).
                if (policySourceInput.value === 'default') {
                    policySelect.value = defaultPolicyFor(selectedType())
                    confirmNote.hidden = true
                } else {
                    confirmNote.hidden = policySelect.value === defaultPolicyFor(selectedType())
                }
            })
        })

        dateGroupSelect.addEventListener('change', refreshDateFieldOptions)

        policySelect.addEventListener('change', () => {
            // Any manual change is a deliberate customer choice from this
            // moment on.
            policySourceInput.value = 'user'
            confirmNote.hidden = true
        })

        const type = TRIGGER_TYPES.some((entry) => entry.value === node.config.trigger_type) ? node.config.trigger_type : 'contact_created'
        typeInputs.forEach((input) => {
            input.checked = input.value === type
        })

        sourceSelect.value = node.config.source || 'any'
        groupSelect.value = node.config.contact_group_id != null ? String(node.config.contact_group_id) : ''
        dateGroupSelect.value = node.config.contact_group_id != null ? String(node.config.contact_group_id) : ''
        refreshDateFieldOptions()
        dateFieldSelect.value = node.config.date_field_id != null ? String(node.config.date_field_id) : ''
        offsetSelect.value = node.config.offset || '0 day'
        formEl.querySelector('[data-field="send_at"]').value = node.config.send_at || '09:00'
        policySelect.value = node.config.enrollment_policy || defaultPolicyFor(type)
        policySourceInput.value = node.config.enrollment_policy_source || 'default'
        confirmNote.hidden = true
        populateStageFilters(node.config)
        populateTagAndFormFilters(node.config)
        populateLocationScope(node.config)
        syncVisibility()
    }

    /**
     * "Where it applies": the whole business, ONE of THIS Business's Locations, or a
     * chosen list of them. A run is never multi-location — each is pinned to the one
     * Location of the fact that started it — this only decides which facts are
     * admitted. Options are the Locations THIS actor reaches (already ACL-filtered by
     * the server); an archived Location stays visible, marked, only where the workflow
     * already names it, so the validator's message makes sense.
     */
    function populateLocationScope(config) {
        const modeInputs = formEl.querySelectorAll('input[name="wf-scope-mode"]')
        const select = formEl.querySelector('[data-role="wf-location-scope-select"]')
        const list = formEl.querySelector('[data-role="wf-location-scope-list"]')
        const oneWrap = formEl.querySelector('[data-role="wf-scope-one-fields"]')
        const selectedWrap = formEl.querySelector('[data-role="wf-scope-selected-fields"]')
        const businessInput = formEl.querySelector('input[name="wf-scope-mode"][value="business"]')
        const businessNote = formEl.querySelector('[data-role="wf-scope-business-note"]')
        const noLocations = formEl.querySelector('[data-role="wf-scope-no-locations"]')

        const chosenOne = config.business_location_id != null ? String(config.business_location_id) : ''
        const chosenMany = Array.isArray(config.business_location_ids) ? config.business_location_ids.map(String) : []
        const rows = (catalogs.locations || [])
            .filter((row) => row.active || String(row.id) === chosenOne || chosenMany.includes(String(row.id)))
            .map((row) => ({ id: row.id, label: `${row.name || 'Unnamed location'}${row.active ? '' : ' (archived)'}` }))

        // The mode: an explicit one, else what the pre-mode document means.
        let mode = config.scope_mode
        if (!['business', 'one', 'selected'].includes(mode)) {
            mode = chosenOne !== '' ? 'one' : 'business'
        }

        // Only an actor who reaches every Location may choose "Whole business": it runs
        // for all of them. Everyone else chooses their own, and the server refuses the
        // rest at save and publish.
        const businessWide = !data || !data.locationScope || data.locationScope.businessWide !== false

        if (!businessWide) {
            businessInput.disabled = true
            businessNote.hidden = false

            if (mode === 'business') {
                mode = 'one'
            }
        }

        fillSelect(select, rows, 'id', 'label', 'Choose a location')
        select.value = chosenOne

        list.innerHTML = ''
        rows.forEach((row) => {
            const label = el('label', 'form-check')
            const input = el('input', 'form-check-input')
            input.type = 'checkbox'
            input.value = String(row.id)
            input.dataset.role = 'wf-scope-location'
            input.checked = chosenMany.includes(String(row.id))
            label.appendChild(input)
            label.appendChild(el('span', 'form-check-label ms-1', row.label))
            list.appendChild(label)
        })

        noLocations.hidden = rows.length > 0

        modeInputs.forEach((input) => {
            input.checked = input.value === mode
        })

        function sync() {
            const current = formEl.querySelector('input[name="wf-scope-mode"]:checked')
            const value = current ? current.value : 'business'
            oneWrap.hidden = value !== 'one'
            selectedWrap.hidden = value !== 'selected'
            formEl.querySelectorAll('[data-role="wf-scope-choices"] .wf-choice').forEach((choice) => {
                choice.classList.toggle('is-checked', choice.querySelector('input').checked)
            })
        }

        modeInputs.forEach((input) => input.addEventListener('change', sync))
        sync()
    }
    /**
     * Tag triggers may narrow to one tag, and "Form submitted" to one form — each
     * optional ("any"). Options are this Business's own catalog only; an archived
     * tag stays visible, marked, only where the trigger already names it.
     */
    function populateTagAndFormFilters(config) {
        const tagSelect = formEl.querySelector('[data-role="wf-tag-filter-select"]')
        const formSelect = formEl.querySelector('[data-role="wf-form-filter-select"]')
        const noTags = formEl.querySelector('[data-role="wf-no-tags"]')
        const noForms = formEl.querySelector('[data-role="wf-no-forms"]')
        const tags = catalogs.tags || []
        const forms = catalogs.forms || []

        const selectedTag = config.tag_id != null ? String(config.tag_id) : ''
        const selectedForm = config.form_id != null ? String(config.form_id) : ''

        fillSelect(tagSelect, tags.filter((row) => !row.archived || String(row.id) === selectedTag).map((row) => ({ id: row.id, label: row.archived ? `${row.name} (archived)` : row.name })), 'id', 'label', 'Any tag')
        tagSelect.value = selectedTag
        noTags.hidden = true
        mountTagPicker({ select: tagSelect, catalogs, createUrl: tagCreateUrl, placeholder: 'Any tag', includeArchived: false })

        // "Form submitted" may narrow to any one form; "Questionnaire submitted" only
        // to a questionnaire (two or more pages). The list follows the chosen trigger.
        function fillFormFilter() {
            const checked = formEl.querySelector('input[name="wf-trigger-type"]:checked')
            const questionnaires = checked && checked.value === 'questionnaire_submitted'
            const rows = questionnaires ? forms.filter((row) => (row.pages || 1) >= 2) : forms
            const previous = formSelect.value || selectedForm

            fillSelect(formSelect, rows.map((row) => ({ id: row.id, label: row.name })), 'id', 'label', questionnaires ? 'Any questionnaire' : 'Any form')
            formSelect.value = [...formSelect.options].some((opt) => opt.value === previous) ? previous : ''
            noForms.hidden = rows.length > 0
        }

        fillFormFilter()
        formEl.querySelectorAll('input[name="wf-trigger-type"]').forEach((input) => input.addEventListener('change', fillFormFilter))

        // Document and payment triggers may narrow to one kind of document.
        const kindSelect = formEl.querySelector('[data-role="wf-document-kind-select"]')

        if (kindSelect) {
            kindSelect.value = config.document_kind || ''
        }
    }

    /** "Add tag" / "Remove tag": one Business tag. Archived ones are hidden unless already chosen. */
    function populateTagAction(node) {
        const select = formEl.querySelector('[data-role="wf-tag-select"]')
        const noTags = formEl.querySelector('[data-role="wf-no-tags"]')
        const tags = catalogs.tags || []
        const selected = node.config.tag_id != null ? String(node.config.tag_id) : ''

        // Add refuses an archived tag; Remove still accepts one. Keep either visible,
        // marked, only where the step already names it.
        const rows = tags
            .filter((row) => !row.archived || String(row.id) === selected || node.type === 'remove_tag')
            .map((row) => ({ id: row.id, label: row.archived ? `${row.name} (archived)` : row.name }))

        fillSelect(select, rows, 'id', 'label', 'Choose a tag')
        select.value = selected
        noTags.hidden = true
        // Search, or type a new name and "+ Create" it without leaving the step.
        mountTagPicker({ select, catalogs, createUrl: tagCreateUrl, placeholder: 'Search or create a tag', includeArchived: node.type === 'remove_tag' })
    }

    /**
     * "Opportunity moves stage": pipeline, stage it leaves, stage it enters —
     * each optional. Options are this Business's CRM catalog only. Archived
     * pipelines and stages are hidden, except one the trigger already names,
     * which stays visible and marked so the validator's message makes sense.
     */
    function populateStageFilters(config) {
        const pipelineSelect = formEl.querySelector('[data-role="wf-crm-pipeline-select"]')
        const fromSelect = formEl.querySelector('[data-role="wf-crm-from-stage-select"]')
        const toSelect = formEl.querySelector('[data-role="wf-crm-to-stage-select"]')
        const noPipelines = formEl.querySelector('[data-role="wf-crm-no-pipelines"]')
        const pipelines = catalogs.crmPipelines || []
        const stages = catalogs.crmStages || []

        const kept = (row, selected) => !row.archived || String(row.id) === String(selected ?? '')
        const labelled = (row) => (row.archived ? `${row.name} (archived)` : row.name)

        pipelineSelect.innerHTML = ''
        const anyPipeline = el('option', null, 'Any pipeline')
        anyPipeline.value = ''
        pipelineSelect.appendChild(anyPipeline)
        pipelines.filter((row) => kept(row, config.pipeline_id)).forEach((row) => {
            const opt = el('option', null, labelled(row))
            opt.value = String(row.id)
            pipelineSelect.appendChild(opt)
        })
        pipelineSelect.value = config.pipeline_id != null ? String(config.pipeline_id) : ''
        noPipelines.hidden = pipelines.length > 0

        function fillStages(select, selected) {
            select.innerHTML = ''
            const any = el('option', null, 'Any stage')
            any.value = ''
            select.appendChild(any)

            pipelines
                .filter((pipeline) => pipelineSelect.value === '' || String(pipeline.id) === pipelineSelect.value)
                .forEach((pipeline) => {
                    const rows = stages.filter((row) => String(row.pipeline_id) === String(pipeline.id) && kept(row, selected))

                    if (rows.length === 0) {
                        return
                    }

                    // Grouped by pipeline, so two pipelines' "Booked" are told apart.
                    const group = el('optgroup')
                    group.label = pipeline.name
                    rows.forEach((row) => {
                        const opt = el('option', null, labelled(row))
                        opt.value = String(row.id)
                        group.appendChild(opt)
                    })
                    select.appendChild(group)
                })

            select.value = selected != null && [...select.options].some((opt) => opt.value === String(selected)) ? String(selected) : ''
        }

        fillStages(fromSelect, config.from_stage_id)
        fillStages(toSelect, config.to_stage_id)

        pipelineSelect.addEventListener('change', () => {
            fillStages(fromSelect, fromSelect.value || null)
            fillStages(toSelect, toSelect.value || null)
        })
    }

    function populateIfElse(node) {
        const matchSelect = formEl.querySelector('[data-field="match"]')
        matchSelect.value = node.config.match || 'all'

        const list = formEl.querySelector('[data-role="wf-conditions-list"]')
        const addButton = formEl.querySelector('[data-role="wf-add-condition"]')
        const limitNote = formEl.querySelector('[data-role="wf-condition-limit"]')
        const rowTemplate = document.getElementById('wf-if-else-condition-row')
        const maxConditions = (limits && limits.maxConditionsPerBranch) || 5

        function syncLimit() {
            const count = list.querySelectorAll('[data-role="wf-condition-row"]').length
            addButton.disabled = readOnly || count >= maxConditions
            limitNote.hidden = count < maxConditions
            list.querySelectorAll('[data-role="wf-condition-join"]').forEach((join, index) => {
                join.textContent = matchSelect.value === 'any' ? 'or' : 'and'
                join.hidden = index === 0
            })
        }

        function addRow(condition) {
            const fragment = rowTemplate.content.cloneNode(true)
            const row = fragment.querySelector('[data-role="wf-condition-row"]')
            const subjectSelect = row.querySelector('[data-role="wf-condition-subject"]')
            const customGroup = row.querySelector('[data-role="wf-condition-custom-field-group"]')
            const operatorSelect = row.querySelector('[data-role="wf-condition-operator"]')
            const operandWrap = row.querySelector('[data-role="wf-condition-operand-wrapper"]')
            const operandInput = row.querySelector('[data-role="wf-condition-operand"]')
            const operandGroupWrap = row.querySelector('[data-role="wf-condition-operand-group-wrapper"]')
            const operandGroupSelect = row.querySelector('[data-role="wf-condition-operand-group"]')
            const help = row.querySelector('[data-role="wf-condition-help"]')

            // Business-wide Custom Fields, by stable key. An archived one is
            // offered only while this very condition already uses it.
            ;(catalogs.customFields || []).forEach((field) => {
                const value = `${BUSINESS_FIELD_PREFIX}${field.key}`

                if (field.archived && condition.subject !== value) {
                    return
                }

                const opt = el('option', null, field.archived ? `${field.label} (archived)` : field.label)
                opt.value = value
                customGroup.appendChild(opt)
            })

            // Legacy contact-group fields stay readable for workflows that
            // already use one, but are no longer offered for new conditions.
            catalogs.writableFields.forEach((field) => {
                const value = `contact.custom_field:${field.id}`

                if (condition.subject !== value) {
                    return
                }

                const opt = el('option', null, field.label)
                opt.value = value
                customGroup.appendChild(opt)
            })

            if (customGroup.children.length === 0) {
                customGroup.remove()
            }

            // "Has tag" / "does not have tag": one subject per tag of this Business.
            const tagGroup = row.querySelector('[data-role="wf-condition-tag-group"]')

            ;(catalogs.tags || []).forEach((tag) => {
                const opt = el('option', null, tag.archived ? `${tag.name} (archived)` : tag.name)
                opt.value = `contact.has_tag:${tag.id}`
                tagGroup.appendChild(opt)
            })

            // "+ Create a tag": make the tag here (the one canonical tag system, a duplicate name reuses the existing tag)
            // and have this condition use it straight away.
            const newTag = row.querySelector('[data-role="wf-condition-newtag"]')

            if (newTag && tagCreateUrl && !readOnly) {
                const newTagForm = newTag.querySelector('[data-role="wf-condition-newtag-form"]')
                const newTagName = newTag.querySelector('[data-role="wf-condition-newtag-name"]')
                const newTagSave = newTag.querySelector('[data-role="wf-condition-newtag-save"]')
                const newTagError = newTag.querySelector('[data-role="wf-condition-newtag-error"]')
                const newTagOpen = newTag.querySelector('[data-role="wf-condition-newtag-open"]')
                const closeNewTag = () => {
                    newTagForm.hidden = true
                    newTagOpen.hidden = false
                    newTagError.hidden = true
                    newTagName.value = ''
                }

                newTag.hidden = false
                newTagOpen.addEventListener('click', () => {
                    newTagOpen.hidden = true
                    newTagForm.hidden = false
                    newTagName.focus()
                })
                newTag.querySelector('[data-role="wf-condition-newtag-cancel"]').addEventListener('click', closeNewTag)

                const saveNewTag = async () => {
                    const name = newTagName.value.trim()

                    if (name === '' || newTagSave.disabled) {
                        return
                    }

                    newTagSave.disabled = true
                    newTagError.hidden = true

                    try {
                        const tag = await requestCreateTag(tagCreateUrl, name)

                        catalogs.tags = catalogs.tags || []

                        if (!catalogs.tags.some((known) => String(known.id) === String(tag.id))) {
                            catalogs.tags.push({ id: tag.id, name: tag.name, archived: false, color: tag.color })
                        }

                        const value = `contact.has_tag:${tag.id}`
                        let group = row.querySelector('[data-role="wf-condition-tag-group"]')

                        if (!group) {
                            group = el('optgroup')
                            group.label = tagGroup.label || 'Tags'
                            group.setAttribute('data-role', 'wf-condition-tag-group')
                            subjectSelect.insertBefore(group, factGroup && factGroup.parentNode === subjectSelect ? factGroup : null)
                        }

                        if (![...subjectSelect.options].some((option) => option.value === value)) {
                            const option = el('option', null, tag.name)
                            option.value = value
                            group.appendChild(option)
                        }

                        subjectSelect.value = value
                        subjectSelect.dispatchEvent(new Event('change', { bubbles: true }))
                        closeNewTag()
                    } catch (failure) {
                        newTagError.textContent = failure.message
                        newTagError.hidden = false
                    } finally {
                        newTagSave.disabled = false
                    }
                }

                newTagSave.addEventListener('click', saveNewTag)
                newTagName.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter') {
                        event.preventDefault()
                        saveNewTag()
                    } else if (event.key === 'Escape') {
                        event.preventDefault()
                        event.stopPropagation()
                        closeNewTag()
                    }
                })
            }

            if (tagGroup.children.length === 0) {
                tagGroup.remove()
            }

            // The deal, document, payment and appointment behind the journey — offered
            // only where the workflow's trigger gives them something to read (a stored
            // one stays visible so the validator's message makes sense).
            const factGroup = row.querySelector('[data-role="wf-condition-fact-group"]')
            const currentTrigger = typeof data.triggerType === 'function' ? data.triggerType() : data.triggerType

            ;[...factGroup.querySelectorAll('option')].forEach((opt) => {
                if (!factSubjectAvailable(opt.value, currentTrigger) && condition.subject !== opt.value) {
                    opt.remove()
                }
            })

            if (factGroup.children.length === 0) {
                factGroup.remove()
            }

            /** The choices an operand is picked from, for the subjects whose operand is a choice. */
            function operandChoices(subject) {
                if (GROUP_SUBJECTS.includes(subject)) {
                    return (catalogs.contactGroups || []).map((group) => ({ value: group.id, label: group.name }))
                }

                // A dropdown / multi-select Custom Field: its own options, by stable id.
                const customField = optionSubject(subject, catalogs)

                if (customField) {
                    return (customField.options || []).map((option) => ({ value: option.id, label: option.label }))
                }

                const meta = FACT_SUBJECTS[subject]

                if (!meta) {
                    return null
                }

                if (meta.kind === 'reference') {
                    // A stage, named with its pipeline so two pipelines' "Booked" differ.
                    const pipelines = catalogs.crmPipelines || []

                    return (catalogs.crmStages || [])
                        .filter((stage) => !stage.archived)
                        .map((stage) => {
                            const pipeline = pipelines.find((candidate) => String(candidate.id) === String(stage.pipeline_id))

                            return { value: stage.id, label: pipeline ? `${pipeline.name} — ${stage.name}` : stage.name }
                        })
                }

                return meta.kind === 'choice' ? Object.entries(meta.values).map(([value, label]) => ({ value, label })) : null
            }

            function syncOperators() {
                const subject = subjectSelect.value
                const previous = operatorSelect.value
                operatorSelect.innerHTML = ''
                subjectOperators(subject, catalogs).forEach((op) => {
                    const opt = el('option', null, operatorLabel(subject, op, catalogs))
                    opt.value = op
                    operatorSelect.appendChild(opt)
                })

                if ([...operatorSelect.options].some((opt) => opt.value === previous)) {
                    operatorSelect.value = previous
                }

                help.hidden = subject !== REPLIED_SUBJECT
            }

            function syncOperand() {
                const subject = subjectSelect.value
                const takesValue = needsOperand(operatorSelect.value)
                const choices = operandChoices(subject)
                const isChoice = choices !== null

                if (isChoice) {
                    const previous = operandGroupSelect.value
                    fillSelect(operandGroupSelect, choices, 'value', 'label', null)

                    if ([...operandGroupSelect.options].some((opt) => opt.value === previous)) {
                        operandGroupSelect.value = previous
                    }
                }

                operandWrap.hidden = !takesValue || isChoice
                operandGroupWrap.hidden = !takesValue || !isChoice
                operandInput.type = isDateSubject(subject, catalogs) ? 'date' : (isNumberSubject(subject, catalogs) ? 'number' : 'text')
            }

            subjectSelect.addEventListener('change', () => {
                syncOperators()
                syncOperand()
            })
            operatorSelect.addEventListener('change', syncOperand)

            row.querySelector('[data-role="wf-remove-condition"]').addEventListener('click', () => {
                row.remove()
                syncLimit()
            })

            subjectSelect.value = condition.subject || REPLIED_SUBJECT

            if (subjectSelect.value === '') {
                // A stored subject this Business no longer offers (a deleted
                // field): keep it visible and honest instead of silently
                // swapping in another subject.
                const orphan = el('option', null, String(condition.subject).startsWith('contact.has_tag:') ? 'A tag that no longer exists' : 'A field that no longer exists')
                orphan.value = condition.subject
                subjectSelect.appendChild(orphan)
                subjectSelect.value = condition.subject
            }

            syncOperators()
            operatorSelect.value = condition.operator && [...operatorSelect.options].some((o) => o.value === condition.operator)
                ? condition.operator
                : operatorSelect.options[0].value
            syncOperand()

            if (operandChoices(subjectSelect.value) !== null) {
                operandGroupSelect.value = condition.operand != null ? String(condition.operand) : ''
            } else {
                operandInput.value = condition.operand != null ? condition.operand : ''
            }

            list.appendChild(row)
            syncLimit()
        }

        list.innerHTML = ''
        const conditions = node.config.conditions || []

        if (conditions.length === 0 && !readOnly) {
            addRow({})
        } else {
            conditions.forEach(addRow)
        }

        matchSelect.addEventListener('change', syncLimit)
        addButton.addEventListener('click', () => addRow({}))
        syncLimit()
    }

    function readGeneric() {
        const config = {}
        formEl.querySelectorAll('[data-field]').forEach((field) => {
            config[field.dataset.field] = field.value
        })

        return config
    }

    function readWait() {
        const mode = formEl.querySelector('input[name="wf-wait-mode"]:checked').value

        if (mode === 'until_send_window') {
            return { mode, business_hours: formEl.querySelector('[data-field="business_hours"]').checked }
        }

        if (mode === 'until_datetime') {
            return { mode, at: formEl.querySelector('[data-field="at"]').value.replace('T', ' ') }
        }

        return {
            mode,
            amount: Number(formEl.querySelector('[data-field="amount"]').value),
            unit: formEl.querySelector('[data-field="unit"]').value,
        }
    }

    function readTrigger() {
        const checked = formEl.querySelector('input[name="wf-trigger-type"]:checked')
        const triggerType = checked ? checked.value : 'contact_created'
        const config = {
            trigger_type: triggerType,
            enrollment_policy: formEl.querySelector('[data-role="wf-enrollment-policy"]').value,
            enrollment_policy_source: formEl.querySelector('[data-field="enrollment_policy_source"]').value,
            // Preserve what the workflow already has: pack workflows continue past a failed step, and a save must not flip that.
            failure_policy: (currentNode && currentNode.config && currentNode.config.failure_policy) || 'halt',
        }

        if (triggerType === 'contact_date_reached') {
            const groupValue = formEl.querySelector('[data-role="wf-date-contact-group-select"]').value
            config.contact_group_id = groupValue ? Number(groupValue) : null
            const fieldValue = formEl.querySelector('[data-role="wf-date-field-select"]').value
            config.date_field_id = fieldValue ? Number(fieldValue) : null
            config.offset = formEl.querySelector('[data-role="wf-offset-select"]').value
            config.send_at = formEl.querySelector('[data-field="send_at"]').value
        } else if (triggerType === 'contact_created') {
            config.source = formEl.querySelector('select[data-field="source"]').value
            const groupValue = formEl.querySelector('[data-role="wf-contact-group-select"]').value
            config.contact_group_id = groupValue ? Number(groupValue) : null
        } else if (triggerType === 'contact_tag_added' || triggerType === 'contact_tag_removed') {
            const tagValue = formEl.querySelector('[data-role="wf-tag-filter-select"]').value
            config.tag_id = tagValue ? Number(tagValue) : null
        } else if (triggerType === 'form_submitted' || triggerType === 'questionnaire_submitted') {
            const formValue = formEl.querySelector('[data-role="wf-form-filter-select"]').value
            config.form_id = formValue ? Number(formValue) : null
        } else if (['document_sent', 'document_signed', 'payment_succeeded', 'payment_failed'].includes(triggerType)) {
            const kind = formEl.querySelector('[data-role="wf-document-kind-select"]').value
            config.document_kind = kind || null
        } else if (triggerType === 'opportunity_stage_changed') {
            ;[
                ['pipeline_id', 'wf-crm-pipeline-select'],
                ['from_stage_id', 'wf-crm-from-stage-select'],
                ['to_stage_id', 'wf-crm-to-stage-select'],
            ].forEach(([key, role]) => {
                const value = formEl.querySelector(`[data-role="${role}"]`).value
                config[key] = value ? Number(value) : null
            })
        }

        // Location scope applies to every trigger: the whole business, one location,
        // or a chosen list. Exactly the keys of the chosen mode are sent.
        const scopeMode = formEl.querySelector('input[name="wf-scope-mode"]:checked').value
        config.scope_mode = scopeMode

        if (scopeMode === 'one') {
            const scopeValue = formEl.querySelector('[data-role="wf-location-scope-select"]').value
            config.business_location_id = scopeValue ? Number(scopeValue) : null
        } else if (scopeMode === 'selected') {
            config.business_location_ids = [...formEl.querySelectorAll('input[data-role="wf-scope-location"]:checked')].map((input) => Number(input.value))
        }

        return config
    }

    function readIfElse() {
        const conditions = []

        formEl.querySelectorAll('[data-role="wf-condition-row"]').forEach((row) => {
            const subject = row.querySelector('[data-role="wf-condition-subject"]').value
            const operator = row.querySelector('[data-role="wf-condition-operator"]').value
            const condition = { subject, operator }

            if (needsOperand(operator)) {
                // A subject whose operand is a choice (a group, a stage, a status) reads
                // its select; every other reads the text box.
                const operandWrapper = row.querySelector('[data-role="wf-condition-operand-group-wrapper"]')

                condition.operand = operandWrapper && !operandWrapper.hidden
                    ? row.querySelector('[data-role="wf-condition-operand-group"]').value
                    : row.querySelector('[data-role="wf-condition-operand"]').value
            }

            conditions.push(condition)
        })

        return { match: formEl.querySelector('[data-field="match"]').value, conditions }
    }

    function readUpdateContactField() {
        const fieldValue = formEl.querySelector('[data-role="wf-writable-field-select"]').value

        const value = formEl.querySelector('[data-field="value"]').value

        if (fieldValue.indexOf('cf:') === 0) {
            return { custom_field_id: Number(fieldValue.slice(3)), value }
        }

        return {
            field_id: fieldValue ? Number(fieldValue) : null,
            value,
        }
    }

    function readTagAction() {
        const tagValue = formEl.querySelector('[data-role="wf-tag-select"]').value

        return { tag_id: tagValue ? Number(tagValue) : null }
    }

    function save() {
        if (!currentNode || readOnly || saving) {
            return
        }

        let config

        if (currentNode.type === 'trigger') {
            config = readTrigger()
        } else if (currentNode.type === 'if_else') {
            config = readIfElse()
        } else if (currentNode.type === 'update_contact_field') {
            config = readUpdateContactField()
        } else if (currentNode.type === 'add_tag' || currentNode.type === 'remove_tag') {
            config = readTagAction()
        } else if (currentNode.type === 'wait') {
            config = readWait()
        } else if (currentNode.type === 'call_me_then_call_lead') {
            config = readCallMeThenCallLead()

            if (!config.staff_user_id || !config.from_selector) {
                showErrors([!config.staff_user_id ? 'Choose the staff member whose phone should ring.' : 'Choose the business phone number the lead will be called from.'])

                return
            }
        } else if (currentNode.type === 'end') {
            config = {}
        } else if (ACTION_TYPES.includes(currentNode.type)) {
            config = readAction(currentNode.type, formEl)
        } else {
            config = readGeneric()

            // A call task the node already creates (a Blueprint's "Call the lead" step) has no field here: keep it untouched.
            if (currentNode.type === 'internal_notification' && currentNode.config && currentNode.config.task) {
                config.task = currentNode.config.task
            }

            if (currentNode.type === 'internal_notification') {
                const picked = readStaffAlert()
                const existing = currentNode.config && currentNode.config.staff_alert ? currentNode.config.staff_alert : null
                const orphans = notifyEditor ? notifyEditor.orphans : []

                if (config.message.length > MESSAGE_LIMIT) {
                    showErrors([`The message can be at most ${MESSAGE_LIMIT} characters.`])

                    return
                }

                // A channel is chosen (or a staff alert was already saved) but nobody is selected: refuse, and keep the
                // last valid saved configuration instead of silently turning it into a team-wide in-app notice.
                if (picked.recipients.length === 0 && (picked.channels.length > 0 || existing)) {
                    showErrors(['Select at least one staff member.'])

                    return
                }

                // People are picked but no way to reach them: the engine would skip the step, so say so — unless that is
                // exactly how it was already saved.
                if (picked.recipients.length > 0 && picked.channels.length === 0 && !(existing && (existing.channels || []).length === 0)) {
                    showErrors(['Choose at least one way to send the alert: in-app, email or text.'])

                    return
                }

                if (picked.recipients.length > 0) {
                    // Everything else already saved on the alert stays; saved recipients no longer on the team stay too.
                    config.staff_alert = { ...(existing || {}), recipients: [...picked.recipients, ...orphans], channels: picked.channels }
                }

                // Keep every other saved field (including ones this form never shows).
                config = { ...(currentNode.config || {}), ...config }

                if (picked.recipients.length === 0) {
                    delete config.staff_alert
                }
            }
        }

        const node = currentNode
        saving = true
        onSave(node, config)
        close()
    }

    formEl.addEventListener('submit', (event) => {
        event.preventDefault()
        save()
    })

    saveButton.addEventListener('click', save)
    cancelButton.addEventListener('click', close)
    closeButton.addEventListener('click', close)

    deleteButton.addEventListener('click', () => {
        if (!currentNode) {
            return
        }

        const node = currentNode
        close()
        onDelete(node)
    })

    drawerEl.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault()
            close()
        }
    })

    return { open, close, isOpen, currentKey: () => (currentNode ? currentNode.key : null) }
}
