(function () {
  const quotesKey = "encuesta-tribunal-citas";
  const buttons = Array.from(document.querySelectorAll("[data-quote-id]"));
  const tray = document.getElementById("quoteTray");
  const trayCount = document.getElementById("quoteTrayCount");
  const trayPreview = document.getElementById("quoteTrayPreview");
  const trayClear = document.getElementById("quoteTrayClear");
  const printBtn = document.getElementById("printReport");

  function readQuotes() {
    try {
      const raw = JSON.parse(localStorage.getItem(quotesKey) || "[]");
      if (!Array.isArray(raw)) return [];
      return raw.filter(function (item) {
        return item && typeof item.id === "string" && typeof item.scope === "string" && typeof item.title === "string";
      });
    } catch (_) {
      return [];
    }
  }

  function writeQuotes(list) {
    if (!list.length) {
      localStorage.removeItem(quotesKey);
    } else {
      localStorage.setItem(quotesKey, JSON.stringify(list));
    }
  }

  function syncUI() {
    const selected = readQuotes();
    const ids = new Set(selected.map(function (item) { return item.id; }));

    buttons.forEach(function (btn) {
      const active = ids.has(btn.dataset.quoteId);
      btn.setAttribute("aria-pressed", active ? "true" : "false");
      btn.classList.toggle("is-selected", active);
      btn.textContent = active ? "✓ Citado" : (btn.dataset.defaultLabel || "+ Citar");
    });

    if (!tray) return;
    if (!selected.length) {
      tray.hidden = true;
      document.body.classList.remove("has-tray");
      return;
    }

    tray.hidden = false;
    document.body.classList.add("has-tray");
    trayCount.textContent = selected.length === 1
      ? "1 punto citado"
      : selected.length + " puntos citados";
    trayPreview.textContent = selected.map(function (item) { return item.scope; }).join(" · ");
  }

  function toggleQuote(btn) {
    const id = btn.dataset.quoteId || "";
    const scope = btn.dataset.quoteScope || "";
    const title = btn.dataset.quoteTitle || "";
    if (!id || !scope || !title) return;

    const current = readQuotes();
    const index = current.findIndex(function (item) { return item.id === id; });
    if (index >= 0) {
      current.splice(index, 1);
    } else {
      current.push({ id: id, scope: scope, title: title });
    }
    writeQuotes(current);
    syncUI();
  }

  buttons.forEach(function (btn) {
    btn.addEventListener("click", function () {
      toggleQuote(btn);
    });
  });

  if (trayClear) {
    trayClear.addEventListener("click", function () {
      writeQuotes([]);
      syncUI();
    });
  }

  if (printBtn) {
    printBtn.addEventListener("click", function () {
      window.print();
    });
  }

  window.addEventListener("storage", function (event) {
    if (event.key === quotesKey) syncUI();
  });

  syncUI();
})();
