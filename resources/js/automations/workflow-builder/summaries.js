// Automations V2 (contract §13.1) — what each card SAYS.
//
// A card on the canvas is only useful if it tells a person what the step does
// for this contact, in plain language, without opening it: "Wait 2 days",
// "Text: “Hi {first_name}…”", "If the customer has not replied yet". This
// module turns a node's stored config into that sentence. It reads only the
// document and the Business catalogs the page was handed; it never shows an
// identifier, and an unfinished step reads as the thing still to do.
import { NODE_TYPES, CONTACT_SOURCE_LABELS, triggerTypeInfo } from './constants.js'
import { channelSummary } from './notify-editor.js'
import { businessFieldKey, customFieldId, describeCondition } from './conditions.js'

const EXCERPT_LENGTH = 90

function excerpt(text) {
    const clean = String(text || '').replace(/\s+/g, ' ').trim()

    return clean.length > EXCERPT_LENGTH ? `${clean.slice(0, EXCERPT_LENGTH - 1)}…` : clean
}

/** The staff member a "Call me" step rings, by name, or null when not chosen / no longer listed. */
export function callStaffName(catalogs, id) {
    const row = (catalogs.callStaff || catalogs.staff || []).find((member) => String(member.id) === String(id))

    return row ? row.name : null
}

/** The business number a "Call me" step calls the lead from, as shown to a person, or null. */
export function callNumber(catalogs, selector) {
    const row = (catalogs.voiceNumbers || []).find((number) => String(number.id) === String(selector))

    return row ? row.phone : null
}

function groupName(catalogs, id) {
    const group = (catalogs.contactGroups || []).find((row) => String(row.id) === String(id))

    return group ? group.name : null
}

function fieldLabel(rows, id) {
    const field = (rows || []).find((row) => String(row.id) === String(id))

    return field ? field.label : null
}

/** A CRM pipeline or stage name from the Business catalog, or null when not set or not found. */
function crmName(rows, id) {
    if (id === null || id === undefined || id === '') {
        return null
    }

    const row = (rows || []).find((candidate) => String(candidate.id) === String(id))

    return row ? row.name : null
}

/** A tag or form name from the Business catalog, or null when not set or not found. */
function namedRow(rows, id) {
    return crmName(rows, id)
}

/** "by email", "by text", "by email and text". */
function channelText(channels) {
    const list = Array.isArray(channels) ? channels : []
    const words = [list.includes('email') ? 'email' : null, list.includes('sms') ? 'text' : null].filter(Boolean)

    return words.length ? `by ${words.join(' and ')}` : '— choose how to send it'
}

function hasChannels(config) {
    return Array.isArray(config.channels) && config.channels.length > 0
}

/** The Location(s) a workflow is limited to, in words; null for the whole business. */
function scopeText(config, catalogs) {
    if (config.scope_mode === 'selected') {
        const names = (Array.isArray(config.business_location_ids) ? config.business_location_ids : [])
            .map((id) => namedRow(catalogs.locations, id))
            .filter(Boolean)

        return names.length ? names.join(', ') : null
    }

    return namedRow(catalogs.locations, config.business_location_id)
}

function plural(amount, unit) {
    const singular = unit.replace(/s$/, '')

    return Number(amount) === 1 ? `1 ${singular}` : `${amount} ${unit}`
}

function formatMoment(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(value || ''))

    if (!match) {
        return null
    }

    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]), Number(match[4]), Number(match[5]))

    return date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

function formatTime(value) {
    const match = /^(\d{2}):(\d{2})$/.exec(String(value || ''))

    if (!match) {
        return null
    }

    const date = new Date(2000, 0, 1, Number(match[1]), Number(match[2]))

    return date.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' })
}

/**
 * @returns {{ title: string, summary: string, incomplete: boolean }}
 */
