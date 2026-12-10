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
    b.addEventListener("click", function () {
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

  // Quote form: with a lead endpoint (the business's CRM webhook) the lead is posted there;
  // without one, hand the details to the visitor's email app.
  document.querySelectorAll("form[data-quote]").forEach(function (f) {
    f.addEventListener("submit", function (e) {
      if (f.getAttribute("action")) return; // a real form endpoint is configured
      e.preventDefault();
      var d = new FormData(f), lines = [], msg = f.querySelector(".form-msg");
      if (d.get("website")) return; // honeypot: bots fill it in
      d.delete("website");
      d.forEach(function (v, k) { if (v) lines.push(k + ": " + v); });
      var endpoint = f.dataset.endpoint;
      if (endpoint) {
        var body = new URLSearchParams();
        d.forEach(function (v, k) { body.append(k, v); });
        body.append("Source page", location.href);
        var btn = f.querySelector("button[type=submit]");
        btn.disabled = true;
        fetch(endpoint, { method: "POST", mode: "no-cors", body: body }).then(function () {
          f.reset();
          if (msg) msg.textContent = "Thank you! We received your request and will reply with a quote for your date.";
        }).catch(function () {
          if (msg) msg.textContent = "Sorry, that did not send. Please call (404) 918-1205 or email contactus@bigbangfotos.com.";
        }).then(function () { btn.disabled = false; });
        return;
      }
      var subject = "Photo booth quote request" + (d.get("Event date") ? " — " + d.get("Event date") : "");
      location.href = "mailto:" + f.dataset.quote + "?subject=" + encodeURIComponent(subject) + "&body=" + encodeURIComponent(lines.join("\n"));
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
