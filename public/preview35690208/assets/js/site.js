(function () {
  "use strict";
  // Mobile menu
  var mb = document.querySelector(".menu-btn"), nav = document.querySelector(".nav");
  if (mb && nav) mb.addEventListener("click", function () {
    var o = nav.classList.toggle("open");
    mb.setAttribute("aria-expanded", o ? "true" : "false");
  });

  // Videos with data-autoplay play (muted, looping) only while on screen. If a video does not actually start (data saver,
  // autoplay blocked, slow connection) or the visitor prefers reduced motion, it gets player controls so it can still be played.
  var vids = document.querySelectorAll("video[data-autoplay]");
  var still = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  function needControls(v) { v.controls = true; v.removeAttribute("data-autoplay"); }
  vids.forEach(function (v) {
    v.muted = true;
    v.addEventListener("error", function () { needControls(v); });
    v.addEventListener("click", function () { if (!v.controls) { if (v.paused) v.play(); else v.pause(); } });
  });
  if (still || !("IntersectionObserver" in window)) {
    vids.forEach(needControls);
  } else {
    var vo = new IntersectionObserver(function (es) {
      es.forEach(function (e) {
        var v = e.target;
        if (e.isIntersecting) {
          var p = v.play();
          if (p && p.catch) p.catch(function () { needControls(v); });
          clearTimeout(v._chk);
          v._chk = setTimeout(function () { if (v.paused || v.readyState < 3) needControls(v); }, 2500);
        } else { clearTimeout(v._chk); v.pause(); }
      });
    }, { threshold: 0.25 });
    vids.forEach(function (v) { vo.observe(v); });
  }

  // Gallery lightbox
  var lb, lbImg, group = [], idx = 0;
  function openLightbox(items, i) {
    if (!lb) {
      lb = document.createElement("div");
      lb.className = "lb";
      lb.setAttribute("role", "dialog");
      lb.setAttribute("aria-label", "Photo viewer");
      lb.innerHTML = '<button type="button" aria-label="Close photo">×</button><img alt="">';
      lbImg = lb.querySelector("img");
      lb.addEventListener("click", function () { lb.classList.remove("open"); });
      document.addEventListener("keydown", function (e) { if (e.key === "Escape") lb.classList.remove("open"); });
      document.body.appendChild(lb);
    }
    var img = items[i].querySelector("img");
    lbImg.src = img.dataset.full || img.src;
    lbImg.alt = img.alt;
    lb.classList.add("open");
  }
  document.querySelectorAll(".gallery").forEach(function (g) {
    var items = Array.prototype.slice.call(g.querySelectorAll("button[data-zoom]"));
    items.forEach(function (b, i) { b.addEventListener("click", function () { openLightbox(items, i); }); });
  });

  // Quote form: posted into the business's MotionGrove account (data-lead-endpoint, see sites/site-leads.json).
  // If that is not possible (no endpoint, offline, refused), the details go to the visitor's email app instead.
  document.querySelectorAll("form[data-quote]").forEach(function (f) {
    var msg = f.querySelector(".form-msg"), btn = f.querySelector("button[type=submit]");
    function say(t) { if (msg) msg.textContent = t; }
    function labelled() {
      var lines = [];
      f.querySelectorAll("input[name], select[name], textarea[name]").forEach(function (el) {
        if (el.name === "website" || el.name === "source_page" || !el.value) return;
        var l = el.closest("label");
        lines.push((l ? l.firstChild.textContent.trim() : el.name) + ": " + el.value);
      });
      return lines;
    }
    function email() {
      var date = f.querySelector("[name=event_date]");
      var subject = "360 video booth quote request" + (date && date.value ? " — " + date.value : "");
      location.href = "mailto:" + f.dataset.quote + "?subject=" + encodeURIComponent(subject) + "&body=" + encodeURIComponent(labelled().join("\n"));
    }
    f.addEventListener("submit", function (e) {
      if (f.getAttribute("action")) return;
      e.preventDefault();
      var endpoint = f.dataset.leadEndpoint;
      if (!endpoint || !window.fetch) { email(); return; }
      var body = new URLSearchParams(new FormData(f));
      body.set("source_page", location.href);
      btn.disabled = true;
      say("Sending…");
      fetch(endpoint, { method: "POST", body: body }).then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (j) { return { status: r.status, body: j }; });
      }).then(function (res) {
        if (res.status === 200 && res.body.ok) {
          f.reset();
          say("Thank you! We received your request and will be in touch soon with a custom quote.");
        } else if (res.status === 422 && res.body.errors) {
          var first = Object.keys(res.body.errors)[0];
          var el = f.querySelector("[name=" + first + "]");
          say("Please check " + (el && el.closest("label") ? el.closest("label").firstChild.textContent.trim().toLowerCase() : "the form") + ": " + res.body.errors[first][0]);
          if (el) el.focus();
        } else {
          say("Opening your email app to send the request…");
          email();
        }
      }).catch(function () {
        say("Opening your email app to send the request…");
        email();
      }).then(function () { btn.disabled = false; });
    });
  });
})();
