/*
 * /book-demo glue. The visitor picks a date and time first (the real scheduler, driven by its own script); the
 * questionnaire is asked in the scheduler's confirm step, inside the same form, so the single booking write carries
 * the answers and the server validates them together with the time. This file mounts the Cloudflare Turnstile widget
 * when the confirm step opens (so the token is always fresh), guards the submit, handles a changed form, and shows
 * the confirmation state. Nothing is stored in a URL; a changed form is preserved in sessionStorage across one reload only.
 */
(function () {
  'use strict';

  var card = document.getElementById('mgd-card');
  var app = document.getElementById('pb-app');
  var book = document.getElementById('pb-form');
  if (!card || !app || !book) { return; }

  var KEY = 'mgd-answers';
  var widget = null;

  function setState(state) { card.setAttribute('data-state', state); }

  // ---- a refused booking whose questionnaire changed underneath the visitor ---------

  app.addEventListener('pb:refused', function (ev) {
    var data = ev.detail && ev.detail.data || {};
    var notice = document.getElementById('pb-alert');
    if (!data.form_changed || !notice) { return; }
    try {
      var saved = {};
      new FormData(book).forEach(function (v, n) {
        if (n !== '_token' && n !== 'form_version' && n !== 'date' && n !== 'time' && n !== 'cf-turnstile-response') { (saved[n] = saved[n] || []).push(v); }
      });
      sessionStorage.setItem(KEY, JSON.stringify(saved));
    } catch (e) { /* storage unavailable: the visitor retypes */ }
    // The scheduler renders its own error state right after dispatching this event (clearing this alert), so show the
    // reload instruction on the next tick, after that has run.
    setTimeout(function () {
      notice.textContent = (data.message || 'We have updated this form.') + ' ';
      var again = document.createElement('a');
      again.href = location.pathname; again.textContent = 'Reload the form';
      again.style.textDecoration = 'underline';
      notice.appendChild(again);
      notice.hidden = false;
    }, 0);
  });

  // Restore answers saved before a reload, for the fields that still exist.
  try {
    var raw = sessionStorage.getItem(KEY);
    if (raw) {
      sessionStorage.removeItem(KEY);
      var restored = JSON.parse(raw);
      Object.keys(restored).forEach(function (name) {
        var els = book.querySelectorAll('[name="' + name + '"], [name="' + name + '[]"]');
        [].forEach.call(els, function (el) {
          if (el.type === 'checkbox' || el.type === 'radio') { el.checked = restored[name].indexOf(el.value) !== -1; }
          else if (el.tagName === 'SELECT') { if ([].some.call(el.options, function (o) { return o.value === restored[name][0]; })) { el.value = restored[name][0]; } }
          else { el.value = restored[name][0]; }
        });
      });
    }
  } catch (e) { /* ignore */ }

  // ---- scheduler step -> card state, and the Turnstile lifecycle -----------

  var holder = document.getElementById('mgd-turnstile');

  function mountTurnstile(tries) {
    if (!holder || widget !== null) { return; }
    if (!window.turnstile) {
      if (tries < 40) { setTimeout(function () { mountTurnstile(tries + 1); }, 250); }
      return;
    }
    widget = window.turnstile.render(holder, { sitekey: holder.getAttribute('data-sitekey') });
  }

  function unmountTurnstile() {
    if (widget !== null && window.turnstile) { try { window.turnstile.remove(widget); } catch (e) { /* gone */ } }
    widget = null;
  }

  function onStep() {
    var step = app.getAttribute('data-step');
    if (step === 'done') { setState('done'); }
    if (step === 'details') { mountTurnstile(0); } else { unmountTurnstile(); }
  }
  new MutationObserver(onStep).observe(app, { attributes: true, attributeFilter: ['data-step'] });

  // Never post before the check has produced a token (capture phase: runs before the scheduler's own handler).
  app.addEventListener('submit', function (ev) {
    if (!holder) { return; }
    var token = book.querySelector('[name="cf-turnstile-response"]');
    if (!token || !token.value) {
      ev.preventDefault(); ev.stopImmediatePropagation();
      var err = book.querySelector('[data-err="turnstile"]');
      err.textContent = 'Please wait for the security check to finish, then confirm again.'; err.hidden = false;
    }
  }, true);

  // The attendee inputs are only a fallback: when the questionnaire already holds the person's first name or email
  // (an optional question they did fill in), do not ask for it twice.
  function syncAttendee() {
    [].forEach.call(book.querySelectorAll('[data-attendee]'), function (wrap) {
      var key = wrap.getAttribute('data-attendee');
      var own = book.elements[key];
      var held = !!(own && own.value && own.value.trim() !== '');
      var input = wrap.querySelector('input');
      wrap.hidden = held;
      if (input) { input.required = !held; }
    });
  }
  new MutationObserver(function () { if (app.getAttribute('data-step') === 'details') { syncAttendee(); } })
    .observe(app, { attributes: true, attributeFilter: ['data-step'] });

})();
