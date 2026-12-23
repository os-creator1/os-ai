{{-- Table search, filters, sorting and paging, and the approval queue's selection and keyboard. No network calls. --}}
<script>
document.addEventListener('DOMContentLoaded', function () {
    var root = document.querySelector('.mgseo');
    if (!root) return;
    var all = function (s, el) { return Array.prototype.slice.call((el || root).querySelectorAll(s)); };

    all('table[data-table]').forEach(function (table) {
        var body = table.tBodies[0], name = table.getAttribute('data-table'), page = 0, size = 25;
        var pager = root.querySelector('[data-pager="' + name + '"]');
        var controls = all('[data-for="' + name + '"]');
        function draw() {
            var rows = all('tr', body), shown = rows.filter(function (r) {
                return controls.every(function (c) {
                    var v = c.value.toLowerCase(), key = c.getAttribute('data-key');
                    return !v || (key ? (r.getAttribute('data-' + key) || '').toLowerCase() === v : r.textContent.toLowerCase().indexOf(v) > -1);
                });
            });
            var pages = Math.max(1, Math.ceil(shown.length / size));
            page = Math.min(page, pages - 1);
            rows.forEach(function (r) { r.hidden = true; });
            shown.slice(page * size, (page + 1) * size).forEach(function (r) { r.hidden = false; });
            if (pager) {
                pager.querySelector('[data-count]').textContent = shown.length + ' shown · page ' + (page + 1) + ' of ' + pages;
                pager.querySelector('[data-prev]').disabled = page === 0;
                pager.querySelector('[data-next]').disabled = page >= pages - 1;
            }
        }
        controls.forEach(function (c) { c.addEventListener('input', function () { page = 0; draw(); }); });
        if (pager) {
            pager.querySelector('[data-prev]').addEventListener('click', function () { page--; draw(); });
            pager.querySelector('[data-next]').addEventListener('click', function () { page++; draw(); });
        }
        all('th[data-sort]', table).forEach(function (th) {
            th.classList.add('s');
            th.tabIndex = 0;
            var sort = function () {
                var i = th.cellIndex, dir = th.getAttribute('aria-sort') === 'ascending' ? -1 : 1;
                all('th', table).forEach(function (h) { h.removeAttribute('aria-sort'); });
                th.setAttribute('aria-sort', dir === 1 ? 'ascending' : 'descending');
                all('tr', body).sort(function (a, b) {
                    var x = a.cells[i].getAttribute('data-v'), y = b.cells[i].getAttribute('data-v');
                    if (x === null) x = a.cells[i].textContent.trim();
                    if (y === null) y = b.cells[i].textContent.trim();
                    if (x === '' || y === '') return x === y ? 0 : (x === '' ? 1 : -1);
                    var n = parseFloat(x), m = parseFloat(y);
                    return dir * (!isNaN(n) && !isNaN(m) ? n - m : x.localeCompare(y));
                }).forEach(function (r) { body.appendChild(r); });
                page = 0; draw();
            };
            th.addEventListener('click', sort);
            th.addEventListener('keydown', function (e) { if (e.key === 'Enter') sort(); });
        });
        draw();
    });

    all('[data-check-all]').forEach(function (box) {
        box.addEventListener('change', function () {
            all('input[data-check="' + box.getAttribute('data-check-all') + '"]').forEach(function (c) {
                if (!c.closest('[hidden]')) c.checked = box.checked;
            });
        });
    });

    var queue = root.querySelector('.aq');
    if (!queue) return;
    var items = all('[data-item]', queue), filter = 'all', clientSel = root.querySelector('[data-client-filter]'), handSel = root.querySelector('[data-handling-filter]'), search = root.querySelector('[data-queue-search]');
    var bulk = root.querySelector('.bulk');
    function visible() { return items.filter(function (i) { return !i.hidden; }); }
    function open(uid, mobile) {
        items.forEach(function (i) { i.classList.toggle('on', i.getAttribute('data-item') === uid); });
        all('[data-detail]', queue).forEach(function (d) { d.hidden = d.getAttribute('data-detail') !== uid; });
        if (mobile) queue.classList.add('det');
    }
    function apply() {
        items.forEach(function (i) {
            var ok = filter === 'all' || (filter === 'high' ? ['high', 'critical'].indexOf(i.dataset.priority) > -1 : i.dataset.category === filter);
            if (clientSel && clientSel.value) ok = ok && i.dataset.client === clientSel.value;
            if (handSel && handSel.value) ok = ok && i.dataset.handling === handSel.value;
            if (search && search.value) ok = ok && i.textContent.toLowerCase().indexOf(search.value.toLowerCase()) > -1;
            i.hidden = !ok;
            if (!ok) { var c = i.querySelector('input'); if (c) c.checked = false; }
        });
        var first = visible()[0];
        open(first ? first.getAttribute('data-item') : null, false);
        var none = root.querySelector('[data-none]');
        if (none) none.hidden = !!first;
        count();
    }
    function count() {
        if (!bulk) return;
        var picked = items.map(function (i) { return i.querySelector('input:checked'); }).filter(Boolean);
        var cost = picked.reduce(function (s, c) { return s + Number(c.dataset.cost || 0); }, 0);
        bulk.hidden = picked.length === 0;
        bulk.querySelector('[data-picked]').textContent = picked.length + ' selected' + (cost ? ' · $' + (cost / 1e6).toFixed(2) + ' cost' : ' · free');
        bulk.dataset.cost = cost;
    }
    all('.chip[data-filter]').forEach(function (chip) {
        chip.addEventListener('click', function () {
            all('.chip[data-filter]').forEach(function (c) { c.classList.toggle('on', c === chip); });
            filter = chip.dataset.filter; apply();
        });
    });
    if (clientSel) clientSel.addEventListener('change', apply);
    if (handSel) handSel.addEventListener('change', apply);
    if (search) search.addEventListener('input', apply);
    items.forEach(function (i) {
        i.addEventListener('click', function (e) { if (e.target.tagName !== 'INPUT') open(i.getAttribute('data-item'), true); });
        i.addEventListener('keydown', function (e) { if (e.key === 'Enter') open(i.getAttribute('data-item'), true); });
        var c = i.querySelector('input'); if (c) c.addEventListener('change', count);
    });
    all('.backq', queue).forEach(function (b) { b.addEventListener('click', function () { queue.classList.remove('det'); }); });
    var free = root.querySelector('[data-select-free]');
    if (free) free.addEventListener('click', function () {
        visible().forEach(function (i) { var c = i.querySelector('input'); if (c) c.checked = !Number(c.dataset.cost || 0) && c.dataset.public !== '1'; });
        count();
    });
    if (bulk) bulk.addEventListener('submit', function (e) {
        var approving = e.submitter && e.submitter.value === 'approve';
        var cost = Number(bulk.dataset.cost || 0);
        var text = (approving ? 'Approve ' : 'Reject ') + bulk.querySelector('[data-picked]').textContent + '?' + (approving && cost ? ' This authorizes recurring or one-time spend of $' + (cost / 1e6).toFixed(2) + '.' : '');
        if (!window.confirm(text)) e.preventDefault();
    });
    document.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey || /INPUT|TEXTAREA|SELECT/.test(e.target.tagName)) return;
        var list = visible(), at = list.findIndex(function (i) { return i.classList.contains('on'); });
        var k = e.key.toLowerCase();
        if ((k === 'j' || k === 'k') && list.length) {
            var next = list[Math.max(0, Math.min(list.length - 1, at + (k === 'j' ? 1 : -1)))];
            open(next.getAttribute('data-item'), false); next.scrollIntoView({ block: 'nearest' }); e.preventDefault(); return;
        }
        var detail = queue.querySelector('[data-detail]:not([hidden])');
        if (!detail) return;
        var target = detail.querySelector('[data-key-' + k + ']');
        if (!target) return;
        e.preventDefault();
        if (k === 'e') { target.closest('details') && (target.closest('details').open = true); target.focus(); } else { target.click(); }
    });
    apply();
    if (location.hash) { var h = location.hash.slice(1); if (items.some(function (i) { return i.getAttribute('data-item') === h; })) open(h, true); }
});
</script>
