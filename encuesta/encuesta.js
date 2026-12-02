(function () {
  const form = document.getElementById("survey");
  const rutInput = document.getElementById("rut");
  const nombreInput = document.getElementById("nombre");
  const texto = document.getElementById("texto");
  const count = document.getElementById("count");
  const note = document.getElementById("note");
  const state = document.getElementById("state");
  const stateTitle = document.getElementById("stateTitle");
  const stateBody = document.getElementById("stateBody");
  const saveBtn = document.getElementById("save");
  const progress = document.getElementById("progress");
  const progressValue = document.getElementById("progressValue");
  const progressBar = document.getElementById("progressBar");
  const progressFill = document.getElementById("progressFill");
  const progressMeta = document.getElementById("progressMeta");
  const pendingQuotes = document.getElementById("pendingQuotes");
  const pendingQuotesTitle = document.getElementById("pendingQuotesTitle");
  const pendingQuotesList = document.getElementById("pendingQuotesList");
  const pendingQuotesInsert = document.getElementById("pendingQuotesInsert");
  const pendingQuotesClear = document.getElementById("pendingQuotesClear");
  const memoryKey = "encuesta-tribunal-rut";
  const quotesKey = "encuesta-tribunal-citas";
  let hydrating = false;
  let loadedRut = "";
  let timer = null;

  function readPendingQuotes() {
    try {
      const raw = JSON.parse(localStorage.getItem(quotesKey) || "[]");
      if (!Array.isArray(raw)) return [];
      return raw.filter(function (item) {
        return item && typeof item.scope === "string" && typeof item.title === "string";
      });
    } catch (_) {
      return [];
    }
  }

  function clearPendingQuotes() {
    localStorage.removeItem(quotesKey);
    if (pendingQuotes) pendingQuotes.hidden = true;
  }

  function formatQuotesBlock(items) {
    if (items.length === 1) {
      const item = items[0];
      return "[Cita · " + item.scope + "]\n\"" + item.title + "\"\nMi comentario: ";
    }
    const lines = items.map(function (item) {
      return "• " + item.scope + ": \"" + item.title + "\"";
    });
    return "[Citas del Informe de Resultados]\n" + lines.join("\n") + "\n\nMi comentario sobre estos puntos: ";
  }

  function renderPendingQuotes() {
    if (!pendingQuotes || !pendingQuotesList) return;
    const items = readPendingQuotes();
    if (!items.length) {
      pendingQuotes.hidden = true;
      return;
    }
    pendingQuotesTitle.textContent = items.length === 1
      ? "1 punto citado del informe listo para agregar"
      : items.length + " puntos citados del informe listos para agregar";
    pendingQuotesList.replaceChildren();
    items.forEach(function (item) {
      const li = document.createElement("li");
      const strong = document.createElement("strong");
      strong.textContent = item.scope + ": ";
      const span = document.createElement("span");
      span.textContent = item.title;
      li.append(strong, span);
      pendingQuotesList.appendChild(li);
    });
    pendingQuotes.hidden = false;
  }

  function appendQuotesToTextarea(items, fromRecovery) {
    if (!items || !items.length) return;
    const block = formatQuotesBlock(items);
    const current = texto.value.trimEnd();
    texto.value = current ? current + "\n\n" + block : block;
    paintCount();
    clearPendingQuotes();
    const end = texto.value.length;
    texto.focus({ preventScroll: true });
    if (typeof texto.setSelectionRange === "function") {
      texto.setSelectionRange(end, end);
    }
    texto.scrollIntoView({ block: "center", behavior: "smooth" });
    showState(
      "info",
      fromRecovery ? "Texto recuperado + cita agregada" : "Cita agregada al final del cuadro",
      "Escribe tu aporte debajo de la cita y presiona Guardar."
    );
  }

  function paintParticipation(part) {
    if (!progress || !part || typeof part.responded !== "number") return;
    const responded = Math.max(0, Number(part.responded) || 0);
    const target = Math.max(1, Number(part.target) || 11);
    const percent = Math.max(0, Math.min(100, Number(part.percent) || 0));
    progress.hidden = false;
    progressValue.textContent = percent + "%";
    progressFill.style.width = percent + "%";
    progressBar.setAttribute("aria-valuemax", String(target));
    progressBar.setAttribute("aria-valuenow", String(Math.min(responded, target)));
    const verb = responded === 1 ? "persona ha respondido" : "personas han respondido";
    progressMeta.textContent = responded + " de " + target + " " + verb + (responded >= target ? " · Meta completa" : "");
  }

  async function loadParticipation() {
    try {
      const res = await fetch("submit.php", {
        cache: "no-store",
        headers: { Accept: "application/json" },
      });
      const data = await res.json().catch(function () { return {}; });
      if (res.ok && data.participation) paintParticipation(data.participation);
    } catch (_) {}
  }

  function paintCount() {
    const n = texto.value.length;
    count.textContent = n.toLocaleString("es-CL") + (n === 1 ? " caracter" : " caracteres");
    texto.style.height = "auto";
    texto.style.height = Math.max(texto.scrollHeight, 220) + "px";
  }

  function showNote(text) {
    note.hidden = !text;
    note.textContent = text || "";
  }

  function showState(mode, title, body, celebrate) {
    if (!title) {
      state.hidden = true;
      return;
    }
    state.hidden = false;
    state.className = "state is-" + mode;
    void state.offsetWidth;
    if (celebrate) state.classList.add("is-saved");
    stateTitle.textContent = title;
    stateBody.textContent = body || "";
    if (celebrate) {
      state.scrollIntoView({ block: "nearest", behavior: "smooth" });
    }
  }

  function rutBody(value) {
    return String(value || "").toUpperCase().replace(/[^0-9K]/g, "");
  }

  function validRut(value) {
    const clean = rutBody(value);
    if (clean.length < 8 || clean.length > 9) return "";
    const dv = clean.slice(-1);
    const num = clean.slice(0, -1);
    let sum = 0;
    let mul = 2;
    for (let i = num.length - 1; i >= 0; i--) {
      sum += Number(num[i]) * mul;
      mul = mul === 7 ? 2 : mul + 1;
    }
    const rest = 11 - (sum % 11);
    const expected = rest === 11 ? "0" : rest === 10 ? "K" : String(rest);
    return dv === expected ? num + "-" + dv : "";
  }

  async function post(action) {
    const res = await fetch("submit.php", {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({
        action: action,
        rut: rutInput.value.trim(),
        nombre: nombreInput.value.trim(),
        texto: texto.value.trim(),
        empresa: form.empresa.value,
      }),
    });
    const data = await res.json().catch(function () { return {}; });
    if (data.participation) paintParticipation(data.participation);
    if (!res.ok || data.error) throw new Error(data.error || "No se pudo guardar");
    return data;
  }

  async function loadSession() {
    const rut = validRut(rutInput.value);
    if (!rut) return;
    rutInput.value = rut;
    const unsavedBeforeLoad = !loadedRut ? texto.value.trim() : "";
    try {
      const data = await post("load");
      localStorage.setItem(memoryKey, rut);
      loadedRut = rut;
      const pending = readPendingQuotes();
      if (!data.found) {
        if (pending.length) {
          appendQuotesToTextarea(pending, false);
        } else {
          showState("info", "Sesión nueva", "Guarda cuando quieras y sigue después con este mismo RUT.");
        }
        return;
      }
      hydrating = true;
      nombreInput.value = data.nombre || "";
      const serverText = (data.texto || "").trimEnd();
      if (unsavedBeforeLoad && unsavedBeforeLoad !== serverText) {
        texto.value = serverText ? serverText + "\n\n" + unsavedBeforeLoad : unsavedBeforeLoad;
      } else {
        texto.value = serverText;
      }
      paintCount();
      hydrating = false;
      if (pending.length) {
        appendQuotesToTextarea(pending, true);
      } else {
        showState("info", "Texto recuperado", "Puedes agregar, quitar y volver a guardar.");
      }
      showNote("");
    } catch (err) {
      showNote(err.message || "No se pudo abrir la sesión.");
    }
  }

  async function persist(action, quiet) {
    if (!quiet) showNote("");
    const rut = validRut(rutInput.value);
    if (!rut) {
      if (!quiet) showNote("El RUT no es válido. Escríbelo con guion, por ejemplo 12.345.678-9.");
      return;
    }
    rutInput.value = rut;
    const nombre = nombreInput.value.trim();
    const body = texto.value.trim();
    if (nombre.length < 2) {
      if (!quiet) showNote("Escribe tu nombre antes de guardar.");
      return;
    }
    if (!quiet) {
      saveBtn.disabled = true;
      saveBtn.textContent = "Guardando…";
    }
    try {
      await post("save");
      localStorage.setItem(memoryKey, rut);
      const empty = body.length < 1;
      showState(quiet ? "quiet" : "saved", empty ? "Texto borrado" : "Guardado", empty
        ? "Guardamos el cuadro vacío. Puedes escribir de nuevo con este RUT."
        : "Puedes cerrar y seguir después con tu RUT: agregar, quitar y volver a guardar.", !quiet);
      if (!quiet) showNote("");
    } catch (err) {
      showNote(err.message || "No se pudo guardar. Intenta de nuevo.");
    } finally {
      if (!quiet) {
        saveBtn.disabled = false;
        saveBtn.textContent = "Guardar";
      }
    }
  }

  function queueSave() {
    if (hydrating) return;
    clearTimeout(timer);
    timer = setTimeout(function () {
      if (validRut(rutInput.value) && nombreInput.value.trim().length >= 2 && texto.value.trim().length >= 1) {
        persist("save", true);
      }
    }, 2500);
  }

  texto.addEventListener("input", function () {
    paintCount();
    queueSave();
  });
  nombreInput.addEventListener("input", queueSave);
  rutInput.addEventListener("change", loadSession);
  form.addEventListener("submit", function (event) {
    event.preventDefault();
    clearTimeout(timer);
    persist("save");
  });

  if (pendingQuotesInsert) {
    pendingQuotesInsert.addEventListener("click", function () {
      const items = readPendingQuotes();
      if (items.length) appendQuotesToTextarea(items, false);
    });
  }
  if (pendingQuotesClear) {
    pendingQuotesClear.addEventListener("click", clearPendingQuotes);
  }

  paintCount();
  loadParticipation();
  const remembered = localStorage.getItem(memoryKey) || "";
  if (remembered) {
    rutInput.value = remembered;
    loadSession();
  } else {
    renderPendingQuotes();
    if (window.location.hash === "#citar" && readPendingQuotes().length) {
      rutInput.focus();
    }
  }
})();
