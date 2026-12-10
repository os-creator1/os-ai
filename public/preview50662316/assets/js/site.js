/* Big Bang Fotos — small progressive enhancements. The site works without it. */
(function () {
  "use strict";

  // Mobile menu
  var nav = document.getElementById("mobile-nav");
  document.querySelectorAll("[data-menu]").forEach(function (b) {
    b.addEventListener("click", function () {
      var open = !nav.classList.contains("open");
      nav.classList.toggle("open", open);
      document.body.style.overflow = open ? "hidden" : "";
      document.querySelectorAll("[data-menu]").forEach(function (x) { x.setAttribute("aria-expanded", String(open)); });
      if (open) nav.querySelector("a").focus();
    });
  });

  // Desktop dropdowns: click/keyboard as well as hover
  document.querySelectorAll(".dd > button").forEach(function (b) {
    b.addEventListener("click", function () {
      var dd = b.parentElement, open = !dd.classList.contains("open");
      document.querySelectorAll(".dd.open").forEach(function (d) { d.classList.remove("open"); d.firstElementChild.setAttribute("aria-expanded", "false"); });
      dd.classList.toggle("open", open);
      b.setAttribute("aria-expanded", String(open));
    });
  });
  document.addEventListener("click", function (e) {
    if (!e.target.closest(".dd")) document.querySelectorAll(".dd.open").forEach(function (d) { d.classList.remove("open"); });
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") {
      document.querySelectorAll(".dd.open").forEach(function (d) { d.classList.remove("open"); });
      if (nav && nav.classList.contains("open")) document.querySelector("[data-menu]").click();
      closeLightbox();
    }
  });

  // Tabs (gallery)
  document.querySelectorAll("[role=tablist]").forEach(function (list) {
    var tabs = list.querySelectorAll("[role=tab]");
    tabs.forEach(function (t) {
      t.addEventListener("click", function () {
        tabs.forEach(function (o) {
          var on = o === t;
          o.setAttribute("aria-selected", String(on));
          document.getElementById(o.getAttribute("aria-controls")).hidden = !on;
        });
      });
    });
  });

  // Click-to-play videos (keeps pages light: nothing downloads until asked)
  document.querySelectorAll(".frame-play").forEach(function (b) {
    b.addEventListener("click", function (e) {
      e.preventDefault(); e.stopPropagation(); // never follow a surrounding link: the click means "play"
      var v = b.parentElement.querySelector("video");
      v.setAttribute("controls", "");
      v.preload = "auto";
      v.play();
      b.remove();
    });
  });

  // Loops: only play while on screen
  if ("IntersectionObserver" in window) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        var v = en.target;
        if (en.isIntersecting) { v.play().catch(function () {}); } else { v.pause(); }
      });
    }, { rootMargin: "200px" });
    document.querySelectorAll("video[data-loop]").forEach(function (v) { io.observe(v); });
  }

  // Lightbox for gallery images
  var lb, lbImg, group = [], idx = 0;
  function openLightbox(items, i) {
    if (!lb) {
      lb = document.createElement("div");
      lb.className = "lightbox";
      lb.setAttribute("role", "dialog");
      lb.setAttribute("aria-modal", "true");
      lb.setAttribute("aria-label", "Photo viewer");
      lb.innerHTML = '<img alt=""><button class="lb-close" aria-label="Close">×</button><button class="lb-prev" aria-label="Previous">‹</button><button class="lb-next" aria-label="Next">›</button>';
      document.body.appendChild(lb);
      lbImg = lb.querySelector("img");
      lb.querySelector(".lb-close").onclick = closeLightbox;
      lb.querySelector(".lb-prev").onclick = function () { show(idx - 1); };
      lb.querySelector(".lb-next").onclick = function () { show(idx + 1); };
      lb.addEventListener("click", function (e) { if (e.target === lb) closeLightbox(); });
    }
    group = items; show(i);
    lb.classList.add("open");
    lb.querySelector(".lb-close").focus();
  }
  function show(i) {
    idx = (i + group.length) % group.length;
    var img = group[idx].querySelector("img");
    lbImg.src = img.currentSrc || img.src;
    lbImg.alt = img.alt;
  }
  function closeLightbox() { if (lb) lb.classList.remove("open"); }
  document.querySelectorAll(".gallery, .strip").forEach(function (g) {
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
      var subject = "Photo booth quote request" + (date && date.value ? " — " + date.value : "");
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
          say("Thank you! We received your request and will send your quote within 24 hours.");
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

  // Long galleries: reveal the rest of the photos on request
  document.querySelectorAll("[data-show-more]").forEach(function (b) {
    b.addEventListener("click", function () {
      var wrap = b.closest(".btns").previousElementSibling;
      wrap.querySelectorAll("[data-more]").forEach(function (f) { f.hidden = false; });
      b.closest(".btns").remove();
    });
  });

  // Deferred video posters: load each one only when its video is about to be seen
  var lazy = document.querySelectorAll("video[data-poster]");
  if ("IntersectionObserver" in window) {
    var po = new IntersectionObserver(function (es) {
      es.forEach(function (e) {
        if (e.isIntersecting) { e.target.poster = e.target.dataset.poster; e.target.removeAttribute("data-poster"); po.unobserve(e.target); }
      });
    }, { rootMargin: "300px" });
    lazy.forEach(function (v) { po.observe(v); });
  } else {
    lazy.forEach(function (v) { v.poster = v.dataset.poster; });
  }
})();
