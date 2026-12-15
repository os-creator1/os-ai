// "Notify your team" step editor — the message surface with inline merge-field chips, the channel cards, the
// recipient rows and the live preview. It owns presentation only: the saved value is still the plain
// `{{group.key}}` text in the hidden textarea [data-field="message"] and the `staff_alert` the drawer reads from the
// `wf-staff-member` / `wf-staff-channel` inputs, so the engine, the delivery ledger and every saved workflow are
// untouched. Elements are built with textContent, never innerHTML.
import { el } from './dom.js'

export const MESSAGE_LIMIT = 255

const TOKEN = /\{\{[^{}]{1,80}\}\}/g
const ZWSP = /​/g
const CHANNEL_LABELS = { in_app: 'In-app', email: 'Email', sms: 'Text' }
const FORMAT_LABELS = CHANNEL_LABELS

// Fictional sample lead: never a real contact, and never another business's.
const SAMPLE = {
    'contact.first_name': 'Sam',
    'contact.last_name': 'Rivera',
    'contact.full_name': 'Sam Rivera',
    'contact.name': 'Sam Rivera',
    'contact.email': 'sam@example.com',
    'contact.phone': '+14155550142',
    'contact.event_date': '13 Jun 2026',
    'contact.event_type': 'Wedding',
    'contact.company': 'Rivera Events',
    'location.name': 'Main location',
}
// The single-brace forms the runtime still understands for older messages.
// (exactly ContactMergeFields::LEGACY_ALIASES: first_name, last_name, company, business_name)
const LEGACY = { first_name: 'Sam', last_name: 'Rivera', company: 'Rivera Events' }

export function initials(name) {
    const words = String(name || '').trim().split(/\s+/).filter(Boolean)

    if (words.length === 0) {
        return '?'
    }

    return (words.length === 1 ? words[0].slice(0, 2) : words[0][0] + words[words.length - 1][0]).toUpperCase()
}

/** "In-app, email, text · 1 person" — also what the canvas card says once the step is saved. */
export function channelSummary(staffAlert, knownIds) {
    const channels = Array.isArray(staffAlert.channels) ? staffAlert.channels : []
    const ids = (Array.isArray(staffAlert.recipients) ? staffAlert.recipients : []).map(Number)
    const count = knownIds ? ids.filter((id) => knownIds.includes(id)).length : ids.length
    const names = ['in_app', 'email', 'sms'].filter((channel) => channels.includes(channel)).map((channel, index) => {
        const label = CHANNEL_LABELS[channel]

        return index === 0 ? label : label.toLowerCase()
    })

    return `${names.length > 0 ? names.join(', ') : 'No channel chosen'} · ${count} ${count === 1 ? 'person' : 'people'}`
}

function mergeSvg(path, size = 14) {
    const ns = 'http://www.w3.org/2000/svg'
    const svg = document.createElementNS(ns, 'svg')
    svg.setAttribute('viewBox', '0 0 24 24')
    svg.setAttribute('width', String(size))
    svg.setAttribute('height', String(size))
    svg.setAttribute('fill', 'none')
    svg.setAttribute('stroke', 'currentColor')
    svg.setAttribute('stroke-width', '1.8')
    svg.setAttribute('stroke-linecap', 'round')
    svg.setAttribute('stroke-linejoin', 'round')
    svg.setAttribute('aria-hidden', 'true')
    const p = document.createElementNS(ns, 'path')
    p.setAttribute('d', path)
    svg.appendChild(p)

    return svg
}

