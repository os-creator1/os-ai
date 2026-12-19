// Automations — the inline tag picker. It sits in front of the one <select> a tag
// step or tag trigger already has, and keeps that select as the source of truth
// (the drawer still reads `select.value`), so nothing downstream changes.
//
// Type to search this Business's tags; when nothing matches exactly a
// "+ Create “name”" row appears. Creating asks the server (which treats "VIP",
// "vip" and " Vip " as one tag), then selects the result straight away. Creating
// a tag attaches it to nobody, so it never starts an automation.
import { el } from './dom.js'

function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]')

    return meta ? meta.getAttribute('content') : ''
}

function pill(tag) {
    const node = el('span', `mg-tag${tag.archived ? ' mg-tag--archived' : ''}`, tag.archived ? `${tag.name} (archived)` : tag.name)
    node.style.setProperty('--tag', tag.color || '#6F6D67')
    node.setAttribute('data-role', 'tag-pill')

    return node
}

const norm = (value) => String(value || '').trim().toLowerCase()

/**
 * @param {{select: HTMLSelectElement, catalogs: {tags?: Array}, createUrl: string, placeholder: string, allowArchivedSelected?: boolean}} options
 */
export function mountTagPicker({ select, catalogs, createUrl, placeholder, includeArchived = false }) {
    if (!select || !select.parentNode) {
        return null
    }

    if (select._tagPicker) {
        select._tagPicker.remove()
    }

    catalogs.tags = catalogs.tags || []
    select.hidden = true

    const root = el('div', 'mg-tagpick')
    root.setAttribute('data-role', 'tag-picker')
    const field = el('div', 'mg-tagpick-field')
    const input = el('input', 'mg-tagpick-input')
    input.type = 'text'
    input.autocomplete = 'off'
    input.placeholder = placeholder
    input.setAttribute('role', 'combobox')
    input.setAttribute('aria-expanded', 'false')
    input.setAttribute('aria-label', placeholder)
    const list = el('ul', 'mg-tagpick-list')
    list.hidden = true
    list.setAttribute('role', 'listbox')
    const error = el('div', 'mg-tagpick-error')
    error.hidden = true
    error.setAttribute('role', 'alert')

    field.appendChild(input)
    root.append(field, list, error)
    select.insertAdjacentElement('afterend', root)
    select._tagPicker = root

    let active = -1
    let busy = false

    const byId = (id) => catalogs.tags.find((tag) => String(tag.id) === String(id))

    function renderSelected() {
        field.querySelectorAll('[data-role="tag-selected"]').forEach((node) => node.remove())
        const tag = select.value ? byId(select.value) : null

        input.placeholder = tag ? '' : placeholder

        if (!tag) {
            return
        }

        const holder = el('span', 'd-inline-flex align-items-center')
        holder.setAttribute('data-role', 'tag-selected')
        const shown = pill(tag)
        const remove = el('button', 'mg-tagpick-remove', '×')
        remove.type = 'button'
        remove.setAttribute('aria-label', `Remove ${tag.name}`)
        remove.addEventListener('click', () => choose(''))
        shown.appendChild(remove)
        holder.appendChild(shown)
        field.insertBefore(holder, input)
    }

    function choose(id) {
        select.value = id === '' ? '' : String(id)

        if (id !== '' && select.value !== String(id)) {
            const opt = el('option', null, (byId(id) || {}).name || String(id))
            opt.value = String(id)
            select.appendChild(opt)
            select.value = String(id)
        }

        select.dispatchEvent(new Event('change', { bubbles: true }))
        input.value = ''
        close()
        renderSelected()
    }

    function close() {
        list.hidden = true
        input.setAttribute('aria-expanded', 'false')
        active = -1
    }

    function rows() {
        const query = norm(input.value)
        const selected = select.value
        const matches = catalogs.tags
            .filter((tag) => includeArchived || !tag.archived || String(tag.id) === selected)
            .filter((tag) => query === '' || norm(tag.name).includes(query))
            .slice(0, 50)

        const exact = query !== '' && catalogs.tags.find((tag) => norm(tag.name) === query)

        return { matches, query, exact }
    }

    function render() {
        const { matches, query, exact } = rows()
        list.innerHTML = ''

        if (!select.value && placeholder === 'Any tag' && query === '') {
            // The trigger filter can stay "any tag"; nothing to add here.
        }

        matches.forEach((tag) => {
            const row = el('li')
            const button = el('button', 'mg-tagpick-opt')
            button.type = 'button'
            button.setAttribute('role', 'option')
            button.setAttribute('data-id', tag.id)
            button.appendChild(pill(tag))
            button.addEventListener('mousedown', (event) => event.preventDefault())
            button.addEventListener('click', () => choose(tag.id))
            row.appendChild(button)
            list.appendChild(row)
        })

        if (query !== '' && !exact) {
            const row = el('li')
            const button = el('button', 'mg-tagpick-opt mg-tagpick-opt--create', `+ Create “${input.value.trim()}”`)
            button.type = 'button'
            button.setAttribute('role', 'option')
            button.setAttribute('data-role', 'tag-create-option')
            button.addEventListener('mousedown', (event) => event.preventDefault())
            button.addEventListener('click', () => create(input.value.trim()))
            row.appendChild(button)
            list.appendChild(row)
        } else if (exact && exact.archived && !includeArchived && String(exact.id) !== select.value) {
            list.appendChild(el('li', 'mg-tagpick-msg', `“${exact.name}” is archived. Restore it in Settings → Tags to use it again.`))
        } else if (matches.length === 0) {
            list.appendChild(el('li', 'mg-tagpick-msg', 'No tags yet. Type a name to create one.'))
        }

        list.hidden = false
        input.setAttribute('aria-expanded', 'true')
        active = -1
    }

    async function create(name) {
        if (busy || name === '') {
            return
        }

        busy = true
        error.hidden = true

        try {
            const response = await fetch(createUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ name }),
            })
            const body = await response.json().catch(() => ({}))

            if (!response.ok || !body.tag) {
                error.textContent = body.message || (body.errors && Object.values(body.errors)[0][0]) || 'That tag could not be created. Try again.'
                error.hidden = false

                return
            }

            if (!byId(body.tag.id)) {
                catalogs.tags.push({ id: body.tag.id, name: body.tag.name, archived: false, color: body.tag.color })
            }

            choose(body.tag.id)
        } catch (failure) {
            error.textContent = 'That tag could not be created. Check your connection and try again.'
            error.hidden = false
        } finally {
            busy = false
        }
    }

    function move(delta) {
        const options = [...list.querySelectorAll('.mg-tagpick-opt')]

        if (options.length === 0) {
            return
        }

        active = (active + delta + options.length) % options.length
        options.forEach((opt, index) => opt.setAttribute('aria-selected', index === active ? 'true' : 'false'))
        options[active].scrollIntoView({ block: 'nearest' })
    }

    input.addEventListener('focus', render)
    input.addEventListener('input', () => {
        error.hidden = true
        render()
    })
    input.addEventListener('blur', () => setTimeout(close, 120))
    input.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault()
            list.hidden ? render() : move(1)
        } else if (event.key === 'ArrowUp') {
            event.preventDefault()
            move(-1)
        } else if (event.key === 'Enter') {
            event.preventDefault()
            const options = [...list.querySelectorAll('.mg-tagpick-opt')]
            const target = options[active] || (options.length === 1 ? options[0] : null)

            if (target) {
                target.click()
            }
        } else if (event.key === 'Escape') {
            close()
        } else if (event.key === 'Backspace' && input.value === '' && select.value) {
            choose('')
        }
    })

    renderSelected()

    return root
}

/**
 * Create (or reuse) a tag by name on the one canonical tag system — the same quick-create the pickers use — for a caller that
 * has its own control (the If/Else "has tag" condition). Resolves to the tag, or throws an Error with a message to show.
 */
export async function requestCreateTag(createUrl, name) {
    let response

    try {
        response = await fetch(createUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ name }),
        })
    } catch (failure) {
        throw new Error('That tag could not be created. Check your connection and try again.')
    }

    const body = await response.json().catch(() => ({}))

    if (!response.ok || !body.tag) {
        throw new Error(body.message || (body.errors && Object.values(body.errors)[0][0]) || 'That tag could not be created. Try again.')
    }

    return body.tag
}