export function summarize(node, catalogs) {
    const config = node.config || {}

    switch (node.type) {
        case NODE_TYPES.TRIGGER: {
            const trigger = summarizeTrigger(config, catalogs)
            const location = scopeText(config, catalogs)

            // "· Downtown" when limited to a Location, "· Downtown, Uptown" for a chosen
            // list; nothing for the whole business.
            return location && trigger.summary ? { ...trigger, summary: `${trigger.summary} · ${location}` } : trigger
        }

        case NODE_TYPES.MOVE_OPPORTUNITY: {
            const pipeline = crmName(catalogs.crmPipelines, config.pipeline_id)
            const stage = crmName(catalogs.crmStages, config.stage_id)

            return pipeline && stage
                ? { summary: `Move the opportunity to “${stage}” in ${pipeline}`, incomplete: false }
                : { summary: 'Choose a pipeline and a stage', incomplete: true }
        }

        case NODE_TYPES.SEND_BOOKING_LINK: {
            const type = namedRow(catalogs.bookingTypes, config.booking_type_id)

            return type
                ? { summary: `Send the “${type}” booking link ${channelText(config.channels)}`, incomplete: !hasChannels(config) }
                : { summary: 'Choose a booking type to send', incomplete: true }
        }

        case NODE_TYPES.SEND_FORM:
        case NODE_TYPES.SEND_QUESTIONNAIRE: {
            const noun = node.type === NODE_TYPES.SEND_FORM ? 'form' : 'questionnaire'
            const form = namedRow(catalogs.forms, config.form_id)

            return form
                ? { summary: `Send the ${noun} “${form}” ${channelText(config.channels)}`, incomplete: !hasChannels(config) }
                : { summary: `Choose a ${noun} to send`, incomplete: true }
        }

        case NODE_TYPES.CREATE_SEND_PROPOSAL: {
            const item = namedRow(catalogs.catalogItems, config.catalog_item_id)
            const title = String(config.title || '').trim()

            if (!title || !item) {
                return { summary: !title ? 'Give the proposal a title' : 'Choose a product or package', incomplete: true }
            }

            const deposit = config.payment_schedule === 'deposit' ? ` · ${config.deposit_percent}% deposit` : ''

            return { summary: `Email “${excerpt(title)}” (${item})${deposit}`, incomplete: false }
        }

        case NODE_TYPES.REQUEST_PAYMENT: {
            if (config.source === 'document') {
                return { summary: 'Email a payment link for this workflow’s document', incomplete: false }
            }

            const title = String(config.title || '').trim()
            const item = namedRow(catalogs.catalogItems, config.catalog_item_id)
            const amount = config.amount_minor ? (Number(config.amount_minor) / 100).toFixed(2) : null

            if (!title || (!item && !amount)) {
                return { summary: !title ? 'Give the invoice a title' : 'Choose a product or enter an amount', incomplete: true }
            }

            return { summary: `Invoice “${excerpt(title)}” — ${item || amount}`, incomplete: false }
        }

        case NODE_TYPES.SEND_SMS:
            return config.body && String(config.body).trim() !== ''
                ? { summary: `“${excerpt(config.body)}”`, incomplete: false }
                : { summary: 'Write the message to send', incomplete: true }

        case NODE_TYPES.INTERNAL_NOTIFICATION: {
            if (!config.message || String(config.message).trim() === '') {
                return { summary: 'Write what your team should be told', incomplete: true }
            }

            // A chosen alert reads as how and to whom ("In-app, email, text · 1 person"); a step saved before staff could
            // be chosen still notifies the owner and members with access, in-app and by email.
            const alert = config.staff_alert

            return alert && typeof alert === 'object'
                ? { summary: channelSummary(alert, (catalogs.staff || []).map((member) => Number(member.id))), incomplete: false }
                : { summary: 'In-app, email · owner and team', incomplete: false }
        }

        case NODE_TYPES.CALL_ME_THEN_CALL_LEAD: {
            const who = callStaffName(catalogs, config.staff_user_id)
            const from = callNumber(catalogs, config.from_selector)

            return who && from
                ? { summary: `Ring ${who} in the app, then call the lead from ${from}`, incomplete: false }
                : { summary: 'Choose who to ring and which business number to call from', incomplete: true }
        }

        case NODE_TYPES.SEND_EMAIL:
            return config.subject && String(config.subject).trim() !== '' && ((config.body && String(config.body).trim() !== '') || (config.email_json && String(config.email_json).trim() !== ''))
                ? { summary: `“${excerpt(config.subject)}”`, incomplete: false }
                : { summary: 'Write the email subject and message', incomplete: true }

        case NODE_TYPES.ADD_TAG:
        case NODE_TYPES.REMOVE_TAG: {
            const tag = namedRow(catalogs.tags, config.tag_id)
            const verb = node.type === NODE_TYPES.ADD_TAG ? 'Add' : 'Remove'

            return tag
                ? { summary: `${verb} the tag “${tag}”`, incomplete: false }
                : { summary: 'Choose a tag', incomplete: true }
        }

        case NODE_TYPES.UPDATE_CONTACT_FIELD: {
            const label = config.custom_field_id != null
                ? fieldLabel(catalogs.customFields || [], config.custom_field_id)
                : fieldLabel(catalogs.writableFields, config.field_id)

            if (!label) {
                return { summary: 'Choose a field to update', incomplete: true }
            }

            return String(config.value || '') === ''
                ? { summary: `Clear ${label}`, incomplete: false }
                : { summary: `Set ${label} to “${excerpt(config.value)}”`, incomplete: false }
        }

        case NODE_TYPES.WAIT:
            if (config.mode === 'until_send_window') {
                return { summary: config.business_hours ? 'Until business hours open (never overnight)' : 'Until a good time to message (never overnight)', incomplete: false }
            }

            if (config.mode === 'until_datetime') {
                const moment = formatMoment(config.at)

                return moment
                    ? { summary: `Until ${moment}`, incomplete: false }
                    : { summary: 'Choose when to continue', incomplete: true }
            }

            return Number(config.amount) > 0 && config.unit
                ? { summary: `Wait ${plural(config.amount, config.unit)}`, incomplete: false }
                : { summary: 'Choose how long to wait', incomplete: true }

        case NODE_TYPES.IF_ELSE: {
            const conditions = Array.isArray(config.conditions) ? config.conditions : []

            if (conditions.length === 0) {
                return { summary: 'Add a condition to check', incomplete: true }
            }

            const joiner = config.match === 'any' ? ' or ' : ' and '
            // Read as one sentence after "If": built-in subjects go lower-case
            // ("If customer has not replied yet and first name is …"), while a
            // custom field keeps the capitals its Business gave its label.
            const sentence = conditions
                .map((condition) => {
                    const text = describeCondition(condition, catalogs)

                    const isFieldCondition = customFieldId(condition && condition.subject) !== null || businessFieldKey(condition && condition.subject) !== null

                    return isFieldCondition ? text : text.charAt(0).toLowerCase() + text.slice(1)
                })
                .join(joiner)

            return { summary: `If ${sentence}`, incomplete: false }
        }

        case NODE_TYPES.END:
            return { summary: 'The workflow stops here for this contact', incomplete: false }

        default:
            return { summary: '', incomplete: false }
    }
}