export function mountNotifyEditor({ formEl, node, catalogs, onChange }) {
    const root = formEl.querySelector('[data-role="wf-notify"]')

    if (!root) {
        return null
    }

    const editor = root.querySelector('[data-role="wf-notify-text"]')
    const store = root.querySelector('[data-field="message"]')
    const listEl = root.querySelector('[data-role="wf-staff-list"]')
    const staff = catalogs.staff || []
    const saved = node.config && node.config.staff_alert ? node.config.staff_alert : {}
    const savedRecipients = (saved.recipients || []).map(Number)
    const savedChannels = saved.channels || []
    const businessName = catalogs.businessName || 'Your business'
    let savedRange = null
    let previewFormat = null

    // token -> the label the picker shows for it (any group, offered or not, so a saved chip always reads properly).
    const labels = {}
    formEl.querySelectorAll('[data-merge-insert]').forEach((button) => {
        labels[button.getAttribute('data-merge-insert')] = button.textContent.trim()
    })

    // Archived custom fields still resolve at send time; the picker lists them (data-extra) but doesn't offer them.
    const extra = new Set()
    formEl.querySelectorAll('[data-merge-picker][data-extra]').forEach((picker) => {
        try {
            JSON.parse(picker.getAttribute('data-extra') || '[]').forEach((token) => extra.add(String(token)))
        } catch (error) { /* a malformed list only means no extra tokens */ }
    })

    function chipFor(token) {
        const inner = token.slice(2, -2).trim()
        const label = labels[token] || labels[`{{${inner}}}`]
        const known = Boolean(label) || extra.has(token) || extra.has(`{{${inner}}}`)
        const chip = el('span', `wf-var${known ? '' : ' is-unknown'}`, label || inner)
        chip.contentEditable = 'false'
        chip.dataset.token = token
        chip.title = known ? token : `${token} isn't a field you can use here — it will be left blank`

        return chip
    }

    function parse(text) {
        const fragment = document.createDocumentFragment()
        let last = 0

        String(text).replace(TOKEN, (token, offset) => {
            if (offset > last) {
                fragment.appendChild(document.createTextNode(text.slice(last, offset)))
            }

            fragment.appendChild(chipFor(token))
            last = offset + token.length

            return token
        })

        if (last < text.length) {
            fragment.appendChild(document.createTextNode(text.slice(last)))
        }

        return fragment
    }

    function serialize(container) {
        let out = ''

        container.childNodes.forEach((child) => {
            if (child.nodeType === Node.TEXT_NODE) {
                out += child.nodeValue
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                if (child.dataset && child.dataset.token) {
                    out += child.dataset.token
                } else if (child.nodeName === 'BR') {
                    out += '\n'
                } else {
                    out += serialize(child)
                }
            }
        })

        return out.replace(ZWSP, '').replace(/ /g, ' ')
    }

    function value() {
        return serialize(editor)
    }

    // ---- preview -------------------------------------------------------------------------------------------------

    function sampleFor(token) {
        const key = token.slice(2, -2).trim()

        if (key === 'business.name') {
            return businessName
        }

        if (Object.prototype.hasOwnProperty.call(SAMPLE, key)) {
            return SAMPLE[key]
        }

        // A field the sample lead has no value for: what the runtime would leave blank is shown as its label.
        return labels[token] ? `[${labels[token]}]` : ''
    }

    function renderMessage(text) {
        return text
            .replace(TOKEN, (token) => sampleFor(token))
            .replace(/(?<!\{)\{(first_name|last_name|company|business_name)\}(?!\})/g, (match, key) => (key === 'business_name' ? businessName : LEGACY[key]))
            .trim()
    }

    function selectedChannels() {
        return Array.from(root.querySelectorAll('[data-role="wf-staff-channel"]:checked')).map((box) => box.value)
    }

    // The same body StaffAlertDispatcher builds: the note, the business, then only the lead facts that have a value.
    function bodyLines() {
        return [
            `Business: ${businessName}`,
            `Lead: ${SAMPLE['contact.full_name']}`,
            `Phone: ${SAMPLE['contact.phone']}`,
            `Email: ${SAMPLE['contact.email']}`,
            `Event date: ${SAMPLE['contact.event_date']}`,
            `Event type: ${SAMPLE['contact.event_type']}`,
        ]
    }

    // Nobody picked: the step keeps its original behaviour (no `staff_alert` is saved) — the original notification goes to
    // the owner and team members with access, in-app AND by email, naming the contact only by a masked phone.
    function isDefaultPath() {
        // A step whose saved alert still names (departed) recipients is saved with a staff_alert, so it is not the default path.
        return rows.every(({ box }) => !box.checked) && orphans.length === 0
    }

    function maskedSamplePhone() {
        const digits = SAMPLE['contact.phone'].replace(/\D/g, '')

        return '*'.repeat(Math.max(0, digits.length - 4)) + digits.slice(-4)
    }

    function renderPreview() {
        const original = isDefaultPath()
        const channels = original ? ['in_app', 'email'] : selectedChannels()
        const formats = channels.length > 0 ? channels : ['in_app']
        const formatsEl = root.querySelector('[data-role="wf-notify-formats"]')

        if (!formats.includes(previewFormat)) {
            previewFormat = formats[0]
        }

        formatsEl.textContent = ''
        formatsEl.hidden = formats.length < 2
        formats.forEach((format) => {
            const button = el('button', `wf-notify__format${format === previewFormat ? ' is-on' : ''}`, FORMAT_LABELS[format])
            button.type = 'button'
            button.setAttribute('aria-pressed', format === previewFormat ? 'true' : 'false')
            button.addEventListener('click', () => {
                previewFormat = format
                renderPreview()
            })
            formatsEl.appendChild(button)
        })

        const message = renderMessage(value()) || 'Your message appears here'
        const workflowName = catalogs.workflowName || 'Workflow'
        const meta = {
            in_app: 'MotionGrove · now',
            email: `Email · subject “${businessName}: ${original ? workflowName : 'new lead'}”`,
            sms: 'Text · from the platform alert number',
        }[previewFormat]

        root.querySelector('[data-role="wf-notify-preview-meta"]').textContent = meta
        root.querySelector('[data-role="wf-notify-preview-title"]').textContent = message

        const body = root.querySelector('[data-role="wf-notify-preview-body"]')
        body.textContent = ''
        const lines = original ? [`Business: ${businessName}`, `Workflow: ${workflowName}`, `Contact: ${maskedSamplePhone()}`] : bodyLines()
        lines.forEach((line, index) => {
            if (index > 0) {
                body.appendChild(document.createElement('br'))
            }

            body.appendChild(document.createTextNode(line))
        })
        root.querySelector('[data-role="wf-notify-preview"]').dataset.format = previewFormat
    }

    // ---- message editor ------------------------------------------------------------------------------------------

    let lastGood = ''

    // Composition keyboards (Android, IME) can insert past beforeinput's reach: put back the last valid message, so the
    // character that did not fit is the one that is refused (never the end of the message), with the caret kept at its offset.
    function clamp() {
        if (value().length <= MESSAGE_LIMIT) {
            lastGood = value()

            return
        }

        const selection = window.getSelection()
        const before = selection && selection.rangeCount > 0 && editor.contains(selection.anchorNode) ? selection.getRangeAt(0).cloneRange() : null
        let offset = 0

        if (before) {
            const head = document.createRange()
            head.selectNodeContents(editor)
            head.setEnd(before.startContainer, before.startOffset)
            const holder = document.createElement('div')
            holder.appendChild(head.cloneContents())
            offset = serialize(holder).length - (value().length - lastGood.length)
        }

        editor.textContent = ''
        editor.appendChild(parse(lastGood))

        // Caret: walk the restored content to the serialized offset (a chip counts as its whole token).
        const target = Math.max(0, Math.min(offset, lastGood.length))
        let seen = 0
        const caret = document.createRange()
        caret.selectNodeContents(editor)
        caret.collapse(false)

        for (const child of Array.from(editor.childNodes)) {
            const length = child.nodeType === Node.TEXT_NODE ? child.nodeValue.length : (child.dataset.token || '').length

            if (seen + length >= target) {
                if (child.nodeType === Node.TEXT_NODE) {
                    caret.setStart(child, target - seen)
                } else {
                    caret.setStartAfter(child)
                }

                caret.collapse(true)
                break
            }

            seen += length
        }

        if (selection && document.activeElement === editor) {
            selection.removeAllRanges()
            selection.addRange(caret)
        }
    }

    // Undo/redo. The browser's own undo stack cannot see the programmatic edits above (paste, cut, inserted chips), so
    // the editor keeps its own: a snapshot per edit, with a run of plain typing or deleting folded into one step.
    const history = []
    let at = -1
    let restoring = false
    let lastKind = ''
    let lastAt = 0

    function snapshot(kind) {
        if (restoring) {
            return
        }

        // An edit that left the content as it was (a refused overflow, say) is not a step.
        if (editor.innerHTML === history[at]) {
            return
        }

        const now = Date.now()

        if (kind && kind === lastKind && now - lastAt < 1000 && at === history.length - 1 && at > 0) {
            history[at] = editor.innerHTML
        } else {
            history.splice(at + 1)
            history.push(editor.innerHTML)

            if (history.length > 100) {
                history.shift()
            }

            at = history.length - 1
        }

        lastKind = kind || ''
        lastAt = now
    }

    function travel(step) {
        const next = at + step

        if (next < 0 || next >= history.length) {
            return
        }

        at = next
        lastKind = ''
        restoring = true

        try {
            restore()
        } finally {
            restoring = false
        }
    }

    function restore() {
        editor.innerHTML = history[at]

        // The caret needs a text position after a trailing chip.
        const tail = editor.lastChild

        if (tail && tail.dataset && tail.dataset.token) {
            editor.appendChild(document.createTextNode('​'))
            history[at] = editor.innerHTML
        }

        const caret = document.createRange()
        caret.selectNodeContents(editor)
        caret.collapse(false)
        const selection = window.getSelection()
        selection.removeAllRanges()
        selection.addRange(caret)
        savedRange = caret.cloneRange()
        changed()
    }

    function changed(kind) {
        clamp()
        snapshot(typeof kind === 'string' ? kind : '')
        // A browser can leave a lone <br> or newline behind after everything is deleted: that is an empty message.
        store.value = value().replace(/^\s+$/, '')
        store.dispatchEvent(new Event('input', { bubbles: true }))
        editor.classList.toggle('is-empty', store.value === '')
        renderPreview()
        onChange && onChange()
    }

    function saveRange() {
        const selection = window.getSelection()

        if (selection && selection.rangeCount > 0 && editor.contains(selection.anchorNode)) {
            savedRange = selection.getRangeAt(0).cloneRange()
        }
    }

    function currentRange() {
        const selection = window.getSelection()

        if (document.activeElement === editor && selection && selection.rangeCount > 0 && editor.contains(selection.anchorNode)) {
            return selection.getRangeAt(0)
        }

        if (savedRange && editor.contains(savedRange.startContainer)) {
            return savedRange
        }

        const end = document.createRange()
        end.selectNodeContents(editor)
        end.collapse(false)

        return end
    }

    function selectedLength(range) {
        const holder = document.createElement('div')
        holder.appendChild(range.cloneContents())

        return serialize(holder).length
    }

    function room(range) {
        return MESSAGE_LIMIT - value().length + selectedLength(range)
    }

    /** Insert text (tokens become chips) or a ready node at the caret; false when the limit would be passed. */
    function insert(content) {
        const range = currentRange()
        const holder = document.createElement('div')
        const fragment = typeof content === 'string' ? parse(content) : content
        holder.appendChild(fragment.cloneNode(true))

        if (serialize(holder).length > room(range)) {
            return false
        }

        range.deleteContents()
        const last = fragment.lastChild
        range.insertNode(fragment)

        // The caret needs a text position after a trailing chip.
        let after = last
        if (last && last.nodeType === Node.ELEMENT_NODE && !(last.nextSibling && last.nextSibling.nodeType === Node.TEXT_NODE)) {
            after = document.createTextNode('​')
            last.after(after)
        }

        editor.focus()
        const caret = document.createRange()

        if (after && after.nodeType === Node.TEXT_NODE) {
            caret.setStart(after, after.nodeValue.length)
        } else if (after) {
            caret.setStartAfter(after)
        }

        caret.collapse(true)
        const selection = window.getSelection()
        selection.removeAllRanges()
        selection.addRange(caret)
        savedRange = caret.cloneRange()
        editor.normalize()
        changed()

        return true
    }

    // The browser only offers undo for edits it made itself, so the shortcuts are answered here.
    editor.addEventListener('keydown', (event) => {
        if (!(event.ctrlKey || event.metaKey) || event.altKey || event.isComposing) {
            return
        }

        // The typed letter decides; only a non-Latin layout (Cyrillic, Greek) falls back to the physical key.
        const typed = event.key.toLowerCase()
        const key = /^[a-z]$/.test(typed) ? typed : event.code === 'KeyZ' ? 'z' : event.code === 'KeyY' ? 'y' : typed

        if (key === 'z' || key === 'y') {
            event.preventDefault()
            travel(key === 'y' || event.shiftKey ? 1 : -1)
        }
    })

    editor.addEventListener('beforeinput', (event) => {
        const type = event.inputType

        if (type === 'historyUndo' || type === 'historyRedo') {
            event.preventDefault()
            travel(type === 'historyUndo' ? -1 : 1)

            return
        }

        if (type === 'insertParagraph' || type === 'insertLineBreak') {
            event.preventDefault()
            insert('\n​')

            return
        }

        // The invisible caret anchor after a chip must not cost a second Backspace.
        if (type === 'deleteContentBackward') {
            const selection = window.getSelection()
            const range = selection && selection.rangeCount > 0 ? selection.getRangeAt(0) : null

            if (range && range.collapsed && range.startContainer.nodeType === Node.TEXT_NODE) {
                const text = range.startContainer
                const prev = text.previousSibling

                if (prev && prev.dataset && prev.dataset.token && text.nodeValue.slice(0, range.startOffset).replace(ZWSP, '') === '' && range.startOffset > 0) {
                    event.preventDefault()
                    prev.remove()
                    text.nodeValue = text.nodeValue.slice(range.startOffset)
                    changed()

                    return
                }
            }
        }

        if (type === 'insertFromPaste' || type === 'insertFromDrop' || type === 'insertFromYank') {
            event.preventDefault()

            return
        }

        if (type === 'insertText' || type === 'insertCompositionText') {
            const range = currentRange()

            if ((event.data || '').length > room(range) && type === 'insertText') {
                event.preventDefault()
            }
        }
    })

    editor.addEventListener('paste', (event) => {
        event.preventDefault()
        const text = (event.clipboardData || window.clipboardData).getData('text/plain').replace(/\r\n?/g, '\n')
        const space = Math.max(0, room(currentRange()))
        // Never cut a pasted token in half.
        let clipped = text.slice(0, space)
        const open = clipped.lastIndexOf('{{')

        if (open > clipped.lastIndexOf('}}') && text.length > clipped.length) {
            clipped = clipped.slice(0, open)
        }

        clipped && insert(clipped)
    })

    // Chips show a label but stand for a `{{group.key}}` token: copy and cut put the tokens on the clipboard (the browser
    // would copy only the label), and paste above turns them back into chips.
    function selectedRange() {
        const selection = window.getSelection()

        if (!selection || selection.rangeCount === 0 || selection.isCollapsed || !editor.contains(selection.anchorNode) || !editor.contains(selection.focusNode)) {
            return null
        }

        return selection.getRangeAt(0)
    }

    function toClipboard(event, cut) {
        const range = selectedRange()

        if (!range || !event.clipboardData) {
            return
        }

        const holder = document.createElement('div')
        holder.appendChild(range.cloneContents())
        event.clipboardData.setData('text/plain', serialize(holder))
        event.preventDefault()

        if (cut) {
            range.deleteContents()
            editor.normalize()
            changed()
        }
    }

    editor.addEventListener('copy', (event) => toClipboard(event, false))
    editor.addEventListener('cut', (event) => toClipboard(event, true))
    editor.addEventListener('drop', (event) => event.preventDefault())
    editor.addEventListener('input', (event) => changed(/^insert(Composition)?Text$/.test(event.inputType) ? 'type' : /^deleteContent(Backward|Forward)$/.test(event.inputType) ? 'delete' : ''))
    editor.addEventListener('keyup', saveRange)
    editor.addEventListener('mouseup', saveRange)
    editor.addEventListener('focusout', saveRange)

    // The picker's own script is pointed at nothing (data-default-target), so the chip goes in here, at the caret.
    root.addEventListener('click', (event) => {
        const item = event.target instanceof Element ? event.target.closest('[data-merge-insert]') : null

        if (!item) {
            return
        }

        insert(item.getAttribute('data-merge-insert')) || editor.focus()
    })

    // ---- channels ------------------------------------------------------------------------------------------------

    function syncChannels() {
        root.querySelectorAll('.wf-notify__channel').forEach((label) => {
            label.classList.toggle('is-on', label.querySelector('input').checked)
        })
        root.querySelector('[data-role="wf-notify-sms-note"]').hidden = !selectedChannels().includes('sms')
    }

    root.querySelectorAll('[data-role="wf-staff-channel"]').forEach((box) => {
        box.checked = savedChannels.includes(box.value)
        box.addEventListener('change', () => {
            syncChannels()
            renderPeopleState()
            renderPreview()
            onChange && onChange()
        })
        box.addEventListener('focus', () => box.closest('.wf-notify__channel').classList.add('is-focus'))
        box.addEventListener('blur', () => box.closest('.wf-notify__channel').classList.remove('is-focus'))
    })

    // ---- recipients ----------------------------------------------------------------------------------------------

    const rows = []

    staff.forEach((member) => {
        const wrap = el('div', 'wf-notify__member')
        const label = el('label', 'wf-notify__person')
        const box = el('input', 'wf-notify__sr')
        box.type = 'checkbox'
        box.value = String(member.id)
        box.dataset.role = 'wf-staff-member'
        box.checked = savedRecipients.includes(Number(member.id))

        const check = el('span', 'wf-notify__cb')
        check.setAttribute('aria-hidden', 'true')
        check.appendChild(mergeSvg('M5 12.5l4.5 4.5L19 7.5', 13))
        const avatar = el('span', 'wf-notify__avatar', initials(member.name))
        avatar.setAttribute('aria-hidden', 'true')
        const who = el('span', 'wf-notify__who')
        who.append(el('b', null, member.name), el('span', 'wf-notify__muted', member.role || ''))
        label.append(box, check, avatar, who)

        const warnings = el('div', 'wf-notify__warnings')
        wrap.append(label, warnings)
        listEl.appendChild(wrap)
        rows.push({ member, box, wrap, warnings })

        box.addEventListener('change', () => {
            renderPeopleState()
            renderPreview()
            onChange && onChange()
        })
        box.addEventListener('focus', () => wrap.classList.add('is-focus'))
        box.addEventListener('blur', () => wrap.classList.remove('is-focus'))
    })

    function warning(parts, addNumberUrl) {
        const line = el('div', 'wf-notify__warning')
        line.dataset.role = 'wf-staff-missing'
        line.appendChild(mergeSvg('M12 3.5a8.5 8.5 0 1 0 0 17 8.5 8.5 0 0 0 0-17zM12 7.5v5M12 16h.01', 17))
        const text = el('span', 'wf-notify__warning-text')
        text.append(document.createTextNode(parts[0]), el('b', null, parts[1]), document.createTextNode(parts[2]))
        line.appendChild(text)

        if (addNumberUrl) {
            const link = el('a', 'wf-notify__add', 'Add number')
            link.href = addNumberUrl
            link.target = '_blank'
            link.rel = 'noopener'
            link.setAttribute('aria-label', `Add a mobile number for ${parts[3]} (opens your account in a new tab)`)
            line.appendChild(link)
        }

        return line
    }

    // A recipient who can't receive a chosen channel is told so — never removed, and never switched off for the others.
    function renderPeopleState() {
        const channels = selectedChannels()

        rows.forEach(({ member, box, wrap, warnings }) => {
            wrap.classList.toggle('is-on', box.checked)
            warnings.textContent = ''

            if (!box.checked) {
                return
            }

            if (channels.includes('sms') && !member.has_mobile) {
                warnings.appendChild(warning(['No mobile number, so ', "texts can't reach them", '.', member.name], member.add_number_url || null))
            }

            if (channels.includes('email') && !member.has_email) {
                warnings.appendChild(warning(['No email address, so ', "emails can't reach them", '.', member.name], null))
            }
        })

        const none = rows.length > 0 && rows.every(({ box }) => !box.checked) && channels.length === 0
        root.querySelector('[data-role="wf-staff-default"]').hidden = !none
    }

    root.querySelector('[data-role="wf-staff-empty"]').hidden = staff.length > 0

    // Saved recipients who are no longer on this business's team are kept in the saved step (the engine never contacts
    // them) rather than dropped silently — and the person is told.
    const knownIds = staff.map((member) => Number(member.id))
    const orphans = savedRecipients.filter((id) => !knownIds.includes(id))
    const orphanEl = root.querySelector('[data-role="wf-staff-orphans"]')

    if (orphans.length > 0) {
        orphanEl.hidden = false
        const note = el('span', null, `${orphans.length} saved ${orphans.length === 1 ? 'recipient is' : 'recipients are'} no longer on this team and won't be contacted. They stay in the step unless you remove them. `)
        const remove = el('button', 'wf-notify__add', 'Remove them')
        remove.type = 'button'
        remove.dataset.role = 'wf-staff-orphans-remove'
        remove.addEventListener('click', () => {
            orphans.splice(0)
            orphanEl.hidden = true
            renderPreview()
            onChange && onChange()
        })
        orphanEl.textContent = ''
        orphanEl.append(note, remove)
    }

    // ---- first paint ---------------------------------------------------------------------------------------------

    editor.appendChild(parse(store.value || ''))
    lastGood = value()
    snapshot('')
    editor.classList.toggle('is-empty', store.value === '')
    syncChannels()
    renderPeopleState()
    renderPreview()

    return { orphans, focus: () => editor.focus({ preventScroll: true }), value, knownIds }
}
