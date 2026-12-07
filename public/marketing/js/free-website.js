/* Free website preview page: save the request, then record what the visitor chose. No message is sent from here. */
(function () {
  'use strict';
  var card = document.getElementById('request');
  if (!card) { return; }
  var views = {};
  [].forEach.call(card.querySelectorAll('[data-view]'), function (el) { views[el.getAttribute('data-view')] = el; });
  var form = views.form;
  var tags = {};
  try { tags = JSON.parse(card.getAttribute('data-tags') || '{}') || {}; } catch (e) {}
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var STORE = 'mg_free_website_request';
  var saved = null;      // {uid, business, email, calendarUrl}
  var busy = false;
  var onThanks = card.getAttribute('data-thanks') === '1';
  function step(n) { try { if (window.mgStep) { window.mgStep(n); } else { (window.mgPendingSteps = window.mgPendingSteps || []).push(n); } } catch (e) {} }
  function track(kind, name) { try { if (window.fbq) { window[ 'fbq' ](kind, name); } } catch (e) {} }

  // A scheduled call: Meta "Schedule", fired only when the scheduler reports a STORED booking (never on opening or abandoning the
  // calendar), once per booking, and kept apart from "Lead" (the saved form request on the thank-you page). A booking is identified
  // by the server's opaque ref, not its start time: a cancelled slot can be booked again, and that is a different booking. With no
  // ref nothing is sent (better a missed count than one booking silently standing in for another).
  document.addEventListener('pb:confirmed', function (ev) {
    var ref = ev && ev.detail && ev.detail.ref;
    if (typeof ref !== 'string' || !/^[0-9a-f]{16,64}$/.test(ref)) { return; }
    var flag = 'mg_free_website_schedule_' + ref, sent = false;
    try { sent = sessionStorage.getItem(flag) === '1'; } catch (e) {}
    if (sent) { return; }
    try { if (window.fbq) { window['fbq']('track', 'Schedule', {}, { eventID: 'schedule_' + ref }); } } catch (e) {}
    try { sessionStorage.setItem(flag, '1'); } catch (e) {}
  });

  function store(v) { try { if (v) { sessionStorage.setItem(STORE, JSON.stringify(v)); } else { sessionStorage.removeItem(STORE); } } catch (e) {} }
  function load() { try { return JSON.parse(sessionStorage.getItem(STORE) || 'null'); } catch (e) { return null; } }
  // One key per form session: a double tap, a retry or an edit-and-resend is the same request on the server.
  function newKey() {
    if (window.crypto && crypto.randomUUID) { return crypto.randomUUID(); }
    return 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
  }
  var key = (load() || {}).key || newKey();

  function show(name) {
    Object.keys(views).forEach(function (k) { views[k].hidden = k !== name; });
  }
  function fill() {
    [].forEach.call(card.querySelectorAll('[data-biz]'), function (e) { e.textContent = saved.name || saved.business || ''; });
    [].forEach.call(card.querySelectorAll('[data-mail]'), function (e) { e.textContent = saved.email; });
    [].forEach.call(card.querySelectorAll('[data-calendar-link]'), function (a) { if (saved.calendarUrl) { a.href = saved.calendarUrl; } else { a.hidden = true; } });
  }
  function post(url, body) {
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(body), keepalive: true
    }).then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { status: r.status, body: j }; }); });
  }
  function message(res, fallback) {
    var e = res && res.body && res.body.errors;
    if (e) { var k = Object.keys(e)[0]; if (k && e[k] && e[k][0]) { return e[k][0]; } }
    return res && res.status === 419 ? 'This page expired. Please reload it and try again.' : fallback;
  }

  // Every "Get my free website preview" button goes to the same form.
  [].forEach.call(document.querySelectorAll('[data-cta]'), function (a) {
    a.addEventListener('click', function (ev) {
      ev.preventDefault();
      step('cta_' + a.getAttribute('data-cta'));
      card.scrollIntoView({ behavior: 'smooth', block: 'start' });
      var first = card.querySelector('[data-view]:not([hidden]) input[name="name"]');
      setTimeout(function () { (first || card).focus({ preventScroll: true }); }, 350);
    });
  });

  form.addEventListener('focusin', function () { step('form_start'); });
  var err = form.querySelector('[data-error]');
  function fail(text, field) {
    err.textContent = text; err.hidden = false; step('form_error');
    [].forEach.call(form.querySelectorAll('.in2'), function (i) { i.classList.toggle('bad', field === i.name); });
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (busy) { return; }
    err.hidden = true;
    var f = form.elements;
    var name = f.name.value.trim(), email = f.email.value.trim(), phone = f.phone.value.trim();
    if (!name || !email) { fail('Please add your name and email.', name ? 'email' : 'name'); return; }
    // The booking calendar needs a first and a last name.
    if (name.split(/\s+/).length < 2) { fail('Please add your first and last name.', 'name'); return; }
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { fail('That email doesn’t look right. Please check it.', 'email'); return; }
    if (phone.replace(/\D/g, '').length < 7 || !/^[0-9+().\s-]+$/.test(phone)) { fail('Please add a phone number we can reach you on.', 'phone'); return; }
    busy = true;
    var btn = form.querySelector('button[type="submit"]'); btn.disabled = true;
    post(card.getAttribute('data-save'), {
      key: key, name: name, email: email, phone: phone, tags: tags,
      page: location.pathname, review_hp: f.review_hp.value
    }).then(function (res) {
      if (res.body && res.body.ok) {
        saved = { key: key, uid: res.body.uid, name: res.body.name || name, email: res.body.email || email, phone: phone, calendarUrl: res.body.calendarUrl };
        // The saved request leads to its own address (the thank-you page), so a conversion can be counted there.
        store(saved); location.assign(card.getAttribute('data-thanks-url'));
      } else {
        // Nothing is shown as saved unless the server said so; a retry reuses the same key.
        fail(message(res, 'We could not save your request. Please try again.'), res.body && res.body.errors && Object.keys(res.body.errors)[0]);
      }
    }).catch(function () {
      fail('We could not reach the server. Please check your connection and try again.');
    }).then(function () { busy = false; btn.disabled = false; });
  });

  function choose(choice) {
    return post('/free-website/request/' + encodeURIComponent(saved.uid) + '/choice', { choice: choice });
  }

  // Opening the calendar is recorded as exactly that (not a booking) and never blocks the visitor from getting there.
  [].forEach.call(card.querySelectorAll('[data-calendar-link]'), function (a) {
    a.addEventListener('click', function () { if (saved && saved.uid) { choose('calendar').catch(function () {}); } });
  });

  // The calendar opens right here (the same embedded scheduler as the photo booth landing page), not on another site.
  var book = document.getElementById('book');
  function openCalendar() {
    if (!book || !saved || !saved.uid) { return false; }
    book.hidden = false;
    // Everything they typed fills the booking form, so the calendar asks for nothing twice.
    var who = saved.name || saved.business || '';
    var parts = String(who).trim().split(/\s+/), first = parts.shift() || '', last = parts.join(' ');
    [['full_name', who], ['first_name', first], ['last_name', last], ['email', saved.email], ['phone', saved.phone]].forEach(function (p) {
      var el = book.querySelector('input[name="' + p[0] + '"]');
      if (el && !el.value && p[1]) { el.value = p[1]; el.dispatchEvent(new Event('input', { bubbles: true })); }
    });
    book.scrollIntoView({ behavior: 'smooth', block: 'start' });
    track('trackCustom', 'CalendarOpened'); step('choice_calendar');
    choose('calendar').catch(function () {});
    return true;
  }
  [].forEach.call(document.querySelectorAll('[data-calendar-open]'), function (btn) {
    btn.addEventListener('click', openCalendar);
  });

  card.querySelector('[data-email]').addEventListener('click', function () {
    if (busy || !saved) { return; }
    busy = true;
    var btn = this, out = card.querySelector('[data-choice-error]'); btn.disabled = true; out.hidden = true;
    choose('email').then(function (res) {
      if (res.body && res.body.ok) { track('trackCustom', 'EmailPreviewRequested'); step('choice_email'); show('emailed'); } else { out.textContent = 'We could not save that choice. Please try again.'; out.hidden = false; }
    }).catch(function () {
      out.textContent = 'We could not reach the server. Please try again.'; out.hidden = false;
    }).then(function () { busy = false; btn.disabled = false; });
  });

  card.querySelector('[data-back]').addEventListener('click', function () { show('form'); });

  // A visitor who left without choosing comes back to the choice, with the request already saved.
  var again = load();
  if (onThanks) {
    // Only a visitor whose request was saved belongs here; anyone else goes to the form.
    if (!(again && again.uid)) { location.replace(card.getAttribute('data-form-url')); return; }
    saved = again; fill(); show('choose'); step('form_saved');
    // Straight to the booking calendar, as if they had already chosen "Pick a time" (same URL, so the Lead below still counts here).
    var autoOpen = !!book;
    // Land on the choice, not the top of the page. Images above it can still be loading, so settle again once the page has loaded.
    try { history.scrollRestoration = 'manual'; } catch (e) {}
    var toCard = function () { card.scrollIntoView({ block: 'start' }); };
    if (!autoOpen) { toCard(); requestAnimationFrame(toCard); }
    var moved = false; window.addEventListener('wheel', function () { moved = true; }, { passive: true }); window.addEventListener('touchmove', function () { moved = true; }, { passive: true });
    window.addEventListener('load', function () { if (!moved) { if (autoOpen) { book.scrollIntoView({ block: 'start' }); } else { toCard(); } } });
    // One Lead per saved request, however often this page is reloaded.
    var flag = 'mg_free_website_lead_' + again.uid, sent = false;
    try { sent = sessionStorage.getItem(flag) === '1'; } catch (e) {}
    if (!sent) { track('track', 'Lead'); try { sessionStorage.setItem(flag, '1'); } catch (e) {} }
    if (autoOpen && openCalendar()) { var sec = card.closest('section'); if (sec) { sec.hidden = true; } }
  } else if (again && again.uid) { saved = again; fill(); show('choose'); }

  // Tool links: counted when clicked, then the visitor goes on to the tool as normal.
  [].forEach.call(document.querySelectorAll('[data-step-click]'), function (a) {
    a.addEventListener('click', function () { step(a.getAttribute('data-step-click')); });
  });
})();