function documentKindText(kind) {
    return kind === 'invoice' ? 'an invoice' : kind === 'proposal' ? 'a proposal or contract' : 'a proposal, contract or invoice'
}

function summarizeTrigger(config, catalogs) {
    const info = triggerTypeInfo(config.trigger_type)

    if (!info) {
        return { title: 'Trigger', summary: 'Choose what starts this workflow', incomplete: true }
    }

    const group = groupName(catalogs, config.contact_group_id)

    switch (info.value) {
        case 'contact_created': {
            const when = group ? `When a contact is added to ${group}` : 'When any new contact is added'
            const source = config.source && config.source !== 'any' ? ` · ${CONTACT_SOURCE_LABELS[config.source] || ''}` : ''

            return { title: info.title, summary: `${when}${source}`, incomplete: false }
        }

        case 'message_received':
            return { title: info.title, summary: 'When a contact texts your business', incomplete: false }

        case 'contact_date_reached': {
            const field = fieldLabel(catalogs.dateFields, config.date_field_id)

            if (!group || !field) {
                return { title: info.title, summary: 'Choose a group and a date field', incomplete: true }
            }

            const time = formatTime(config.send_at)
            const when = !config.offset || config.offset === '0 day' ? 'On' : `${config.offset} before`

            return {
                title: info.title,
                summary: `${when} ${field} · ${group}${time ? ` · at ${time}` : ''}`,
                incomplete: false,
            }
        }

        case 'manual_enrollment':
            return { title: info.title, summary: 'When you add a contact to this workflow', incomplete: false }

        case 'opportunity_created':
            return { title: info.title, summary: 'When a new opportunity is added, in any pipeline', incomplete: false }

        case 'opportunity_stage_changed': {
            const pipeline = crmName(catalogs.crmPipelines, config.pipeline_id)
            const from = crmName(catalogs.crmStages, config.from_stage_id)
            const to = crmName(catalogs.crmStages, config.to_stage_id)

            let move = 'When an opportunity moves stage'

            if (from && to) {
                move = `When an opportunity moves from ${from} to ${to}`
            } else if (to) {
                move = `When an opportunity moves to ${to}`
            } else if (from) {
                move = `When an opportunity leaves ${from}`
            }

            return { title: info.title, summary: `${move}${pipeline ? ` · ${pipeline}` : ''}`, incomplete: false }
        }

        case 'opportunity_won':
            return { title: info.title, summary: 'When an opportunity is marked won', incomplete: false }

        case 'opportunity_lost':
            return { title: info.title, summary: 'When an opportunity is marked lost', incomplete: false }

        case 'contact_tag_added':
        case 'contact_tag_removed': {
            const tag = namedRow(catalogs.tags, config.tag_id)
            const verb = info.value === 'contact_tag_added' ? 'added to' : 'removed from'

            return { title: info.title, summary: tag ? `When “${tag}” is ${verb} a contact` : `When any tag is ${verb} a contact`, incomplete: false }
        }

        case 'form_submitted': {
            const form = namedRow(catalogs.forms, config.form_id)

            return { title: info.title, summary: form ? `When “${form}” is submitted` : 'When any form is submitted', incomplete: false }
        }

        case 'questionnaire_submitted': {
            const form = namedRow(catalogs.forms, config.form_id)

            return { title: info.title, summary: form ? `When “${form}” is submitted` : 'When any questionnaire is submitted', incomplete: false }
        }

        case 'document_sent':
        case 'document_signed': {
            const verb = info.value === 'document_sent' ? 'sent' : 'signed'

            return { title: info.title, summary: `When ${documentKindText(config.document_kind)} is ${verb}`, incomplete: false }
        }

        case 'payment_succeeded':
        case 'payment_failed': {
            const verb = info.value === 'payment_succeeded' ? 'succeeds' : 'fails'

            return { title: info.title, summary: `When a payment for ${documentKindText(config.document_kind)} ${verb}`, incomplete: false }
        }

        case 'appointment_scheduled':
            return { title: info.title, summary: 'When an appointment is booked for a contact', incomplete: false }

        case 'appointment_cancelled':
            return { title: info.title, summary: 'When an appointment is cancelled', incomplete: false }

        case 'appointment_rescheduled':
            return { title: info.title, summary: 'When an appointment is moved to another time', incomplete: false }

        default:
            return { title: info.title, summary: '', incomplete: false }
    }
}
