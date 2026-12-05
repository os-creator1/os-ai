/* Page engagement for first-party analytics: how far people scroll, which sections they see, how long they stay on the page.
   Reports fixed step names through window.mgAnalytics.step (the server accepts only its own list, once per visit, and
   nothing is sent unless the visitor allows collection). Sections opt in with data-step-section="<name>". No personal data. */
(function () {
  'use strict';
  function step(n) {
    if (window.mgAnalytics && window.mgAnalytics.step) { window.mgAnalytics.step(n); return; }
    (window.mgPendingSteps = window.mgPendingSteps || []).push(n);
  }
  window.mgStep = step;

  // Scroll depth
  var marks = [25, 50, 75, 100], hit = {};
  function onScroll() {
    var doc = document.documentElement, total = doc.scrollHeight - window.innerHeight;
    if (total <= 0) { return; }
    var pct = Math.min(100, Math.round((window.pageYOffset || doc.scrollTop) / total * 100));
    marks.forEach(function (m) { if (pct >= m - (m === 100 ? 2 : 0) && !hit[m]) { hit[m] = true; step('scroll_' + m); } });
  }
  var ticking = false;
  window.addEventListener('scroll', function () { if (!ticking) { ticking = true; requestAnimationFrame(function () { ticking = false; onScroll(); }); } }, { passive: true });

  // Sections seen (at least a third of the section on screen)
  var secs = [].slice.call(document.querySelectorAll('[data-step-section]'));
  if ('IntersectionObserver' in window && secs.length) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (e) {
        if (e.isIntersecting) { step('sec_' + e.target.getAttribute('data-step-section')); io.unobserve(e.target); }
      });
    }, { threshold: 0.33 });
    secs.forEach(function (s) { io.observe(s); });
  }

  // Active time: only counts while the tab is visible
  var active = 0, last = Date.now(), thresholds = [15, 30, 60, 120], fired = {};
  setInterval(function () {
    var now = Date.now();
    if (!document.hidden) { active += (now - last) / 1000; }
    last = now;
    thresholds.forEach(function (t) { if (active >= t && !fired[t]) { fired[t] = true; step('time_' + t); } });
  }, 1000);
})();
