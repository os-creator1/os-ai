/* Z and Z 360 Photobooth Rentals: small progressive enhancements. The site works without it. */
(function () {
  "use strict";
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  // Mobile menu
  var nav = document.getElementById("mobile-nav");
  $$("[data-menu]").forEach(function (b) {
    b.addEventListener("click", function () {
      var open = !nav.classList.contains("open");
      nav.classList.toggle("open", open);
      document.body.style.overflow = open ? "hidden" : "";
      $$("[data-menu]").forEach(function (x) { x.setAttribute("aria-expanded", String(open)); });
    });
  });

  // Desktop dropdowns: click and keyboard as well as hover
  $$(".dd > button").forEach(function (b) {
    b.addEventListener("click", function () {
      var dd = b.parentElement, open = !dd.classList.contains("open");
      $$(".dd.open").forEach(function (d) { d.classList.remove("open"); d.firstElementChild.setAttribute("aria-expanded", "false"); });
      dd.classList.toggle("open", open);
      b.setAttribute("aria-expanded", String(open));
    });
  });
  document.addEventListener("click", function (e) {
    if (!e.target.closest(".dd")) $$(".dd.open").forEach(function (d) { d.classList.remove("open"); });
  });

  // Gallery: show more
  $$("[data-show-more]").forEach(function (b) {
    b.addEventListener("click", function () {
      $$("[data-more]").forEach(function (f) { f.hidden = false; });
      b.parentElement.remove();
    });
  });

  // Lightbox
  var lb, lbImg, items = [], idx = 0;
  function show(i) {
    idx = (i + items.length) % items.length;
    lbImg.src = items[idx].src;
    lbImg.alt = items[idx].alt;
  }
  function close() { if (lb) { lb.remove(); lb = null; document.body.style.overflow = ""; } }
  function open(list, i) {
    items = list;
    lb = document.createElement("div");
    lb.className = "lightbox";
    lb.setAttribute("role", "dialog");
    lb.setAttribute("aria-modal", "true");
    lb.innerHTML = '<button type="button" class="lb-close">Close</button><button type="button" class="lb-prev" aria-label="Previous photo">‹</button><img alt=""><button type="button" class="lb-next" aria-label="Next photo">›</button>';
    lbImg = lb.querySelector("img");
    lb.querySelector(".lb-close").onclick = close;
    lb.querySelector(".lb-prev").onclick = function () { show(idx - 1); };
    lb.querySelector(".lb-next").onclick = function () { show(idx + 1); };
    lb.addEventListener("click", function (e) { if (e.target === lb) close(); });
    document.body.appendChild(lb);
    document.body.style.overflow = "hidden";
    show(i);
  }
  // videos: the round play button starts the clip and then hands over to the browser's own controls
  $$("video[data-poster]").forEach(function (v) { v.poster = v.getAttribute("data-poster"); });
  $$(".frame-play").forEach(function (btn) {
    var v = btn.parentNode.querySelector("video");
    btn.addEventListener("click", function () {
      v.controls = true;
      btn.hidden = true;
      var p = v.play();
      if (p && p.catch) p.catch(function () { btn.hidden = false; });
    });
    v.addEventListener("ended", function () { v.controls = false; btn.hidden = false; });
  });
  $$("[data-zoom]").forEach(function (b) {
    b.addEventListener("click", function () {
      var grid = $$("[data-zoom]", b.closest(".gallery") || document).filter(function (x) { return !x.closest("[hidden]"); });
      open(grid.map(function (x) { var im = x.querySelector("img"); return { src: im.currentSrc || im.src, alt: im.alt }; }), grid.indexOf(b));
    });
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") { close(); if (nav && nav.classList.contains("open")) $$("[data-menu]")[0].click(); }
    if (lb && e.key === "ArrowRight") show(idx + 1);
    if (lb && e.key === "ArrowLeft") show(idx - 1);
  });

  // Quote form: posted into the business's MotionGrove account (data-lead-endpoint, see sites/site-leads.json).
  // If that is not possible (no endpoint, offline, refused), the details go to the visitor's email app instead.
  $$("form[data-quote]").forEach(function (f) {
    var msg = f.querySelector(".form-msg"), btn = f.querySelector("button[type=submit]");
    function say(t) { if (msg) msg.textContent = t; }
    function labelled() {
      var lines = [];
      $$("input[name], select[name], textarea[name]", f).forEach(function (el) {
        if (el.name === "website" || el.name === "source_page" || !el.value) return;
        var l = el.closest("label");
        lines.push((l ? l.firstChild.textContent.trim() : el.name) + ": " + el.value);
      });
      return lines;
    }
    function email() {
      var date = f.querySelector("[name=event_date]");
      var subject = "Photo booth quote request" + (date && date.value ? " — " + date.value : "");
      location.href = "mailto:" + f.getAttribute("data-quote") + "?subject=" + encodeURIComponent(subject) + "&body=" + encodeURIComponent(labelled().join("\n"));
    }
    f.addEventListener("submit", function (e) {
      if (f.getAttribute("action")) return;
      e.preventDefault();
      var endpoint = f.getAttribute("data-lead-endpoint");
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
          say("Thank you! We received your request and will be in touch about your quote.");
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
