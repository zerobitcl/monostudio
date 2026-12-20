/* =========================================================================
   MONO STUDIO — main.js
   Vanilla JS modular · cero dependencias · configurador de brief + eventos GA4
   ========================================================================= */
(() => {
  "use strict";

  const WA_NUMBER = "56994284048";

  const trackEvent = (name, params = {}) => {
    if (typeof window.gtag === "function") {
      window.gtag("event", name, params);
    }
  };

  // Header scroll state
  const header = document.querySelector(".site-header");
  if (header) {
    const onScroll = () => header.classList.toggle("scrolled", window.scrollY > 24);
    onScroll();
    window.addEventListener("scroll", onScroll, { passive: true });
  }

  // Mobile nav
  const nav = document.querySelector(".nav");
  const toggle = document.querySelector(".nav__toggle");
  if (nav && toggle) {
    const setOpen = (open) => {
      nav.classList.toggle("open", open);
      toggle.setAttribute("aria-expanded", String(open));
    };
    toggle.addEventListener("click", () => setOpen(!nav.classList.contains("open")));
    nav.querySelectorAll(".nav__links a").forEach((a) => a.addEventListener("click", () => setOpen(false)));
  }

  // Current year
  document.querySelectorAll("[data-year]").forEach((el) => {
    el.textContent = String(new Date().getFullYear());
  });

  // Scroll reveal
  const revealEls = document.querySelectorAll("[data-reveal], [data-reveal-stagger]");
  const reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  if (reduced || !("IntersectionObserver" in window)) {
    revealEls.forEach((el) => el.classList.add("in"));
  } else {
    const io = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          const el = entry.target;
          if (el.hasAttribute("data-reveal-stagger")) {
            Array.from(el.children).forEach((child, i) => {
              child.style.transitionDelay = `${Math.min(i, 8) * 65}ms`;
            });
          }
          el.classList.add("in");
          io.unobserve(el);
        });
      },
      { threshold: 0.1, rootMargin: "0px 0px -5% 0px" }
    );
    revealEls.forEach((el) => io.observe(el));
  }

  // SERP Query Typer (paused off-screen)
  const typer = document.querySelector("[data-typer]");
  if (typer && !reduced) {
    const queries = typer.dataset.typer.split("|");
    let q = 0;
    let i = queries[0].length;
    let deleting = true;
    let visible = true;
    if ("IntersectionObserver" in window) {
      new IntersectionObserver(([e]) => {
        visible = e.isIntersecting;
      }).observe(typer);
    }
    typer.textContent = queries[0];
    const tick = () => {
      let delay = 52;
      if (visible) {
        if (deleting) {
          i--;
          delay = 26;
          if (i === 0) {
            deleting = false;
            q = (q + 1) % queries.length;
            delay = 340;
          }
        } else {
          i++;
          if (i === queries[q].length) {
            deleting = true;
            delay = 2300;
          }
        }
        typer.textContent = queries[q].slice(0, i);
      }
      setTimeout(tick, delay);
    };
    setTimeout(tick, 2300);
  }

  // Accordion FAQ
  const faqItems = document.querySelectorAll(".faq-item");
  faqItems.forEach((item) =>
    item.addEventListener("toggle", () => {
      if (item.open) {
        faqItems.forEach((other) => {
          if (other !== item) other.open = false;
        });
      }
    })
  );

  // Interactive 3-Click Project Brief Configurator → WhatsApp
  const briefForm = document.getElementById("projectBriefForm");
  if (briefForm) {
    const contextInput = document.getElementById("briefContext");
    const previewEl = document.getElementById("briefPreviewText");
    const state = {
      service: "Página web nueva de alta conversión",
      stage: "Negocio activo buscando captar más clientes",
    };

    const buildMessage = () => {
      const ctx = String(contextInput?.value || "").trim();
      const ctxPart = ctx ? ` · Rubro/Ciudad: ${ctx}` : "";
      return `Hola Mono Studio, busco: ${state.service} (${state.stage}${ctxPart}). ¿Podemos conversar?`;
    };

    const syncPreview = () => {
      if (previewEl) previewEl.textContent = buildMessage();
    };

    briefForm.querySelectorAll("[data-brief-group]").forEach((groupEl) => {
      const groupKey = groupEl.dataset.briefGroup;
      groupEl.addEventListener("click", (e) => {
        const btn = e.target.closest(".brief-chip");
        if (!btn || !groupKey) return;
        groupEl.querySelectorAll(".brief-chip").forEach((c) => c.classList.remove("is-selected"));
        btn.classList.add("is-selected");
        state[groupKey] = btn.dataset.value || btn.textContent.trim();
        syncPreview();
      });
    });

    contextInput?.addEventListener("input", syncPreview);

    briefForm.addEventListener("submit", (e) => {
      e.preventDefault();
      const msg = buildMessage();
      trackEvent("generate_lead", {
        event_category: "brief_configurator",
        service: state.service,
        stage: state.stage,
      });
      trackEvent("click_whatsapp", { source: "brief_configurator" });
      const url = `https://wa.me/${WA_NUMBER}?text=${encodeURIComponent(msg)}`;
      window.open(url, "_blank", "noopener,noreferrer");
    });
  }

  // Automatic GA4 contact tracking on direct links (WhatsApp, tel:, mailto:)
  document.addEventListener("click", (e) => {
    const link = e.target.closest("a[href]");
    if (!link) return;
    const href = String(link.getAttribute("href") || "");
    const source = link.dataset.track || "link";
    if (href.includes("wa.me") || href.includes("whatsapp.com")) {
      trackEvent("click_whatsapp", { source });
    } else if (href.startsWith("tel:")) {
      trackEvent("phone_click", { source });
    } else if (href.startsWith("mailto:")) {
      trackEvent("email_click", { source });
    }
  });
})();
