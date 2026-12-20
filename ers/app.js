"use strict";

/* ============================================================
   MONO STUDIO OS — Base de operaciones
   Store (persistencia) → Módulos de dominio → AppController.

   La pantalla "Hoy" es una agenda única: dinero, solicitudes,
   tareas y señales SEO comparten el mismo modelo de item para
   que la priorización viva en un solo lugar (Agenda.build).
   ============================================================ */

/** Horas tras las que una solicitud pasa a urgente. */
const OVERDUE_HOURS = 48;

/** Ventana del gráfico de flujo de cobros (días). */
const CHART_WINDOW_DAYS = 30;

/** Días para marcar un cobro como urgente. */
const URGENT_DAYS = 3;

/** Días de anticipación con que las tareas futuras entran a la agenda. */
const TASK_LOOKAHEAD_DAYS = 7;

/** Una tarea sin fecha que lleva este tiempo abierta se sugiere archivar o reprogramar. */
const STALE_UNDATED_DAYS = 14;

/** Una tarea vencida hace este tiempo ya no es "urgente": es una fecha mal puesta. */
const STALE_OVERDUE_DAYS = 7;

const PRIORITY_LABELS = { 3: "Alta", 2: "Media", 1: "Baja" };

const TIMER_TICK_MS = 60 * 1000;
const TIMER_TICK_LITE_MS = 5 * 60 * 1000;

/* ------------------------------------------------------------
   Persistencia
   ------------------------------------------------------------ */
class Store {
  static KEYS = {
    view: "monoStudio.view",
    expanded: "monoStudio.expanded",
    module: "monoStudio.module",
    seoHost: "monoStudio.seoHost",
    seoPeriod: "monoStudio.seoPeriod",
    seoCache: "monoStudio.seoCache.v2",
    lastReview: "monoStudio.lastReview",
  };

  static API = "./api/store.php";
  static cache = { clients: [], requests: [], tasks: [], dismissed: [], ignoredHosts: [], rankRent: [] };

  static async init() {
    const res = await fetch(Store.API, { headers: { Accept: "application/json" } });
    if (!res.ok) throw new Error(`No se pudo conectar al servidor (${res.status})`);

    const data = await res.json();
    Store.cache = {
      clients: Array.isArray(data.clients) ? data.clients : [],
      requests: Array.isArray(data.requests) ? data.requests : [],
      tasks: Array.isArray(data.tasks) ? data.tasks : [],
      dismissed: Array.isArray(data.dismissed) ? data.dismissed : [],
      ignoredHosts: Array.isArray(data.ignoredHosts) ? data.ignoredHosts : [],
      rankRent: Array.isArray(data.rankRent) ? data.rankRent : [],
    };
    return Store.cache;
  }

  static async save(clients, requests, tasks, dismissed, ignoredHosts, rankRent = Store.cache.rankRent) {
    Store.cache = { clients, requests, tasks, dismissed, ignoredHosts, rankRent };
    const res = await fetch(Store.API, {
      method: "POST",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify(Store.cache),
    });
    if (!res.ok) {
      const err = await res.json().catch(() => ({}));
      throw new Error(err.error || `Error al guardar (${res.status})`);
    }
  }
}

/* ------------------------------------------------------------
   Finanzas
   ------------------------------------------------------------ */
class FinanceModule {
  static #clp = new Intl.NumberFormat("es-CL", {
    style: "currency",
    currency: "CLP",
    maximumFractionDigits: 0,
  });

  static formatCLP(amount) {
    return FinanceModule.#clp.format(Math.round(amount || 0));
  }

  /**
   * MRR = mensuales + (anuales ÷ 12) · ARR = anuales + (mensuales × 12).
   * Los clientes en desarrollo no facturan: cuentan como pipeline.
   */
  static computeMetrics(clients) {
    const totals = clients.reduce(
      (acc, c) => {
        const value = Number(c.valueCLP) || 0;
        if (c.inDevelopment) {
          acc.devCount += 1;
          acc.devPipeline += c.planType === "anual" ? value / 12 : value;
          return acc;
        }
        if (c.planType === "anual") acc.annual += value;
        else acc.monthly += value;
        return acc;
      },
      { annual: 0, monthly: 0, devCount: 0, devPipeline: 0 }
    );

    return {
      portfolio: totals.annual + totals.monthly,
      mrr: totals.monthly + totals.annual / 12,
      arr: totals.annual + totals.monthly * 12,
      devCount: totals.devCount,
      devPipeline: totals.devPipeline,
      activeCount: clients.length - totals.devCount,
    };
  }
}

/* ------------------------------------------------------------
   Fechas y cobros
   ------------------------------------------------------------ */
class BillingModule {
  static #short = new Intl.DateTimeFormat("es-CL", { day: "numeric", month: "short" });
  static #long = new Intl.DateTimeFormat("es-CL", { weekday: "short", day: "numeric", month: "long" });

  static toISODate(date) {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, "0");
    const d = String(date.getDate()).padStart(2, "0");
    return `${y}-${m}-${d}`;
  }

  static startOfDay(date = new Date()) {
    const d = new Date(date);
    d.setHours(0, 0, 0, 0);
    return d;
  }

  static parseDate(iso) {
    const [y, m, d] = String(iso).split("-").map(Number);
    return new Date(y, (m || 1) - 1, d || 1);
  }

  static daysUntil(isoDate) {
    const today = BillingModule.startOfDay();
    const target = BillingModule.startOfDay(BillingModule.parseDate(isoDate));
    return Math.round((target - today) / 86400000);
  }

  static urgency(days) {
    if (days < 0) return "overdue";
    if (days <= URGENT_DAYS) return "soon";
    return "normal";
  }

  static relativeLabel(days) {
    if (days < 0) return `Vencido hace ${Math.abs(days)} día${Math.abs(days) === 1 ? "" : "s"}`;
    if (days === 0) return "Hoy";
    if (days === 1) return "Mañana";
    return `En ${days} días`;
  }

  static formatShort(iso) {
    return BillingModule.#short.format(BillingModule.parseDate(iso));
  }

  static formatLong(iso) {
    return BillingModule.#long.format(BillingModule.parseDate(iso));
  }

  static migrateClient(client) {
    if (!client.nextBillingDate) {
      const d = new Date();
      d.setMonth(d.getMonth() + 1, 1);
      client.nextBillingDate = BillingModule.toISODate(d);
    }
    if (!Array.isArray(client.notes)) client.notes = [];
    if (!Array.isArray(client.watches)) client.watches = [];
    if (typeof client.siteUrl !== "string") client.siteUrl = "";
    if (!Array.isArray(client.siteAliases)) client.siteAliases = [];
    if (typeof client.githubRepo !== "string") client.githubRepo = "";
    return client;
  }

  static sortByBilling(clients) {
    return [...clients].sort(
      (a, b) =>
        BillingModule.parseDate(a.nextBillingDate).getTime() -
        BillingModule.parseDate(b.nextBillingDate).getTime()
    );
  }

  static buildCashFlowSeries(clients, days = CHART_WINDOW_DAYS) {
    const today = BillingModule.startOfDay();
    const buckets = [];
    for (let i = 0; i < days; i++) {
      const d = new Date(today);
      d.setDate(d.getDate() + i);
      buckets.push({ date: BillingModule.toISODate(d), total: 0, clients: [], isToday: i === 0 });
    }
    const map = new Map(buckets.map((b) => [b.date, b]));
    clients.forEach((c) => {
      const bucket = map.get(c.nextBillingDate);
      if (bucket) {
        bucket.total += Number(c.valueCLP) || 0;
        bucket.clients.push(c);
      }
    });
    return buckets;
  }

  static advanceBillingDate(client) {
    const d = BillingModule.parseDate(client.nextBillingDate);
    if (client.planType === "anual") d.setFullYear(d.getFullYear() + 1);
    else d.setMonth(d.getMonth() + 1);
    return BillingModule.toISODate(d);
  }
}

/* ------------------------------------------------------------
   Contacto
   ------------------------------------------------------------ */
class ContactModule {
  /** Normaliza a E.164 asumiendo Chile: "9 1234 5678" → "56912345678". */
  static normalizePhone(raw) {
    if (!raw) return null;
    const digits = String(raw).replace(/\D/g, "");
    if (!digits) return null;
    if (digits.startsWith("56") && digits.length >= 11) return digits;
    if (digits.length === 9 && digits.startsWith("9")) return `56${digits}`;
    if (digits.length === 8) return `569${digits}`;
    return digits;
  }

  static waLink(phone, clientName) {
    const normalized = ContactModule.normalizePhone(phone);
    if (!normalized) return null;
    const text = encodeURIComponent(`Hola ${clientName}, te escribo de Mono Studio.`);
    return `https://wa.me/${normalized}?text=${text}`;
  }

  static telLink(phone) {
    const normalized = ContactModule.normalizePhone(phone);
    return normalized ? `tel:+${normalized}` : null;
  }
}

/* ------------------------------------------------------------
   Search Console (proxy PHP)
   ------------------------------------------------------------ */
class GscModule {
  static API = "./api/gsc.php";

  static #url(action, extra = "") {
    const qs = extra ? `${extra}&` : "";
    return `${GscModule.API}?action=${action}&${qs}_=${Date.now()}`;
  }

  /** Un 502/504 viene del hosting, no de Google: el análisis tardó demasiado. */
  static #gatewayMessage(status) {
    if ([502, 503, 504].includes(status)) {
      return "El servidor cortó el análisis por tiempo (error " + status + "). Suele pasar en sitios con muchas URLs: vuelve a pulsar Actualizar, la segunda pasada aprovecha lo ya consultado.";
    }
    return `Search Console respondió ${status}`;
  }

  static async #get(action, extra = "") {
    const res = await fetch(GscModule.#url(action, extra), {
      cache: "no-store",
      headers: { Accept: "application/json" },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || GscModule.#gatewayMessage(res.status));
    return data;
  }

  static sites() {
    return GscModule.#get("sites");
  }

  static site(host, fresh = false) {
    return GscModule.#get("site", `host=${encodeURIComponent(host)}${fresh ? "&fresh=1" : ""}`);
  }

  static async saveConfig(payload) {
    const res = await fetch(GscModule.#url("config"), {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify(payload),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || "No se pudo guardar");
    return data;
  }

  static async indexUrls(payload) {
    const res = await fetch(GscModule.#url("index"), {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify(payload),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || GscModule.#gatewayMessage(res.status));
    return data;
  }

  static keywords(host, fresh = false) {
    return GscModule.#get("keywords", `host=${encodeURIComponent(host)}${fresh ? "&fresh=1" : ""}`);
  }

  static async keywordsAi(host, fresh = false) {
    const res = await fetch(GscModule.#url("keywords-ai"), {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, fresh }),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || GscModule.#gatewayMessage(res.status));
    return data;
  }

  static hostOf(url) {
    try {
      return new URL(String(url)).hostname.replace(/^www\./i, "").toLowerCase();
    } catch {
      return "";
    }
  }

  /** Dominio principal y alias guardados en el cliente. */
  static hostsOf(client) {
    const out = [];
    const add = (raw) => {
      const value = String(raw || "").trim();
      if (!value) return;
      const host = GscModule.hostOf(value.includes("://") ? value : `https://${value}`);
      if (host && !out.includes(host)) out.push(host);
    };
    add(client?.siteUrl);
    (client?.siteAliases || []).forEach(add);
    return out;
  }

  static pageCanResubmit(row) {
    const status = row?.indexStatus || {};
    if (status.tone === "indexed") return false;
    if (status.canResubmit) return true;
    const reason = String(status.reason || "");
    const coverage = String(status.coverage || "");
    return reason.startsWith("Descubierta") || /discovered/i.test(coverage);
  }

  static parsePages(raw) {
    return String(raw || "")
      .split("\n")
      .map((line) => line.trim())
      .filter(Boolean)
      .slice(0, 40)
      .map((line) => {
        const [url, ...rest] = line.split("|");
        return { url: url.trim(), label: rest.join("|").trim() };
      })
      .filter((p) => /^https?:\/\//i.test(p.url));
  }

  static serializePages(pages) {
    return (pages || [])
      .filter((p) => p?.url)
      .map((p) => (p.label ? `${p.url} | ${p.label}` : p.url))
      .join("\n");
  }

  static fmt(n) {
    return new Intl.NumberFormat("es-CL").format(Math.round(n || 0));
  }

  static pct(n) {
    return `${((n || 0) * 100).toFixed(1)}%`;
  }

  static pos(n) {
    return (n || 0).toFixed(1);
  }

  static delta(value, { invert = false, percent = false, position = false } = {}) {
    if (!value) return { text: "sin cambio", cls: "" };
    const up = invert ? value < 0 : value > 0;
    const sign = value > 0 ? "+" : "";
    let text;
    if (percent) text = `${sign}${(value * 100).toFixed(1)} pp`;
    else if (position) text = `${value > 0 ? "↑" : "↓"} ${Math.abs(value).toFixed(1)}`;
    else text = `${sign}${GscModule.fmt(value)}`;
    return { text, cls: up ? "is-up" : "is-down" };
  }

  static PERIODS = [
    { id: "7d", label: "7 días", days: 7 },
    { id: "28d", label: "28 días", days: 28 },
    { id: "90d", label: "3 meses", days: 90 },
    { id: "180d", label: "6 meses", days: 180 },
  ];

  static periodsOf(data) {
    if (Array.isArray(data?.periods) && data.periods.length) return data.periods;
    if (!data?.totals) return [];
    return [
      {
        id: "28d",
        label: "28 días",
        days: 28,
        range: data.range,
        totals: data.totals,
        delta: data.totalsDelta || {},
      },
    ];
  }

  static periodOf(data, id) {
    const list = GscModule.periodsOf(data);
    return list.find((p) => p.id === id) || list[0] || null;
  }

  static expectedCtr(position) {
    const curve = { 1: 0.28, 2: 0.155, 3: 0.1, 4: 0.072, 5: 0.054, 6: 0.042, 7: 0.033, 8: 0.027, 9: 0.022, 10: 0.019 };
    const p = Math.max(1, Math.round(position || 0));
    if (!position) return 0;
    if (p <= 10) return curve[p];
    return p <= 20 ? 0.009 : 0.003;
  }

  static pagePath(url) {
    try {
      const path = new URL(String(url)).pathname || "/";
      return path === "/" ? "/" : path.replace(/\/$/, "");
    } catch {
      return String(url || "");
    }
  }
}

/** Auditoría SEO integral (DOM por lotes + GitHub + prompt Cursor). */
class SeoAuditModule {
  static API = "./api/seo-audit.php";

  static #gateway(status, context = "batch") {
    if ([502, 503, 504].includes(status)) {
      if (context === "gold-plan") {
        return "El servidor no pudo completar la actualización del plan. Reintentá sin volver a sincronizar el sitio.";
      }
      if (context === "plan") {
        return "Gemini o el servidor tardaron demasiado. Reintentá el plan: lo ya calculado (HTML, keywords, métricas) queda en caché.";
      }
      return "El servidor cortó por tiempo. Volvé a pulsar Continuar lote: lo ya leído queda guardado.";
    }
    return context === "plan" || context === "gold-plan"
      ? `El plan respondió ${status}`
      : `La auditoría respondió ${status}`;
  }

  static async #read(res, context = "batch") {
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || SeoAuditModule.#gateway(res.status, context));
    return data;
  }

  static status(host, repo = "", focus = "integral") {
    const qs = `action=status&host=${encodeURIComponent(host)}&repo=${encodeURIComponent(repo || "")}&focus=${encodeURIComponent(focus || "integral")}&_=${Date.now()}`;
    return fetch(`${SeoAuditModule.API}?${qs}`, {
      cache: "no-store",
      headers: { Accept: "application/json" },
    }).then((res) => SeoAuditModule.#read(res));
  }

  static domBatch(host, fresh = false) {
    return fetch(`${SeoAuditModule.API}?action=dom-batch`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, fresh }),
    }).then((res) => SeoAuditModule.#read(res, "batch"));
  }

  static repoScan(host, repo, fresh = false) {
    return fetch(`${SeoAuditModule.API}?action=repo-scan`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, repo, fresh }),
    }).then((res) => SeoAuditModule.#read(res, "batch"));
  }

  static domTouch(host, urls) {
    return fetch(`${SeoAuditModule.API}?action=dom-touch`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, urls }),
    }).then((res) => SeoAuditModule.#read(res, "batch"));
  }

  static cursorAudit(host, fresh = false, focus = "integral") {
    return fetch(`${SeoAuditModule.API}?action=cursor-audit`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, fresh, focus }),
    }).then((res) => SeoAuditModule.#read(res, "gold-plan"));
  }

  static radiografia(host, repo = "", fresh = false) {
    return fetch(`${SeoAuditModule.API}?action=radiografia`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, repo, fresh }),
    }).then((res) => SeoAuditModule.#read(res, "plan"));
  }

  static radiografiaCached(host) {
    const qs = `action=radiografia&host=${encodeURIComponent(host)}&_=${Date.now()}`;
    return fetch(`${SeoAuditModule.API}?${qs}`, {
      cache: "no-store",
      headers: { Accept: "application/json" },
    }).then((res) => SeoAuditModule.#read(res));
  }

  static markApplied(host, cambio, commitSha = "") {
    return fetch(`${SeoAuditModule.API}?action=mark-applied`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, cambio, commitSha }),
    }).then((res) => SeoAuditModule.#read(res));
  }

  static unmarkApplied(host, key) {
    return fetch(`${SeoAuditModule.API}?action=unmark-applied`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, key }),
    }).then((res) => SeoAuditModule.#read(res));
  }

  static verifyApplied(host) {
    return fetch(`${SeoAuditModule.API}?action=verify-applied`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host }),
    }).then((res) => SeoAuditModule.#read(res, "batch"));
  }

  static refreshContext(host, repo = "", fresh = true) {
    return fetch(`${SeoAuditModule.API}?action=refresh-context`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, repo, fresh }),
    }).then((res) => SeoAuditModule.#read(res, "batch"));
  }

  static serpSync(host, repo = "", focus = "integral") {
    return fetch(`${SeoAuditModule.API}?action=serp-sync`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, repo, focus }),
    }).then((res) => SeoAuditModule.#read(res, "batch"));
  }

  /** Etiqueta corta de frescura a partir de timestamp Unix (segundos). */
  static fmtStamp(ts) {
    const at = Number(ts || 0);
    if (!at) return "";
    const sec = Math.max(0, Math.floor(Date.now() / 1000 - at));
    let rel = "ahora";
    if (sec >= 86400) rel = `${Math.round(sec / 86400)}d`;
    else if (sec >= 3600) rel = `${Math.round(sec / 3600)}h`;
    else if (sec >= 60) rel = `${Math.max(1, Math.round(sec / 60))}m`;
    const d = new Date(at * 1000);
    const now = new Date();
    const sameDay = d.toDateString() === now.toDateString();
    const hh = String(d.getHours()).padStart(2, "0");
    const mm = String(d.getMinutes()).padStart(2, "0");
    const clock = `${hh}:${mm}`;
    if (sameDay) return `hoy ${clock} · hace ${rel}`;
    const dd = String(d.getDate()).padStart(2, "0");
    const mo = String(d.getMonth() + 1).padStart(2, "0");
    return `${dd}/${mo} ${clock} · hace ${rel}`;
  }

  static fmtStampShort(ts) {
    const at = Number(ts || 0);
    if (!at) return "";
    const sec = Math.max(0, Math.floor(Date.now() / 1000 - at));
    if (sec < 60) return "ahora";
    if (sec < 3600) return `${Math.max(1, Math.round(sec / 60))}m`;
    if (sec < 86400) return `${Math.round(sec / 3600)}h`;
    return `${Math.round(sec / 86400)}d`;
  }
}

/** Google Business Profile vía Places API (New). */
class GbpModule {
  static API = "./api/gbp.php";

  static async #read(res) {
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `Google Maps respondió ${res.status}`);
    return data;
  }

  static status(host, fresh = false) {
    const qs = `action=status&host=${encodeURIComponent(host)}${fresh ? "&fresh=1" : ""}&_=${Date.now()}`;
    return fetch(`${GbpModule.API}?${qs}`, {
      cache: "no-store",
      headers: { Accept: "application/json" },
    }).then((res) => GbpModule.#read(res));
  }

  static search(host, q = "") {
    const qs = `action=search&host=${encodeURIComponent(host)}&q=${encodeURIComponent(q)}&_=${Date.now()}`;
    return fetch(`${GbpModule.API}?${qs}`, {
      cache: "no-store",
      headers: { Accept: "application/json" },
    }).then((res) => GbpModule.#read(res));
  }

  static link(host, placeId, placeQuery = "") {
    return fetch(`${GbpModule.API}?action=link`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, placeId, placeQuery }),
    }).then((res) => GbpModule.#read(res));
  }

  static unlink(host) {
    return fetch(`${GbpModule.API}?action=unlink`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host }),
    }).then((res) => GbpModule.#read(res));
  }

  static refresh(host) {
    return fetch(`${GbpModule.API}?action=refresh`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host }),
    }).then((res) => GbpModule.#read(res));
  }

  static stars(rating) {
    if (rating == null || Number.isNaN(Number(rating))) return "—";
    const n = Math.max(0, Math.min(5, Number(rating)));
    const full = Math.floor(n);
    const half = n - full >= 0.4 && n - full < 0.9;
    return `${"★".repeat(full)}${half ? "½" : ""}${"☆".repeat(Math.max(0, 5 - full - (half ? 1 : 0)))} ${n.toFixed(1)}`;
  }
}

class ReportModule {
  static API = "./api/report.php";

  static async #read(res) {
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `El informe respondió ${res.status}`);
    return data;
  }

  static properties() {
    return fetch(`${ReportModule.API}?action=properties&_=${Date.now()}`, {
      cache: "no-store",
      headers: { Accept: "application/json" },
    }).then((res) => ReportModule.#read(res));
  }

  static build(host, lang, fresh = false, variant = "studio") {
    const qs = `action=build&host=${encodeURIComponent(host)}&lang=${encodeURIComponent(lang)}&variant=${encodeURIComponent(variant)}${fresh ? "&fresh=1" : ""}&_=${Date.now()}`;
    return fetch(`${ReportModule.API}?${qs}`, {
      cache: "no-store",
      headers: { Accept: "application/json" },
    }).then((res) => ReportModule.#read(res));
  }

  static pdf(host, lang, fresh = false, variant = "studio") {
    return fetch(`${ReportModule.API}?action=pdf`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({ host, lang, variant, fresh: fresh ? 1 : 0 }),
    }).then((res) => ReportModule.#read(res));
  }

  static prefs(payload) {
    return fetch(`${ReportModule.API}?action=prefs`, {
      method: "POST",
      cache: "no-store",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify(payload),
    }).then((res) => ReportModule.#read(res));
  }
}

/**
 * Caché de resultados SEO por host. Vive en sessionStorage para que cambiar
 * de pestaña sea instantáneo sin volver a golpear la API de Google.
 */
/**
 * Salud 1–5 estrellas. Espejo de ersComputeSeoStars() en lib.php: mismos umbrales,
 * para que la cartera, Rank & Rent y el perfil digan lo mismo aunque el radar no haya cargado.
 */
class SeoStars {
  static COPY = {
    0: { label: "Sin calificar", advice: "Sincronizar sitio" },
    1: { label: "Intervención urgente", advice: "Corregir ya" },
    2: { label: "Atención prioritaria", advice: "Correr Prompt de Oro" },
    3: { label: "Oportunidad abierta", advice: "Prompt de Oro con foco" },
    4: { label: "Sólida", advice: "Pulido puntual" },
    5: { label: "Andando bien", advice: "Mejor no tocar" },
  };

  static compute(m) {
    if (!m || !m.available) return { stars: 0, ...SeoStars.COPY[0], doNotTouch: false };
    const clicks = Number(m.clicks) || 0;
    const delta = Number(m.deltaClicks) || 0;
    const critical = Number(m.critical) || 0;
    const notIndexed = Number(m.notIndexed) || 0;
    const potential = Number(m.potentialClicks) || 0;
    const dropPct = clicks > 0 && delta < 0 ? Math.abs(delta) / Math.max(1, clicks - delta) : 0;
    let stars = 5;
    if (critical >= 3 || dropPct >= 0.35 || m.mapsDown) stars = 1;
    else if (critical >= 1 || dropPct >= 0.15 || notIndexed >= 5) stars = 2;
    else if (potential >= Math.max(15, Math.round(clicks * 0.25)) || dropPct > 0 || notIndexed > 0) stars = 3;
    else if (potential > 0) stars = 4;
    return { stars, ...SeoStars.COPY[stars], doNotTouch: stars === 5 };
  }

  static html(health, { withLabel = false } = {}) {
    const n = Number(health?.stars) || 0;
    const star = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/></svg>';
    const cells = Array.from({ length: 5 }, (_, i) => `<i class="${i < n ? "is-on" : ""}">${star}</i>`).join("");
    const text = n === 0 ? "Sin calificar" : `${n} de 5 estrellas · ${health.label}`;
    const label = withLabel ? `<span class="stars__label">${health.advice || ""}</span>` : "";
    return `<span class="stars stars--${n}" role="img" aria-label="${text}" title="${text} · ${health.advice || ""}">${cells}${label}</span>`;
  }
}

class SeoStore {
  static data = new Map();

  /** Persistimos un recorte en localStorage (sobrevive al cerrar el tab). El full vive en el server. */
  static slim(value) {
    if (!value || typeof value !== "object") return value;
    const pages = Array.isArray(value.pages) ? value.pages.slice(0, 40) : [];
    return {
      version: value.version,
      fetchedAt: value.fetchedAt,
      fullFetchedAt: value.fullFetchedAt,
      radarRefreshedAt: value.radarRefreshedAt,
      radarRefresh: value.radarRefresh,
      isPartialRadar: value.isPartialRadar,
      cached: value.cached,
      error: value.error,
      totals: value.totals,
      totalsDelta: value.totalsDelta,
      range: value.range,
      periods: value.periods,
      inventory: value.inventory,
      analysis: value.analysis,
      signals: Array.isArray(value.signals) ? value.signals.slice(0, 20) : value.signals,
      diagnostics: value.diagnostics,
      trend: value.trend?.months ? { months: value.trend.months } : undefined,
      pages: pages.map((p) => ({
        url: p.url,
        current: p.current,
        delta: p.delta,
        thermometer: p.thermometer,
        lastmod: p.lastmod || "",
        indexStatus: p.indexStatus
          ? {
              label: p.indexStatus.label,
              tone: p.indexStatus.tone,
              reason: p.indexStatus.reason,
              coverage: p.indexStatus.coverage,
              lastCrawl: p.indexStatus.lastCrawl || "",
            }
          : null,
        queries: Array.isArray(p.queries) ? p.queries.slice(0, 3) : [],
      })),
    };
  }

  static #readBucket() {
    try {
      const raw = localStorage.getItem(Store.KEYS.seoCache);
      if (raw) return JSON.parse(raw);
    } catch {
      /* ignore */
    }
    // Migración one-shot desde sessionStorage viejo
    try {
      const legacy = sessionStorage.getItem("monoStudio.seoCache");
      if (legacy) {
        sessionStorage.removeItem("monoStudio.seoCache");
        return JSON.parse(legacy);
      }
    } catch {
      /* ignore */
    }
    return null;
  }

  static load() {
    try {
      const parsed = SeoStore.#readBucket();
      if (!parsed || typeof parsed !== "object") return;
      const maxAgeSec = 7 * 24 * 3600; // descarta basura de más de 7 días
      const now = Date.now() / 1000;
      Object.entries(parsed).forEach(([host, value]) => {
        const at = Number(value?.fetchedAt || 0);
        if (at && now - at > maxAgeSec) return;
        SeoStore.data.set(host, value);
      });
    } catch {
      try {
        localStorage.removeItem(Store.KEYS.seoCache);
      } catch {
        /* ignore */
      }
    }
  }

  static persist() {
    try {
      const slimEntries = [...SeoStore.data.entries()].map(([host, value]) => [host, SeoStore.slim(value)]);
      localStorage.setItem(Store.KEYS.seoCache, JSON.stringify(Object.fromEntries(slimEntries)));
    } catch {
      try {
        localStorage.removeItem(Store.KEYS.seoCache);
      } catch {
        /* ignore */
      }
    }
  }

  static get(host) {
    return SeoStore.data.get(host) || null;
  }

  static set(host, value) {
    SeoStore.data.set(host, value);
    SeoStore.persist();
  }

  /** Edad del barrido GSC completo en horas (ignora sello parcial del radar). */
  static ageHours(host) {
    const data = SeoStore.get(host);
    const at = Number(data?.fullFetchedAt || data?.fetchedAt || 0);
    if (!at) return null;
    return Math.max(0, (Date.now() / 1000 - at) / 3600);
  }
}

/* ------------------------------------------------------------
   Tareas: jerarquía (1 nivel), estancamiento y reprogramación
   ------------------------------------------------------------ */
class TaskModule {
  static childrenMap(tasks) {
    const map = new Map();
    tasks.forEach((t) => {
      if (!t.parentId) return;
      if (!map.has(t.parentId)) map.set(t.parentId, []);
      map.get(t.parentId).push(t);
    });
    return map;
  }

  static isRoot(task) {
    return !task.parentId;
  }

  static isOpenRoot(task) {
    return !task.doneAt && !task.parentId;
  }

  static ageDays(task) {
    if (!task.createdAt) return 0;
    return Math.floor((Date.now() - Number(task.createdAt)) / 86400000);
  }

  /** Fecha efectiva: la más cercana entre la tarea y sus pasos abiertos. */
  static effectiveDue(task, children = []) {
    return [task.dueDate, ...children.filter((c) => !c.doneAt).map((c) => c.dueDate)]
      .filter(Boolean)
      .sort()[0] || "";
  }

  static isStale(task, children = []) {
    if (task.doneAt || task.parentId || task.status === "someday") return false;
    const due = TaskModule.effectiveDue(task, children);
    if (due) return BillingModule.daysUntil(due) <= -STALE_OVERDUE_DAYS;
    return TaskModule.ageDays(task) >= STALE_UNDATED_DAYS;
  }

  /** Lun–jue → viernes de esta semana; vie–dom → lunes siguiente. */
  static rescheduleDate(now = new Date()) {
    const d = BillingModule.startOfDay(now);
    const dow = d.getDay();
    const offset = dow >= 1 && dow <= 4 ? 5 - dow : (8 - dow) % 7;
    d.setDate(d.getDate() + offset);
    return BillingModule.toISODate(d);
  }

  static areas(tasks) {
    const set = new Set();
    tasks.forEach((t) => {
      if (!t.doneAt && t.area) set.add(t.area);
    });
    return [...set].sort((a, b) => a.localeCompare(b, "es"));
  }

  static create(fields) {
    return {
      id: crypto.randomUUID(),
      title: "",
      clientId: "",
      parentId: "",
      area: "",
      priority: 2,
      status: "open",
      notes: "",
      kind: "manual",
      ref: "",
      dueDate: "",
      createdAt: Date.now(),
      doneAt: 0,
      ...fields,
    };
  }
}

/* ------------------------------------------------------------
   Agenda: un solo modelo de item para todo lo pendiente
   ------------------------------------------------------------ */
class Agenda {
  static GROUPS = { money: "Dinero", seo: "SEO", task: "Tareas" };

  static seoKey(host, signalId) {
    return `seo:${host}:${signalId}`;
  }

  static build({ clients, requests, tasks, dismissed = [] }) {
    const hidden = new Set(dismissed.map((d) => d.id));
    return [
      ...Agenda.#fromBilling(clients),
      ...Agenda.#fromWatches(clients),
      ...Agenda.#fromRequests(requests, clients),
      ...Agenda.#fromTasks(tasks, clients),
      ...Agenda.#fromSeo(clients, hidden),
    ].filter((item) => !hidden.has(item.id)).sort(
      (a, b) =>
        b.severity - a.severity ||
        (b.priority ?? 2) - (a.priority ?? 2) ||
        (a.due || "9999").localeCompare(b.due || "9999") ||
        a.title.localeCompare(b.title)
    );
  }

  static #fromBilling(clients) {
    const items = [];
    clients.forEach((client) => {
      const days = BillingModule.daysUntil(client.nextBillingDate);

      if (client.inDevelopment) {
        if (days > 0) return;
        items.push({
          id: `dev:${client.id}`,
          group: "money",
          severity: 2,
          title: `Lanzar ${client.name}`,
          detail: `Fecha estimada ${BillingModule.formatLong(client.nextBillingDate)}. Al activarlo suma ${FinanceModule.formatCLP(client.valueCLP)} al plan ${client.planType}.`,
          clientId: client.id,
          clientName: client.name,
          actions: [
            { label: "Activar", act: "activate", value: client.id, primary: true },
            ...Agenda.#contactActions(client),
          ],
        });
        return;
      }

      if (days > URGENT_DAYS) return;
      items.push({
        id: `bill:${client.id}`,
        group: "money",
        severity: days < 0 ? 3 : 2,
        title: `Cobrar a ${client.name}`,
        detail: `${FinanceModule.formatCLP(client.valueCLP)} · ${BillingModule.relativeLabel(days)} (${BillingModule.formatLong(client.nextBillingDate)})`,
        clientId: client.id,
        clientName: client.name,
        actions: [
          { label: "Cobrado", act: "paid", value: client.id, primary: true },
          ...Agenda.#contactActions(client),
        ],
      });
    });
    return items;
  }

  static #contactActions(client) {
    const wa = ContactModule.waLink(client.phone, client.name);
    return wa ? [{ label: "WhatsApp", act: "link", value: wa }] : [];
  }


  static #fromWatches(clients) {
    const items = [];
    const moneyTypes = new Set(["rank_rent_billing", "billing_start"]);
    clients.forEach((client) => {
      (client.watches || []).forEach((watch) => {
        if ((watch.status || "open") !== "open") return;
        const due = watch.dueDate || "";
        let days = null;
        if (due) {
          days = BillingModule.daysUntil(due);
          if (days > TASK_LOOKAHEAD_DAYS) return;
        }
        const overdue = days != null && days < 0;
        const dueToday = days === 0;
        const prio = Number(watch.priority) || 2;
        let severity = prio >= 3 ? 2 : 1;
        if (overdue) severity = 3;
        else if (dueToday) severity = Math.max(severity, 2);

        const type = watch.type || "custom";
        const group = moneyTypes.has(type) ? "money" : "task";
        const when = due
          ? overdue
            ? `Vencido · ${BillingModule.relativeLabel(days)}`
            : BillingModule.relativeLabel(days)
          : "Sin fecha";
        items.push({
          id: `watch:${watch.id}`,
          group,
          severity,
          title: watch.title,
          detail: `${client.name} · ${when}${watch.detail ? ` · ${watch.detail}` : ""}`,
          clientId: client.id,
          clientName: client.name,
          actions: [
            { label: "Hecho", act: "watch-done", value: `${client.id}|${watch.id}`, primary: true },
            ...(watch.url ? [{ label: "Abrir", act: "link", value: watch.url }] : []),
            ...Agenda.#contactActions(client),
          ],
        });
      });
    });
    return items;
  }

  static #fromRequests(requests, clients) {
    return requests
      .filter((r) => r.status === "activa")
      .map((req) => {
        const client = clients.find((c) => c.id === req.clientId);
        const hours = Math.floor((Date.now() - Number(req.createdAt)) / 3600000);
        const overdue = hours >= OVERDUE_HOURS;
        return {
          id: `req:${req.id}`,
          group: "task",
          severity: overdue ? 3 : 1,
          title: req.description,
          detail: overdue
            ? `Solicitud abierta hace ${Math.floor(hours / 24)} día${Math.floor(hours / 24) === 1 ? "" : "s"}`
            : `Solicitud abierta hace ${hours}h`,
          clientId: client?.id || "",
          clientName: client?.name || "Cliente eliminado",
          actions: [{ label: "Completar", act: "request-done", value: req.id, primary: true }],
        };
      });
  }

  static #fromTasks(tasks, clients) {
    const items = [];
    const children = TaskModule.childrenMap(tasks);

    tasks
      .filter((t) => TaskModule.isOpenRoot(t) && t.status !== "someday")
      .forEach((task) => {
        const client = clients.find((c) => c.id === task.clientId);
        const subs = children.get(task.id) || [];
        const due = TaskModule.effectiveDue(task, subs);
        const priority = Number(task.priority) || 2;
        const stale = TaskModule.isStale(task, subs);

        // Sin fecha, la prioridad es la única señal de orden; con fecha, manda la fecha.
        let severity = priority >= 3 ? 2 : 1;
        let when = "Sin fecha";
        if (due) {
          const days = BillingModule.daysUntil(due);
          if (days > TASK_LOOKAHEAD_DAYS) return;
          severity = days <= 0 ? 3 : days <= 2 ? 2 : Math.max(1, severity);
          when = BillingModule.relativeLabel(days);
        }
        if (stale) {
          severity = 1;
          when = due
            ? `${when} · ¿sigue vigente?`
            : `Sin movimiento hace ${TaskModule.ageDays(task)} días · ¿sigue vigente?`;
        }

        const doneSubs = subs.filter((s) => s.doneAt).length;
        const detail = [
          when,
          subs.length ? `${doneSubs}/${subs.length} paso${subs.length === 1 ? "" : "s"}` : "",
          task.notes || "",
        ].filter(Boolean).join(" · ");

        items.push({
          id: `task:${task.id}`,
          group: "task",
          severity,
          priority,
          due,
          stale,
          title: task.title,
          detail,
          area: task.area || "",
          clientId: client?.id || "",
          clientName: client?.name || task.area || "",
          subtasks: subs.map((s) => ({ id: s.id, title: s.title, done: !!s.doneAt })),
          actions: [
            { label: "Hecho", act: "task-done", value: task.id, primary: true },
            ...(task.ref ? [{ label: "Abrir", act: "link", value: task.ref }] : []),
            ...(stale
              ? [
                  { label: "Reprogramar", act: "task-reschedule", value: task.id },
                  { label: "Algún día", act: "task-someday", value: task.id },
                ]
              : []),
            { label: "Quitar", act: "task-delete", value: task.id, subtle: true },
          ],
        });
      });
    return items;
  }

  /** Recorre todo lo analizado, no solo lo vinculado a un cliente. */
  static #fromSeo(clients, hidden = new Set()) {
    const items = [];

    SeoStore.data.forEach((cached, host) => {
      if (!cached?.signals?.length) return;
      const client = clients.find((c) => GscModule.hostsOf(c).includes(host));
      // Prioriza críticos (indexación, caídas fuertes) en la agenda del día.
      const ranked = cached.signals.filter((s) => !hidden.has(Agenda.seoKey(host, s.id))).sort((a, b) => {
        const aSite = a.kind === "site-noindex" ? 1 : 0;
        const bSite = b.kind === "site-noindex" ? 1 : 0;
        if (aSite !== bSite) return bSite - aSite;
        return (Number(b.severity) || 0) - (Number(a.severity) || 0);
      });

      ranked.slice(0, 6).forEach((signal) => {
        items.push({
          id: Agenda.seoKey(host, signal.id),
          group: "seo",
          severity: Number(signal.severity) || 1,
          title: signal.title,
          detail: `${signal.detail} · ${signal.metric}`,
          clientId: client?.id || "",
          clientName: client?.name || host,
          actions: [
            ...(signal.kind === "noindex" && signal.url
              ? [{ label: "Indexar", act: "index-url", value: `${host}|${signal.url}`, primary: true }]
              : signal.kind === "site-noindex"
                ? [{ label: "Indexar pendientes", act: "index-pending", value: host, primary: true }]
                : [{ label: "Anotar tarea", act: "signal-task", value: `${host}|${signal.id}`, primary: true }]),
            ...(signal.url ? [{ label: "Ver página", act: "link", value: signal.url }] : []),
            { label: "Ver sitio", act: "open-seo", value: host },
            { label: "Descartar", act: "dismiss", value: Agenda.seoKey(host, signal.id), subtle: true },
          ],
        });
      });
    });

    return items;
  }
}

/* ------------------------------------------------------------
   Rank & Rent
   ------------------------------------------------------------ */
class RankRentModule {
  static STAGES = {
    rented: { label: "Arrendada", tone: "rented" },
    trial: { label: "En prueba", tone: "trial" },
    available: { label: "Disponible", tone: "available" },
    incubating: { label: "Incubando", tone: "incubating" },
    upcoming: { label: "Próximo", tone: "upcoming" },
  };

  static GMB_STATES = {
    none: { label: "Sin ficha", tone: "off" },
    pending: { label: "Pendiente", tone: "warn" },
    active: { label: "Activa", tone: "on" },
  };

  static PRIORITIES = {
    3: { short: "P1", label: "Alta", tone: "high" },
    2: { short: "P2", label: "Media", tone: "med" },
    1: { short: "P3", label: "Baja", tone: "low" },
  };

  static CONTACT_ROLES = {
    tenant: "Arrendatario",
    trial: "En prueba",
    lead: "Interesado",
  };

  static migrate(item) {
    const row = { ...(item || {}) };
    row.id = String(row.id || `rr-${Date.now()}`);
    row.code = String(row.code || "");
    row.title = String(row.title || row.siteUrl || "Sin nombre");
    row.siteUrl = String(row.siteUrl || "");
    row.clientId = String(row.clientId || "");
    row.githubRepo = String(row.githubRepo || "");
    row.niche = String(row.niche || "");
    row.city = String(row.city || "");
    row.stage = RankRentModule.STAGES[row.stage] ? row.stage : "available";
    row.priority = [1, 2, 3].includes(Number(row.priority)) ? Number(row.priority) : 2;
    row.flowOk = Boolean(row.flowOk);
    const cycle = Number(row.reviewCycleDays);
    row.reviewCycleDays = Number.isFinite(cycle) && cycle >= 7 && cycle <= 180 ? cycle : 45;
    row.lastReviewedAt = typeof row.lastReviewedAt === "string" ? row.lastReviewedAt : "";
    row.gmbStatus = RankRentModule.GMB_STATES[row.gmbStatus] ? row.gmbStatus : "none";
    row.gmbUrl = String(row.gmbUrl || "");
    row.monthlyCLP = Math.max(0, Number(row.monthlyCLP) || 0);
    row.billingDay = Math.max(0, Math.min(31, Number(row.billingDay) || 0));
    row.trialEndsAt = typeof row.trialEndsAt === "string" ? row.trialEndsAt : "";
    row.contacts = Array.isArray(row.contacts) ? row.contacts : [];
    row.tasks = Array.isArray(row.tasks) ? row.tasks : [];
    row.notes = String(row.notes || "");
    row.createdAt = Number(row.createdAt) || Date.now();
    return row;
  }

  static hostOf(item) {
    const raw = String(item?.siteUrl || "").trim();
    if (!raw) return "";
    return GscModule.hostOf(raw.includes("://") ? raw : `https://${raw}`);
  }

  static nextCode(items) {
    let max = 0;
    (items || []).forEach((item) => {
      const m = /^RR(\d+)$/i.exec(String(item.code || "").trim());
      if (m) max = Math.max(max, Number(m[1]));
    });
    return `RR${String(max + 1).padStart(2, "0")}`;
  }

  static reviewInfo(item) {
    const cycle = Math.max(7, Math.min(180, Number(item.reviewCycleDays) || 45));
    if (item.stage === "upcoming" && !item.lastReviewedAt) {
      return { state: "upcoming", daysLeft: null, label: "Por lanzar", short: "Próximo", overdue: false, dueSoon: false };
    }
    if (!item.lastReviewedAt || !/^\d{4}-\d{2}-\d{2}$/.test(item.lastReviewedAt)) {
      return { state: "unreviewed", daysLeft: -1, label: "Sin revisar", short: "Sin rev.", overdue: true, dueSoon: true };
    }
    const today = BillingModule.startOfDay();
    const last = BillingModule.startOfDay(BillingModule.parseDate(item.lastReviewedAt));
    const elapsed = Math.round((today - last) / 86400000);
    const daysLeft = cycle - elapsed;
    const overdue = daysLeft < 0;
    const dueToday = daysLeft === 0;
    const dueSoon = daysLeft >= 0 && daysLeft <= 7;
    const label = overdue
      ? `Vencida ${Math.abs(daysLeft)}d`
      : dueToday
        ? "Toca hoy"
        : `Faltan ${daysLeft}d`;
    const short = overdue ? `-${Math.abs(daysLeft)}d` : dueToday ? "Hoy" : `${daysLeft}d`;
    return {
      state: overdue ? "overdue" : dueSoon ? "soon" : "ok",
      daysLeft,
      label,
      short,
      overdue,
      dueSoon,
    };
  }

  static trialDaysLeft(item) {
    if (item.stage !== "trial" || !item.trialEndsAt || !/^\d{4}-\d{2}-\d{2}$/.test(item.trialEndsAt)) {
      return null;
    }
    return BillingModule.daysUntil(item.trialEndsAt);
  }

  static openTasks(item) {
    return (item.tasks || []).filter((t) => !t.done);
  }

  static primaryContact(item) {
    const list = item.contacts || [];
    return (
      list.find((c) => c.role === "tenant") ||
      list.find((c) => c.role === "trial") ||
      list[0] ||
      null
    );
  }

  static attentionScore(item, effectiveGmbStatus = item.gmbStatus) {
    const prio = Number(item.priority) || 2;
    const rev = RankRentModule.reviewInfo(item);
    const trialDays = RankRentModule.trialDaysLeft(item);
    const openCount = RankRentModule.openTasks(item).length;

    let score = prio * 100;
    if (item.stage === "upcoming") {
      score -= 80;
    } else {
      if (rev.state === "unreviewed") score += 160;
      else if (rev.overdue) score += 140 + Math.min(60, Math.abs(rev.daysLeft));
      else if (rev.dueSoon) score += 65;

      if (item.stage === "available" && item.flowOk) score += 90;
      if (trialDays !== null && trialDays <= 5) score += 120;
      if (effectiveGmbStatus !== "active") score += 20;
    }
    score += Math.min(45, openCount * 15);
    return score;
  }

  static needsAttention(item) {
    const rev = RankRentModule.reviewInfo(item);
    const trialDays = RankRentModule.trialDaysLeft(item);
    return (
      Number(item.priority) === 3 ||
      rev.overdue ||
      rev.dueSoon ||
      (item.stage === "available" && item.flowOk) ||
      (trialDays !== null && trialDays <= 7) ||
      RankRentModule.openTasks(item).length > 0
    );
  }

  static cyclePriority(current) {
    const n = Number(current) || 2;
    if (n === 3) return 2;
    if (n === 2) return 1;
    return 3;
  }

  static cycleGmb(current) {
    if (current === "none") return "pending";
    if (current === "pending") return "active";
    return "none";
  }
}

/* ------------------------------------------------------------
   Controlador
   ------------------------------------------------------------ */
class AppController {
  static isLiteDevice() {
    if (window.matchMedia("(max-width: 900px), (pointer: coarse)").matches) return true;
    if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) return true;
    if (navigator.connection?.saveData) return true;
    if ((navigator.hardwareConcurrency || 8) <= 4) return true;
    return false;
  }

  constructor({ clients, requests, tasks, dismissed = [], ignoredHosts = [], rankRent = [] }) {
    this.clients = clients.map(BillingModule.migrateClient);
    this.requests = requests;
    this.tasks = tasks;
    this.dismissed = dismissed;
    this.ignoredHosts = ignoredHosts;
    this.rankRent = (Array.isArray(rankRent) ? rankRent : []).map(RankRentModule.migrate);
    this.rrFilter = "all";
    this.rrSort = "focus";
    this.rrQuery = "";
    this.editingRrId = null;
    this.rrGbpQueued = new Set();

    this.timerId = null;
    this.toastTimer = null;
    this.editingClientId = null;
    this.notebookClientId = null;
    this.profileClientId = null;
    this.seoPickerQuery = "";
    this.seoFilter = "all";
    this.highlightDate = null;
    this.isSaving = false;
    this.agendaFilter = "all";
    this.seoHost = localStorage.getItem(Store.KEYS.seoHost) || "";
    this.motorFor = "";
    this.motorLoadedFor = "";
    this.motorPlan = null;
    this.motorCosts = null;
    this.motorBusy = false;
    this.motorConfigured = null;
    this.motorUrlTouched = false;
    this.motorSeq = 0;
    this.motorCitySeq = 0;
    this.motorCityTimer = null;
    this.motorLocationCode = 0;
    this.motorLocationName = "";
    this.radioOpen = false;
    this.promptOpen = false;
    this.findingCat = "all";
    this.findingState = "pending";
    this.hostCityTimer = null;
    this.hostCitySeq = 0;
    this.serpCityTimer = null;
    this.serpCitySeq = 0;
    this.serpMonitorBusy = false;
    this.inspectSerpIdx = 0;
    this.motorTaskSig = "";
    this.motorTableSig = "";
    this.motorUrlSig = "";
    this.seoPeriod = localStorage.getItem(Store.KEYS.seoPeriod) || "28d";
    this.seoProperties = [];
    this.seoConnection = null;
    /** Hosts con fetch SEO en vuelo (permite cambiar de chip sin bloquear). */
    this.seoLoadingHosts = new Set();
    this.warming = false;
    this.indexing = false;
    /** Keywords por host: solo en memoria, el server ya cachea 6h y el payload es grande. */
    this.kwData = new Map();
    this.kwTab = "striking";
    this.kwLoading = new Set();
    this.kwAnalyzing = false;
    this.gaCatalog = null;
    this.growthItems = [];
    /** Estado auditoría Cursor por host (status API). */
    this.auditData = new Map();
    /** GBP / Places por host. */
    this.gbpData = new Map();
    this.gbpBusy = false;
    this.auditBusy = false;
    this.auditAutoLoop = false;
    this.auditFocus = localStorage.getItem("monoStudio.auditFocus") || "integral";
    /** Radiografía 7d por host (caché API). */
    this.radiografiaData = new Map();
    this.radiografiaBusy = false;
    this.reportBusy = false;
    this.geminiConfigured = null;

    this.isLite = AppController.isLiteDevice();
    const storedModule = localStorage.getItem(Store.KEYS.module) || "seo";
    this.module = storedModule === "today" ? "seo" : storedModule;
    this.clientQuery = "";
    this.view = this.isLite ? "list" : localStorage.getItem(Store.KEYS.view) || "orbit";
    this.expanded = !this.isLite && localStorage.getItem(Store.KEYS.expanded) === "1";
    this.chartDays = this.isLite ? 14 : CHART_WINDOW_DAYS;
    document.documentElement.classList.toggle("is-lite", this.isLite);

    this.dom = AppController.#collectDom();
  }

  static MODALS = ["clientModal", "requestModal", "notebookModal"];

  static #collectDom() {
    const ids = [
      "panelClients", "panelSeo", "panelRankRent",
      "btnModuleClients", "btnModuleSeo", "btnModuleRankRent",
      "rrSort", "btnRrNew", "rrKpis", "rrKpiMrr", "rrKpiMrrMeta", "rrKpiReady", "rrKpiReadyMeta",
      "rrKpiDue", "rrKpiDueMeta", "rrKpiUpcoming", "rrKpiUpcomingMeta",
      "rrFilters", "rrSearch", "rrBoard", "rrEmpty", "rrEmptyText", "rrCount",
      "rrDrawer", "rrDrawerBackdrop", "rrDrawerCode", "rrDrawerTitle", "rrDrawerMeta",
      "btnRrDrawerSeo", "btnRrDrawerClose", "rrDrawerQuick",
      "btnRrQuickFlow", "btnRrQuickReview", "btnRrQuickGmb", "btnRrQuickPrio",
      "rrTasksSection", "rrTaskCount", "rrTaskList", "rrTaskEmpty", "rrTaskForm", "rrTaskInput",
      "rrContactsSection", "rrContactCount", "rrContactList", "rrContactEmpty", "rrContactForm",
      "rrContactName", "rrContactPhone", "rrContactRole", "rrContactNote",
      "rrForm", "rrIdField", "rrTitle", "rrSiteUrl", "rrGscHosts", "rrNiche", "rrCity",
      "rrStage", "rrPriority", "rrMonthlyCLP", "rrBillingDay", "rrGmbStatus", "rrCycleDays",
      "rrLastReviewedAt", "rrTrialEndsAt", "rrGmbUrl", "rrFlowOk", "rrNotes", "btnRrSave", "btnRrDelete",
      "clientSearch",
      "seoSticky", "seoStickyName", "seoStickyHost",
      "connectionsGrid", "gaPanel", "gaBadge", "gaMeta", "gaBody", "gaConnectWrap", "gaQuickSelect", "btnGaQuickSave", "gaQuickHint",
      "autoHealthBar", "sitemapHealthBadge", "sitemapHealthText", "btnSitemapEdit", "serpLocationText", "btnSerpCityEdit",
      "reportMenu", "auditFocusToggle", "sprintFold", "sprintFoldSummary", "techDrawer",
      "seoSitewide", "pageBoard",
      "cursorAuditScore", "btnAuditNext",
      "statBilling", "statBillingValue", "statBillingMeta",
      "statMrr", "statMrrValue", "statMrrMeta",
      "statAlerts", "statAlertsValue", "statAlertsMeta",
      "agendaList", "agendaEmpty", "agendaCount", "agendaFilters",
      "agendaDone", "agendaDoneList",
      "swarmGrid", "swarmEmpty", "orbitView", "orbitWeb", "orbitNodes", "orbitCoreValue",
      "cashChartWrap", "chartBars", "chartAxis", "chartPeriodTotal", "chartRangeLabel",
      "btnViewOrbit", "btnViewList", "btnOrbitExpand",
      "unlinkedPanel", "unlinkedList", "unlinkedCount", "ignoredHostsBar", "ignoredHostsCount", "btnRestoreIgnored",
      "requestList", "requestsEmpty",
      "seoSiteHero", "seoHeroStars", "seoHeroKicker", "seoHeroTitle", "seoHeroAdvice", "seoDeepDive",
      "seoPickerSearchWrap", "seoPickerSearch", "seoFilter", "seoClients", "seoNotice", "seoCritical", "seoKpis", "seoSpark", "seoInventory",
      "seoRadar", "seoRadarList", "seoRadarMeta",
      "gbpPanel", "gbpMeta", "gbpActions", "gbpBody", "gbpSearchWrap", "gbpSearchInput", "btnGbpSearch", "gbpResults",
      "seoSignals", "seoSignalsEmpty", "seoPagesDrawer", "seoPagesCount",
      "seoTableBody", "seoDiagDrawer", "seoDiag", "seoRange", "seoBrief", "seoBriefBody",
      "seoPeriodToggle",
      "kwPanel", "kwMeta", "kwStats", "kwAi", "kwTabs", "kwHint", "kwHead", "kwBody", "kwEmpty", "btnKwAi",
      "seoClicks", "seoImpressions", "seoCtr", "seoPosition",
      "seoClicksDelta", "seoImpressionsDelta", "seoCtrDelta", "seoPositionDelta",
      "btnGscRefresh", "btnSeoIndex", "btnClientReport", "btnStudioReport", "btnSeoPrint", "btnReportPdf", "btnReportFresh", "btnSeoBriefClose",
      "gscConfigForm", "gscSitemapUrl", "gscPages", "gscGa4Property", "ga4Properties", "ga4Hint",
      "gscSeoKeyword", "gscLocationQuery", "gscLocationCode", "gscLocationName", "gscLocationList",
      "serpMonitorForm", "serpMonitorKeyword", "serpMonitorLocation", "serpMonitorLocationCode", "serpMonitorLocationList", "btnSerpMonitorSave", "serpMonitorPresets",
      "badgePlan", "badgeSerp", "badgeGeo", "badgeSprint", "btnPromptToggle", "cursorFiles",
      "btnSinglePageToggle", "singlePageToggleLabel", "hudApiCount",
      "radiografiaToggle", "radiografiaLamp", "radiografiaLive",
      "seoEvidence", "serpBoard", "decantList", "findingFilters", "findingCatalog", "pageCards",
      "geoStatus", "repoStatus",
      "growthPanel", "growthMeta", "growthList",
      "cursorAuditPanel", "cursorAuditMeta", "cursorAuditProgress", "cursorAuditBar",
      "cursorAuditStatus", "cursorAuditCoverage", "cursorAuditCounts", "cursorAuditResult", "cursorAuditSummary", "cursorAuditChanges",
      "cursorAuditPrompt", "btnAuditBatch", "btnAuditGenerate", "btnAuditCopy", "btnAuditVerify",
      "radiografiaPanel", "radiografiaMeta", "radiografiaBody", "radiografiaTableWrap", "radiografiaChips",
      "radiografiaMarkdown", "radiografiaEmpty", "btnRadiografiaGenerate", "btnRadiografiaCopy",
      "motorPanel", "motorMeta", "motorCost", "motorForm", "motorUrl", "motorKeyword", "motorCity", "motorCityList",
      "btnMotorRun", "btnMotorForce", "motorNotice", "motorKpis", "motorPos", "motorPosMeta",
      "motorLeads", "motorLeadsMeta", "motorScore", "motorScoreMeta", "motorTableWrap", "motorTableBody", "motorTasks",
      "briefTitle", "reportFrame",
      "clientModal", "requestModal", "taskModal", "notebookModal",
      "clientForm", "clientModalTitle", "clientSubmitBtn", "btnDeleteClient", "clientIdField",
      "clientName", "clientValue", "clientValueLabel", "clientValueHint",
      "clientBillingDate", "clientPhone", "clientSiteUrl", "clientGithubRepo", "clientDev",
      "planAnual", "planMensual", "contactActions", "linkWhatsApp", "linkCall",
      "requestForm", "requestClientSelect",
      "taskForm", "taskTitle", "taskClientSelect", "taskDueDate", "taskArea",
      "dumpModal", "dumpForm", "dumpText", "btnDumpMic", "btnDumpPlan", "dumpPreview", "dumpSummary",
      "dumpQuestion", "dumpList", "btnDumpBack", "btnDumpSave", "areaOptions",
      "reviewModal", "reviewBody", "btnReviewDone", "reviewBanner", "reviewBannerText",
      "exportModal", "exportText", "agendaDismissed", "agendaDismissedCount",
      "notebookTitle", "notebookSite", "notebookList", "notebookWatches", "notebookEmpty", "notebookForm", "notebookBody",
      "clientDrawer", "clientDrawerBackdrop", "clientDrawerTitle", "clientDrawerMeta", "clientDrawerBody",
      "btnClientDrawerClose", "btnClientDrawerEdit", "btnClientDrawerSeo", "btnClientDrawerRr", "btnClientDrawerPaid",
      "btnRrImport", "rrImport", "rrImportList", "btnRrImportConfirm", "btnRrImportClose",
      "clientDrawerContact", "clientDrawerWa", "clientDrawerCall",
      "clientDrawerBilling", "clientDrawerSeo", "clientDrawerSpark", "clientDrawerWork",
      "clientDrawerWatches", "clientDrawerNotes", "clientDrawerEmpty", "clientDrawerNoteForm", "clientDrawerNoteBody",
      "nodeTooltip", "toast",
    ];
    const dom = {};
    ids.forEach((id) => {
      dom[id] = document.getElementById(id);
    });
    dom.tooltip = dom.nodeTooltip;
    return dom;
  }

  async init() {
    AppController.MODALS.forEach((id) => this.closeModal(id));
    this.initDictation();
    this.dom.btnViewOrbit.classList.toggle("is-active", this.view === "orbit");
    this.dom.btnViewList.classList.toggle("is-active", this.view === "list");
    this.applyExpanded();
    this.bindEvents();
    this.setModule(this.module, { persist: false, silent: true });

    if (this.clients.some((c) => !c.nextBillingDate)) await this.persistState();

    this.renderAll();
    this.timerId = setInterval(() => this.renderAgenda(), this.isLite ? TIMER_TICK_LITE_MS : TIMER_TICK_MS);
    this.warmSeo();
  }

  applyRemoteStore(store) {
    if (!store || !Array.isArray(store.clients)) return;
    this.clients = store.clients.map(BillingModule.migrateClient);
    this.requests = Array.isArray(store.requests) ? store.requests : this.requests;
    this.tasks = Array.isArray(store.tasks) ? store.tasks : this.tasks;
    this.dismissed = Array.isArray(store.dismissed) ? store.dismissed : this.dismissed;
    this.ignoredHosts = Array.isArray(store.ignoredHosts) ? store.ignoredHosts : this.ignoredHosts;
    if (Array.isArray(store.rankRent)) {
      this.rankRent = store.rankRent.map(RankRentModule.migrate);
    }
    Store.cache = {
      clients: this.clients,
      requests: this.requests,
      tasks: this.tasks,
      dismissed: this.dismissed,
      ignoredHosts: this.ignoredHosts,
      rankRent: this.rankRent,
    };
    this.renderAll();
    if (this.profileClientId && this.dom.clientDrawer && !this.dom.clientDrawer.hidden) {
      this.renderClientProfile();
    } else if (this.notebookClientId && this.dom.notebookModal && !this.dom.notebookModal.hidden) {
      this.renderNotebook();
    }
    if (this.editingRrId && this.dom.rrDrawer && !this.dom.rrDrawer.hidden) {
      this.renderRrDrawer();
    }
  }

  async persistState() {
    if (this.isSaving) return;
    this.isSaving = true;
    try {
      await Store.save(this.clients, this.requests, this.tasks, this.dismissed, this.ignoredHosts, this.rankRent);
    } catch (err) {
      this.showToast(err.message || "Error al guardar");
      throw err;
    } finally {
      this.isSaving = false;
    }
  }

  /* ---------- Eventos ---------- */
  bindEvents() {
    this.dom.btnModuleClients.addEventListener("click", () => this.setModule("clients"));
    this.dom.btnModuleSeo.addEventListener("click", () => this.setModule("seo"));
    this.dom.btnModuleRankRent?.addEventListener("click", () => this.setModule("rankrent"));
    this.dom.statBilling.addEventListener("click", () => this.setModule("clients"));
    this.dom.statMrr.addEventListener("click", () => this.setModule("clients"));
    this.dom.statAlerts.addEventListener("click", () => this.setModule("seo"));

    this.bindRankRentEvents();

    document.getElementById("btnOpenClientModal").addEventListener("click", () => this.openCreateClient());
    document.getElementById("btnOpenRequestModal").addEventListener("click", () => this.openRequestModal());

    document.querySelectorAll("[data-close]").forEach((btn) =>
      btn.addEventListener("click", () => this.closeModal(btn.dataset.close))
    );
    AppController.MODALS.forEach((id) => {
      const backdrop = this.dom[id];
      if (!backdrop) return;
      backdrop.addEventListener("pointerdown", (e) => {
        this.backdropPress = e.target === backdrop;
      });
      backdrop.addEventListener("click", (e) => {
        // El dump puede tener mucho texto dictado: solo se cierra si el click empezó y terminó fuera.
        if (e.target === backdrop && this.backdropPress) this.closeModal(id);
      });
    });
    document.addEventListener("keydown", (e) => {
      if (e.key !== "Escape") return;
      if (this.apiInspectorOpen) {
        this.closeApiInspector();
        return;
      }
      this.closeSeoReport();
      this.closeClientProfile();
      this.closeRrDrawer();
      AppController.MODALS.forEach((id) => this.closeModal(id));
    });

    this.dom.clientForm.addEventListener("submit", (e) => this.handleClientSubmit(e));
    this.dom.clientForm.addEventListener("change", (e) => {
      if (e.target.name === "planType") this.updateValueFieldHint();
    });
    this.dom.btnDeleteClient.addEventListener("click", () => this.deleteClient(this.editingClientId));
    this.dom.clientPhone.addEventListener("input", () => this.refreshContactLinks());
    this.dom.requestForm.addEventListener("submit", (e) => this.handleAddRequest(e));
    this.dom.notebookForm.addEventListener("submit", (e) => this.handleAddNote(e));
    this.dom.clientSearch?.addEventListener("input", () => {
      this.clientQuery = this.dom.clientSearch.value.trim().toLowerCase();
      this.renderSwarm();
    });
    this.dom.notebookList.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-delete-note]");
      if (btn) this.deleteNote(btn.dataset.deleteNote);
    });
    if (this.dom.notebookWatches) {
      this.dom.notebookWatches.addEventListener("click", (e) => {
        const btn = e.target.closest("[data-watch-done]");
        if (!btn || !this.notebookClientId) return;
        this.completeWatch(this.notebookClientId, btn.dataset.watchDone);
      });
    }

    if (this.dom.unlinkedList) {
      this.dom.unlinkedList.addEventListener("click", (e) => this.handleUnlinkedClick(e));
      this.dom.unlinkedList.addEventListener("change", (e) => this.handleUnlinkedChange(e));
    }
    this.dom.btnRestoreIgnored?.addEventListener("click", () => this.restoreIgnoredHosts());

    if (this.dom.clientDrawer) {
      this.dom.btnClientDrawerClose?.addEventListener("click", () => this.closeClientProfile());
      this.dom.clientDrawerBackdrop?.addEventListener("click", () => this.closeClientProfile());
      this.dom.btnClientDrawerEdit?.addEventListener("click", () => {
        if (this.profileClientId) this.openEditClient(this.profileClientId);
      });
      this.dom.btnClientDrawerSeo?.addEventListener("click", () => {
        const client = this.clients.find((c) => c.id === this.profileClientId);
        const host = GscModule.hostOf(client?.siteUrl);
        this.closeClientProfile();
        if (host) this.selectSeoHost(host);
        this.setModule("seo");
      });
      this.dom.btnClientDrawerRr?.addEventListener("click", () => this.toggleClientRankRent(this.profileClientId));
      this.dom.btnClientDrawerPaid?.addEventListener("click", () => {
        if (this.profileClientId) this.markClientPaid(this.profileClientId);
      });
      this.dom.clientDrawerNoteForm?.addEventListener("submit", (e) => this.handleProfileNote(e));
      this.dom.clientDrawerNotes?.addEventListener("click", (e) => {
        const btn = e.target.closest("[data-delete-note]");
        if (btn) this.deleteNote(btn.dataset.deleteNote);
      });
      this.dom.clientDrawerWatches?.addEventListener("click", (e) => {
        const btn = e.target.closest("[data-watch-done]");
        if (!btn || !this.profileClientId) return;
        this.completeWatch(this.profileClientId, btn.dataset.watchDone);
      });
      this.dom.clientDrawerWork?.addEventListener("click", (e) => this.handleAgendaClick(e));
    }

    this.dom.seoPickerSearch?.addEventListener("input", () => {
      this.seoPickerQuery = this.dom.seoPickerSearch.value.trim().toLowerCase();
      this.renderSeoPicker(this.seoHosts());
    });
    this.dom.seoRadarList?.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-radar-host]");
      if (btn) this.selectSeoHost(btn.dataset.radarHost);
    });
    this.dom.seoClients.addEventListener("click", (e) => {
      const createBtn = e.target.closest("[data-create-host]");
      if (createBtn) {
        e.stopPropagation();
        this.openCreateClient({ siteUrl: `https://${createBtn.dataset.createHost}` });
        return;
      }
      const chip = e.target.closest("[data-host]");
      if (chip) this.selectSeoHost(chip.dataset.host);
    });
    (this.dom.pageBoard || this.dom.seoSignals).addEventListener("click", (e) => this.handleAgendaClick(e));
    this.dom.seoTableBody.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-index-url]");
      if (btn) this.requestIndex(this.seoHost, btn.dataset.indexUrl);
    });
    this.dom.btnGscRefresh.addEventListener("click", () => this.loadSeoHost(this.seoHost, true));
    this.dom.motorForm?.addEventListener("submit", (e) => {
      e.preventDefault();
      this.runMotor(false);
    });
    this.dom.btnMotorForce?.addEventListener("click", () => this.runMotor(true));
    this.dom.motorUrl?.addEventListener("change", () => { this.motorUrlTouched = true; });
    this.dom.motorCity?.addEventListener("input", () => {
      if (this.dom.motorCity.value.trim() !== this.motorLocationName) this.motorLocationCode = 0;
      this.queueCitySearch();
    });
    this.dom.motorCity?.addEventListener("keydown", (e) => {
      if (e.key === "Escape") {
        this.dom.motorCityList.hidden = true;
        this.dom.motorCity.setAttribute("aria-expanded", "false");
      }
    });
    this.dom.motorTasks?.addEventListener("change", (e) => {
      const box = e.target.closest("[data-task-id]");
      if (!box) return;
      this.motorSetTask(box.dataset.taskId, box.checked);
    });
    this.dom.btnSeoIndex.addEventListener("click", () => this.requestIndex(this.seoHost));
    this.dom.btnClientReport.addEventListener("click", () => {
      if (this.dom.reportMenu) this.dom.reportMenu.open = false;
      this.openClientReport({ variant: "client" });
    });
    this.dom.btnStudioReport?.addEventListener("click", () => {
      if (this.dom.reportMenu) this.dom.reportMenu.open = false;
      this.openClientReport({ variant: "studio" });
    });
    this.dom.btnReportFresh?.addEventListener("click", () => this.openClientReport({ fresh: true, variant: this.reportVariant }));
    this.dom.btnReportPdf.addEventListener("click", () => {
      if (this.dom.reportMenu) this.dom.reportMenu.open = false;
      this.downloadClientReport();
    });
    document.addEventListener("click", (e) => {
      if (this.dom.reportMenu?.open && !this.dom.reportMenu.contains(e.target)) {
        this.dom.reportMenu.open = false;
      }
    });
    this.dom.btnGaQuickSave?.addEventListener("click", () => this.saveQuickGa4());
    this.dom.btnSitemapEdit?.addEventListener("click", () => {
      if (this.dom.techDrawer) this.dom.techDrawer.open = true;
      if (this.dom.seoDiagDrawer) this.dom.seoDiagDrawer.open = true;
      this.dom.gscSitemapUrl?.focus();
      this.dom.gscSitemapUrl?.scrollIntoView({ behavior: "smooth", block: "center" });
    });
    this.dom.btnSerpCityEdit?.addEventListener("click", () => {
      if (this.dom.techDrawer) this.dom.techDrawer.open = true;
      if (this.dom.seoDiagDrawer) this.dom.seoDiagDrawer.open = true;
      this.dom.gscLocationQuery?.focus();
      this.dom.gscLocationQuery?.scrollIntoView({ behavior: "smooth", block: "center" });
    });
    this.dom.auditFocusToggle?.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-audit-focus]");
      if (!btn || this.auditBusy) return;
      const next = btn.dataset.auditFocus;
      if (!["integral", "seo", "cro"].includes(next) || next === this.auditFocus) return;
      this.auditFocus = next;
      localStorage.setItem("monoStudio.auditFocus", next);
      this.syncAuditFocusButtons();
      this.refreshAuditStatus();
    });
    this.dom.growthList.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-growth-task]");
      if (btn) this.taskFromGrowth(Number(btn.dataset.growthTask));
    });
    this.dom.btnSeoPrint.addEventListener("click", () => this.printSeoReport());
    this.dom.btnSeoBriefClose.addEventListener("click", () => this.closeSeoReport());
    this.dom.seoPeriodToggle.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-period]");
      if (!btn || btn.disabled) return;
      this.seoPeriod = btn.dataset.period;
      localStorage.setItem(Store.KEYS.seoPeriod, this.seoPeriod);
      this.renderSeo();
    });
    this.dom.gscConfigForm.addEventListener("submit", (e) => this.handleGscConfig(e));
    this.dom.kwTabs.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-kw-tab]");
      if (!btn) return;
      this.kwTab = btn.dataset.kwTab;
      this.renderKeywords();
    });
    // Las keywords ya no tienen botón IA propio: las lee el Prompt de Oro en una sola corrida.
    this.dom.btnAuditNext?.addEventListener("click", () => this.generateCursorAudit());
    this.dom.seoFilter?.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-seo-filter]");
      if (!btn) return;
      this.seoFilter = btn.dataset.seoFilter;
      this.renderSeoPicker(this.seoHosts());
    });
    this.dom.btnAuditBatch.addEventListener("click", () => this.runAuditBatch({ autoContinue: true }));
    this.dom.btnAuditGenerate.addEventListener("click", () => this.generateCursorAudit());
    this.dom.btnAuditCopy.addEventListener("click", () => this.copyCursorPrompt());
    this.dom.btnSinglePageToggle?.addEventListener("click", () => this.toggleSinglePageMode());
    this.dom.btnAuditVerify?.addEventListener("click", () => this.verifyAppliedImprovements());
    this.dom.cursorAuditChanges?.addEventListener("change", (e) => this.handleCambioCheck(e));
    this.dom.cursorAuditChanges?.addEventListener("click", (e) => this.handleCambioClick(e));
    document.getElementById("sourceBar")?.addEventListener("click", (e) => {
      const chip = e.target.closest("[data-source]");
      if (!chip) return;
      e.preventDefault();
      this.openApiInspector(chip.dataset.source);
    });
    document.getElementById("btnApiInspectorClose")?.addEventListener("click", () => this.closeApiInspector());
    document.getElementById("apiInspectorBackdrop")?.addEventListener("click", () => this.closeApiInspector());
    document.getElementById("radiografiaFold")?.addEventListener("toggle", () => {
      const fold = document.getElementById("radiografiaFold");
      this.radioOpen = Boolean(fold?.open);
      this.renderRadiografia();
    });
    this.dom.btnRadiografiaGenerate?.addEventListener("click", () => this.generateRadiografia());
    this.dom.btnRadiografiaCopy?.addEventListener("click", () => this.copyRadiografia());
    this.dom.radiografiaToggle?.addEventListener("click", () => {
      this.radioOpen = !this.radioOpen;
      this.renderRadiografia();
    });
    this.dom.btnPromptToggle?.addEventListener("click", () => this.togglePrompt());
    this.dom.seoEvidence?.addEventListener("click", (e) => {
      const tab = e.target.closest("[data-seo-tab]");
      if (tab) this.switchSeoTab(tab.dataset.seoTab);
    });
    this.dom.findingFilters?.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-finding-cat], [data-finding-state]");
      if (!btn) return;
      if (btn.dataset.findingCat) this.findingCat = btn.dataset.findingCat;
      if (btn.dataset.findingState) this.findingState = btn.dataset.findingState;
      this.renderFindingCatalog();
    });
    this.dom.gscLocationQuery?.addEventListener("input", () => {
      if (this.dom.gscLocationName) this.dom.gscLocationName.value = "";
      if (this.dom.gscLocationCode) this.dom.gscLocationCode.value = "";
      this.queueHostCity();
    });
    this.dom.gscLocationQuery?.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && this.dom.gscLocationList) {
        this.dom.gscLocationList.hidden = true;
        this.dom.gscLocationQuery?.setAttribute("aria-expanded", "false");
      }
    });
    this.dom.serpMonitorForm?.addEventListener("submit", (e) => this.handleSerpMonitorSubmit(e));
    this.dom.serpMonitorLocation?.addEventListener("input", () => {
      if (this.dom.serpMonitorLocationCode) this.dom.serpMonitorLocationCode.value = "";
      this.queueSerpMonitorCity();
    });
    this.dom.serpMonitorLocation?.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && this.dom.serpMonitorLocationList) {
        this.dom.serpMonitorLocationList.hidden = true;
        this.dom.serpMonitorLocation?.setAttribute("aria-expanded", "false");
      }
    });
    this.dom.serpMonitorPresets?.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-serp-loc]");
      if (!btn || !this.dom.serpMonitorLocation) return;
      this.dom.serpMonitorLocation.value = btn.dataset.serpLoc || "";
      if (this.dom.serpMonitorLocationCode) {
        this.dom.serpMonitorLocationCode.value = btn.dataset.serpCode || "";
      }
      if (this.dom.serpMonitorLocationList) this.dom.serpMonitorLocationList.hidden = true;
    });
    this.dom.btnGbpSearch?.addEventListener("click", () => this.searchGbp());
    this.dom.gbpSearchInput?.addEventListener("keydown", (e) => {
      if (e.key === "Enter") {
        e.preventDefault();
        this.searchGbp();
      }
    });
    this.dom.gbpPanel?.addEventListener("click", (e) => this.handleGbpClick(e));

    this.dom.btnViewOrbit.addEventListener("click", () => this.setView("orbit"));
    this.dom.btnViewList.addEventListener("click", () => this.setView("list"));
    this.dom.btnOrbitExpand.addEventListener("click", () => this.toggleExpanded());

    this.dom.orbitNodes.addEventListener("click", (e) => {
      const node = e.target.closest(".orbit-node");
      if (!node) return;
      this.hideTooltip();
      this.openClientProfile(node.dataset.id);
    });

    this.dom.swarmGrid.addEventListener("click", (e) => {
      const map = {
        "[data-mark-live]": (el) => this.markClientLive(el.dataset.markLive),
        "[data-mark-paid]": (el) => this.markClientPaid(el.dataset.markPaid),
        "[data-notebook]": (el) => this.openClientProfile(el.dataset.notebook),
        "[data-open-profile]": (el) => this.openClientProfile(el.dataset.openProfile),
        "[data-edit-client]": (el) => this.openEditClient(el.dataset.editClient),
        "[data-delete-client]": (el) => this.deleteClient(el.dataset.deleteClient),
      };
      for (const [selector, handler] of Object.entries(map)) {
        const el = e.target.closest(selector);
        if (el) {
          e.stopPropagation();
          handler(el);
          return;
        }
      }
      const row = e.target.closest(".timeline-row[data-id]");
      if (row) this.openClientProfile(row.dataset.id);
    });

    this.dom.requestList.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-complete]");
      if (btn) this.completeRequest(btn.dataset.complete);
    });

    if (!this.isLite) {
      this.dom.swarmGrid.addEventListener("mouseover", (e) => this.handleNodeHover(e));
      this.dom.swarmGrid.addEventListener("mousemove", (e) => this.moveTooltip(e));
      this.dom.swarmGrid.addEventListener("mouseout", (e) => {
        if (e.target.closest(".node, .timeline-row") && !e.relatedTarget?.closest?.("#swarmGrid")) {
          this.hideTooltip();
          this.setChartHighlight(null);
        }
      });
      this.dom.chartBars.addEventListener("mouseover", (e) => {
        const bar = e.target.closest(".chart-bar");
        if (bar) this.setChartHighlight(bar.dataset.date);
      });
      this.dom.chartBars.addEventListener("mouseleave", () => this.setChartHighlight(null));
      this.dom.orbitNodes.addEventListener("mouseover", (e) => this.handleNodeHover(e));
      this.dom.orbitNodes.addEventListener("mousemove", (e) => this.moveTooltip(e));
      this.dom.orbitView.addEventListener("mouseleave", () => {
        this.hideTooltip();
        this.setChartHighlight(null);
      });
    }
  }

  handleAgendaClick(e) {
    const btn = e.target.closest("[data-act]");
    if (!btn) return;
    const { act, value } = btn.dataset;

    switch (act) {
      case "paid":
        this.markClientPaid(value);
        break;
      case "activate":
        this.markClientLive(value);
        break;
      case "request-done":
        this.completeRequest(value);
        break;
      case "task-done":
        this.toggleTask(value);
        break;
      case "watch-done": {
        const pipe = value.indexOf("|");
        if (pipe === -1) break;
        this.completeWatch(value.slice(0, pipe), value.slice(pipe + 1));
        break;
      }
      case "task-delete":
        this.deleteTask(value);
        break;
      case "task-reschedule":
        this.rescheduleTask(value);
        break;
      case "task-someday":
        this.somedayTask(value);
        break;
      case "task-activate":
        this.activateTask(value);
        break;
      case "dismiss":
        this.dismissItem(value);
        break;
      case "signal-task":
        this.taskFromSignal(value);
        break;
      case "index-url": {
        const pipe = value.indexOf("|");
        if (pipe === -1) break;
        this.requestIndex(value.slice(0, pipe), value.slice(pipe + 1));
        break;
      }
      case "index-pending":
        this.requestIndex(value);
        break;
      case "open-seo":
        this.selectSeoHost(value);
        this.setModule("seo");
        break;
      case "link":
        window.open(value, "_blank", "noopener");
        break;
      default:
        break;
    }
  }

  /* ---------- Navegación ---------- */
  setModule(module, { persist = true, silent = false } = {}) {
    const valid = ["clients", "seo", "rankrent"];
    this.module = valid.includes(module) ? module : "seo";
    if (persist) localStorage.setItem(Store.KEYS.module, this.module);
    if (this.module !== "seo" && this.apiInspectorOpen) this.closeApiInspector();

    const map = {
      clients: [this.dom.btnModuleClients, this.dom.panelClients],
      seo: [this.dom.btnModuleSeo, this.dom.panelSeo],
      rankrent: [this.dom.btnModuleRankRent, this.dom.panelRankRent],
    };
    Object.entries(map).forEach(([key, [btn, panel]]) => {
      if (!btn || !panel) return;
      btn.classList.toggle("is-active", key === this.module);
      panel.hidden = key !== this.module;
    });

    if (this.module === "clients") this.renderSwarm();
    if (this.module === "seo" && !silent) this.renderSeo();
    if (this.module === "rankrent") {
      this.renderRankRent();
      this.warmRankRentGbp();
    }
  }

  setView(view) {
    this.view = view;
    localStorage.setItem(Store.KEYS.view, view);
    this.dom.btnViewOrbit.classList.toggle("is-active", view === "orbit");
    this.dom.btnViewList.classList.toggle("is-active", view === "list");
    this.renderSwarm();
  }

  applyExpanded() {
    this.dom.panelClients.classList.toggle("is-expanded", this.expanded);
    this.dom.btnOrbitExpand.setAttribute("aria-pressed", String(this.expanded));
    this.dom.btnOrbitExpand.textContent = this.expanded ? "⤡" : "⤢";
  }

  toggleExpanded() {
    this.expanded = !this.expanded;
    localStorage.setItem(Store.KEYS.expanded, this.expanded ? "1" : "0");
    if (this.expanded && this.view !== "orbit") this.setView("orbit");
    this.applyExpanded();
  }

  showToast(message, ms = 2800) {
    this.dom.toast.textContent = message;
    this.dom.toast.hidden = false;
    this.dom.toast.classList.remove("is-toast-in");
    void this.dom.toast.offsetWidth;
    this.dom.toast.classList.add("is-toast-in");
    clearTimeout(this.toastTimer);
    this.toastTimer = setTimeout(() => {
      this.dom.toast.hidden = true;
      this.dom.toast.classList.remove("is-toast-in");
    }, ms);
  }

  prefersReducedMotion() {
    return Boolean(window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches);
  }

  // Count-up numérico con cancelación segura para evitar jitter al cambiar de cliente/rango.
  animateValue(el, target, formatter, duration = 340) {
    if (!el) return;
    const to = Number(target);
    if (!Number.isFinite(to)) {
      el.textContent = formatter(target);
      delete el.dataset.animVal;
      return;
    }
    const prevRaw = el.dataset.animVal;
    const from = prevRaw !== undefined && Number.isFinite(Number(prevRaw)) ? Number(prevRaw) : null;
    if (el._animRaf) {
      cancelAnimationFrame(el._animRaf);
      el._animRaf = 0;
    }
    el.dataset.animVal = String(to);
    if (this.prefersReducedMotion() || from === null || Math.abs(to - from) < 0.0001) {
      el.textContent = formatter(to);
      return;
    }
    const start = performance.now();
    const step = (now) => {
      const t = Math.min(1, (now - start) / duration);
      const eased = 1 - Math.pow(1 - t, 3);
      const val = from + (to - from) * eased;
      el.textContent = formatter(t >= 1 ? to : val);
      if (t < 1) {
        el._animRaf = requestAnimationFrame(step);
      } else {
        el._animRaf = 0;
      }
    };
    el._animRaf = requestAnimationFrame(step);
  }

  openDrawer(drawer, backdrop) {
    if (!drawer) return;
    if (drawer._closeTimer) {
      clearTimeout(drawer._closeTimer);
      drawer._closeTimer = 0;
    }
    if (backdrop) {
      backdrop.hidden = false;
      backdrop.classList.remove("is-open");
    }
    drawer.hidden = false;
    drawer.setAttribute("aria-hidden", "false");
    drawer.classList.remove("is-open");
    void drawer.offsetWidth;
    drawer.classList.add("is-open");
    if (backdrop) backdrop.classList.add("is-open");
  }

  closeDrawer(drawer, backdrop) {
    if (!drawer) return;
    if (drawer._closeTimer) {
      clearTimeout(drawer._closeTimer);
      drawer._closeTimer = 0;
    }
    drawer.classList.remove("is-open");
    drawer.setAttribute("aria-hidden", "true");
    if (backdrop) backdrop.classList.remove("is-open");
    if (this.prefersReducedMotion() || drawer.hidden) {
      drawer.hidden = true;
      if (backdrop) backdrop.hidden = true;
      return;
    }
    drawer._closeTimer = setTimeout(() => {
      drawer.hidden = true;
      if (backdrop) backdrop.hidden = true;
      drawer._closeTimer = 0;
    }, 230);
  }

  setBriefMode(mode) {
    const client = mode === "client";
    if (this.dom.btnReportFresh) this.dom.btnReportFresh.hidden = !client;
    this.dom.btnSeoPrint.hidden = client;
    this.dom.reportFrame.hidden = !client;
    this.dom.seoBriefBody.hidden = client;
    this.dom.briefTitle.textContent = !client
      ? "Informe SEO"
      : this.reportVariant === "studio"
        ? "Informe ERs"
        : "Informe cliente";
    if (this.dom.btnReportFresh) {
      this.dom.btnReportFresh.textContent = this.reportVariant === "studio" ? "Regenerar redacción" : "Regenerar";
    }
  }

  reportLang() {
    const data = this.seoHost ? SeoStore.get(this.seoHost) : null;
    const lang = String(data?.reportLang || "es").toLowerCase();
    return ["es", "en", "pt"].includes(lang) ? lang : "es";
  }

  openMarkdownBrief(markdown, title = "Informe") {
    this.setBriefMode("ops");
    const esc = (s) =>
      String(s ?? "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;");
    const html = markdown
      .split("\n")
      .map((line) => {
        if (line.startsWith("# ")) return `<h1>${esc(line.slice(2))}</h1>`;
        if (line.startsWith("## ")) return `<h2>${esc(line.slice(3))}</h2>`;
        if (line.startsWith("- ")) return `<li>${esc(line.slice(2))}</li>`;
        if (line.trim() === "") return "";
        return `<p>${esc(line)}</p>`;
      })
      .join("\n");
    this.dom.seoBriefBody.innerHTML = `
      <header class="brief__head">
        <div>
          <p class="brief__brand">Mono Studio · Copiloto</p>
          <h1>${esc(title)}</h1>
        </div>
      </header>
      <section class="brief__section brief__section--md">${html}</section>
    `;
    this.dom.seoBrief.hidden = false;
    this.dom.seoBrief.setAttribute("aria-hidden", "false");
    this.dom.seoBrief.scrollTop = 0;
  }

  static checkInLabel(status) {
    return { ok: "OK", follow_up: "Seguimiento", blocked: "Bloqueado" }[status] || status;
  }

  openModal(id) {
    this.dom[id].hidden = false;
    this.dom[id].querySelector("input, select, textarea")?.focus();
  }

  closeModal(id) {
    const el = this.dom[id];
    if (!el) return;
    el.hidden = true;
  }

  /* ---------- Render raíz ---------- */
  renderAll() {
    this.renderStats();
    this.renderAgenda();
    this.renderChart();
    this.renderUnlinked();
    this.renderSwarm();
    this.renderRequests();
    this.renderRankRent();
    this.renderRrGscDatalist();
    if (this.profileClientId && this.dom.clientDrawer && !this.dom.clientDrawer.hidden) {
      this.renderClientProfile();
    }
  }

  renderStats() {
    const active = this.activeClients();
    const metrics = FinanceModule.computeMetrics(this.clients);

    const dueSoon = active.filter((c) => BillingModule.daysUntil(c.nextBillingDate) <= 7);
    const dueTotal = dueSoon.reduce((sum, c) => sum + (Number(c.valueCLP) || 0), 0);
    const overdue = dueSoon.filter((c) => BillingModule.daysUntil(c.nextBillingDate) < 0).length;

    this.animateValue(this.dom.statBillingValue, dueTotal, (v) => FinanceModule.formatCLP(Math.round(v)));
    this.dom.statBillingMeta.textContent = dueSoon.length
      ? `${dueSoon.length} en 7 días${overdue ? ` · ${overdue} vencido${overdue === 1 ? "" : "s"}` : ""}`
      : "Nada por cobrar";
    this.dom.statBilling.classList.toggle("is-alert", overdue > 0);

    this.animateValue(this.dom.statMrrValue, metrics.mrr, (v) => FinanceModule.formatCLP(Math.round(v)));
    this.dom.statMrrMeta.textContent = `${metrics.activeCount} activo${metrics.activeCount === 1 ? "" : "s"}${metrics.devCount ? ` · ${metrics.devCount} en dev` : ""}`;

    const hosts = this.seoHosts();
    const scanned = hosts.filter((h) => SeoStore.get(h.host));
    const critical = scanned.reduce(
      (sum, h) => sum + this.visibleSignals(h.host).filter((s) => s.severity >= 3).length,
      0
    );
    if (scanned.length) {
      this.animateValue(this.dom.statAlertsValue, critical, (v) => String(Math.round(v)));
    } else {
      delete this.dom.statAlertsValue.dataset.animVal;
      this.dom.statAlertsValue.textContent = "—";
    }
    this.dom.statAlertsMeta.textContent = hosts.length
      ? `${scanned.length}/${hosts.length} sitios revisados`
      : "Agrega el sitio de un cliente";
    this.dom.statAlerts.classList.toggle("is-alert", critical > 0);
  }

  visibleSignals(host, signals = SeoStore.get(host)?.signals || []) {
    const hidden = new Set(this.dismissed.map((d) => d.id));
    return signals.filter((s) => !hidden.has(Agenda.seoKey(host, s.id)));
  }

  async dismissItem(id) {
    if (!id || this.dismissed.some((d) => d.id === id)) return;
    const prev = this.dismissed;
    this.dismissed = [...this.dismissed, { id, at: Date.now() }];
    try {
      await this.persistState();
      this.renderStats();
      this.renderAgenda();
      if (this.module === "seo") this.renderSeo();
      this.showToast("Descartada");
    } catch {
      this.dismissed = prev;
    }
  }

  async restoreDismissed() {
    const prev = this.dismissed;
    this.dismissed = [];
    try {
      await this.persistState();
      this.renderStats();
      this.renderAgenda();
      if (this.module === "seo") this.renderSeo();
      this.showToast(`${prev.length} restaurada${prev.length === 1 ? "" : "s"}`);
    } catch {
      this.dismissed = prev;
    }
  }

  agendaItems() {
    return Agenda.build({
      clients: this.clients,
      requests: this.requests,
      tasks: this.tasks,
      dismissed: this.dismissed,
    });
  }

  /* ---------- Hoy ---------- */
  renderAgenda() {
    if (!this.dom.agendaList) return;
    const items = this.agendaItems();
    this.dom.agendaDismissed.hidden = this.dismissed.length === 0;
    this.dom.agendaDismissedCount.textContent =
      `${this.dismissed.length} alerta${this.dismissed.length === 1 ? "" : "s"} descartada${this.dismissed.length === 1 ? "" : "s"}`;
    this.renderAreaFilters();
    const filter = this.agendaFilter;
    const visible =
      filter === "all"
        ? items
        : filter.startsWith("area:")
          ? items.filter((i) => i.area === filter.slice(5))
          : items.filter((i) => i.group === filter);

    this.renderReviewBanner();
    this.dom.agendaCount.textContent = `${items.length} pendiente${items.length === 1 ? "" : "s"}`;
    this.dom.agendaEmpty.hidden = visible.length > 0;
    this.dom.agendaList.innerHTML = "";

    const fragment = document.createDocumentFragment();
    visible.forEach((item) => fragment.appendChild(this.#agendaItem(item)));
    this.dom.agendaList.appendChild(fragment);

    this.renderDoneToday();
  }

  #agendaItem(item) {
    const li = document.createElement("li");
    li.className = `agenda-item agenda-item--s${item.severity} agenda-item--${item.group}`;

    const head = document.createElement("div");
    head.className = "agenda-item__head";

    const tag = document.createElement("span");
    tag.className = "agenda-item__tag";
    tag.textContent = Agenda.GROUPS[item.group] || item.group;
    head.appendChild(tag);

    if (item.priority === 3) {
      const prio = document.createElement("span");
      prio.className = "agenda-item__tag agenda-item__tag--high";
      prio.textContent = PRIORITY_LABELS[3];
      head.appendChild(prio);
    }

    if (item.clientName) {
      const who = document.createElement("span");
      who.className = "agenda-item__client";
      who.textContent = item.clientName;
      head.appendChild(who);
    }

    const title = document.createElement("strong");
    title.className = "agenda-item__title";
    title.textContent = item.title;

    const detail = document.createElement("p");
    detail.className = "agenda-item__detail";
    detail.textContent = item.detail;

    let subList = null;
    if (item.subtasks?.length) {
      subList = document.createElement("ul");
      subList.className = "subtasks";
      item.subtasks.forEach((sub) => {
        const row = document.createElement("li");
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = `subtask${sub.done ? " is-done" : ""}`;
        btn.dataset.act = "task-done";
        btn.dataset.value = sub.id;
        btn.setAttribute("aria-pressed", String(sub.done));
        btn.textContent = sub.title;
        row.appendChild(btn);
        subList.appendChild(row);
      });
    }

    const actions = document.createElement("div");
    actions.className = "agenda-item__actions";
    (item.actions || []).forEach((action) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = `chip-btn${action.primary ? " chip-btn--primary" : ""}${action.subtle ? " chip-btn--subtle" : ""}`;
      btn.dataset.act = action.act;
      btn.dataset.value = action.value;
      btn.textContent = action.label;
      if (this.indexing && (action.act === "index-url" || action.act === "index-pending")) {
        btn.disabled = true;
      }
      actions.appendChild(btn);
    });

    li.append(head, title, detail, ...(subList ? [subList] : []), actions);
    return li;
  }

  renderAreaFilters() {
    const group = this.dom.agendaFilters;
    const areas = TaskModule.areas(this.tasks.filter((t) => TaskModule.isRoot(t) && t.status !== "someday"));
    const current = [...group.querySelectorAll(".filter--area")].map((b) => b.dataset.filter.slice(5));
    if (current.join("\u0000") === areas.join("\u0000")) return;

    group.querySelectorAll(".filter--area").forEach((b) => b.remove());
    areas.forEach((area) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "filter filter--area";
      btn.dataset.filter = `area:${area}`;
      btn.setAttribute("role", "tab");
      btn.textContent = area;
      group.appendChild(btn);
    });

    if (this.agendaFilter.startsWith("area:") && !areas.includes(this.agendaFilter.slice(5))) {
      this.agendaFilter = "all";
    }
    group.querySelectorAll(".filter").forEach((el) => {
      el.classList.toggle("is-active", el.dataset.filter === this.agendaFilter);
    });
  }

  renderDoneToday() {
    const today = BillingModule.toISODate(new Date());
    const done = this.tasks.filter(
      (t) => t.doneAt && TaskModule.isRoot(t) && BillingModule.toISODate(new Date(t.doneAt)) === today
    );
    this.dom.agendaDone.hidden = done.length === 0;
    this.dom.agendaDoneList.innerHTML = "";
    if (!done.length) return;

    const fragment = document.createDocumentFragment();
    done.forEach((task) => {
      const li = document.createElement("li");
      li.className = "agenda-item agenda-item--done";
      const title = document.createElement("strong");
      title.className = "agenda-item__title";
      title.textContent = task.title;
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "chip-btn chip-btn--subtle";
      btn.dataset.act = "task-done";
      btn.dataset.value = task.id;
      btn.textContent = "Reabrir";
      li.append(title, btn);
      fragment.appendChild(li);
    });
    this.dom.agendaDoneList.appendChild(fragment);
  }

  /* ---------- Tareas ---------- */
  openTaskModal(prefill = {}) {
    this.dom.taskForm.reset();
    this.populateSelect(this.dom.taskClientSelect, { includeEmpty: "Sin cliente" });
    this.fillAreaOptions();
    if (prefill.title) this.dom.taskTitle.value = prefill.title;
    if (prefill.clientId) this.dom.taskClientSelect.value = prefill.clientId;
    this.openModal("taskModal");
  }

  async handleAddTask(e) {
    e.preventDefault();
    const data = new FormData(this.dom.taskForm);
    const title = String(data.get("title") || "").trim();
    if (!title) return;

    const clientId = String(data.get("clientId") || "");
    await this.addTask({
      title,
      clientId,
      dueDate: String(data.get("dueDate") || ""),
      priority: Number(data.get("priority")) || 2,
      area: clientId ? "" : String(data.get("area") || "").trim().slice(0, 40),
      kind: "manual",
    });
    this.closeModal("taskModal");
  }

  async addTask(fields) {
    const task = TaskModule.create(fields);
    this.tasks.push(task);
    try {
      await this.persistState();
      this.renderAgenda();
      this.showToast("Tarea agregada");
    } catch {
      this.tasks.pop();
    }
  }

  async toggleTask(id) {
    const task = this.tasks.find((t) => t.id === id);
    if (!task) return;
    const prev = task.doneAt;
    task.doneAt = prev ? 0 : Date.now();
    try {
      await this.persistState();
      this.renderAgenda();
      this.renderReview();
    } catch {
      task.doneAt = prev;
    }
  }

  async deleteTask(id) {
    const prev = this.tasks;
    this.tasks = this.tasks.filter((t) => t.id !== id && t.parentId !== id);
    try {
      await this.persistState();
      this.renderAgenda();
      this.renderReview();
    } catch {
      this.tasks = prev;
    }
  }

  /** Cambios de fecha/estado: un solo camino con rollback para agenda y revisión. */
  async patchTask(id, patch, toast = "") {
    const task = this.tasks.find((t) => t.id === id);
    if (!task) return;
    const prev = { ...task };
    Object.assign(task, patch);
    try {
      await this.persistState();
      this.renderAgenda();
      this.renderReview();
      if (toast) this.showToast(toast);
    } catch {
      Object.assign(task, prev);
    }
  }

  rescheduleTask(id) {
    const date = TaskModule.rescheduleDate();
    this.patchTask(id, { dueDate: date, status: "open" }, `Para el ${BillingModule.formatLong(date)}`);
  }

  somedayTask(id) {
    this.patchTask(id, { status: "someday", dueDate: "" }, "Movida a Algún día");
  }

  activateTask(id) {
    this.patchTask(id, { status: "open", createdAt: Date.now() }, "De vuelta en Hoy");
  }

  /** Convierte una señal SEO en tarea, evitando duplicar la misma señal. */
  async taskFromSignal(value) {
    const [host, ...rest] = String(value).split("|");
    const signalId = rest.join("|");
    const cached = SeoStore.get(host);
    const signal = (cached?.signals || []).find((s) => s.id === signalId);
    if (!signal) return;

    if (this.tasks.some((t) => !t.doneAt && t.ref === signal.url && t.kind === signal.kind)) {
      this.showToast("Ya está en tu lista");
      return;
    }

    const client = this.clientForHost(host);
    await this.addTask({
      title: signal.title,
      clientId: client?.id || "",
      kind: signal.kind,
      ref: signal.url || "",
    });
  }

  /* ---------- Vaciar cabeza ---------- */
  openDump() {
    this.dumpPlan = null;
    this.dom.dumpForm.hidden = false;
    this.dom.dumpPreview.hidden = true;
    this.fillAreaOptions();
    this.openModal("dumpModal");
  }

  initDictation() {
    const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    this.SpeechRecognition = SR || null;
    if (this.dom.btnDumpMic) this.dom.btnDumpMic.hidden = !SR;
  }

  toggleDictation() {
    if (this.recognizer) {
      this.stopDictation();
      return;
    }
    const rec = new this.SpeechRecognition();
    rec.lang = "es-CL";
    rec.continuous = true;
    rec.interimResults = true;

    const field = this.dom.dumpText;
    const base = field.value.trim() ? `${field.value.trim()}\n` : "";
    let finalText = "";

    rec.onresult = (e) => {
      let interim = "";
      for (let i = e.resultIndex; i < e.results.length; i++) {
        const chunk = e.results[i][0].transcript;
        if (e.results[i].isFinal) finalText += `${chunk.trim()}. `;
        else interim += chunk;
      }
      field.value = base + finalText + interim;
      field.scrollTop = field.scrollHeight;
    };
    rec.onerror = (e) => {
      if (e.error === "not-allowed" || e.error === "service-not-allowed") {
        this.showToast("Permití el micrófono en el navegador para dictar");
      }
    };
    rec.onend = () => {
      this.recognizer = null;
      this.dom.btnDumpMic.setAttribute("aria-pressed", "false");
      this.dom.btnDumpMic.textContent = "Dictar";
    };

    rec.start();
    this.recognizer = rec;
    this.dom.btnDumpMic.setAttribute("aria-pressed", "true");
    this.dom.btnDumpMic.textContent = "Detener";
  }

  stopDictation() {
    this.recognizer?.stop();
  }

  fillAreaOptions() {
    const list = this.dom.areaOptions;
    list.innerHTML = "";
    new Set(["Personal", "Mono Studio", ...TaskModule.areas(this.tasks)]).forEach((area) => {
      const opt = document.createElement("option");
      opt.value = area;
      list.appendChild(opt);
    });
  }

  async handleDumpSubmit(e) {
    e.preventDefault();
    this.stopDictation();
    const text = this.dom.dumpText.value.trim();
    if (!text || this.dumpBusy) return;

    this.dumpBusy = true;
    const btn = this.dom.btnDumpPlan;
    btn.disabled = true;
    btn.textContent = "Organizando…";
    try {
      const res = await fetch("./api/plan.php", {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ text }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(data.error || `Error ${res.status}`);
      if (!data.tasks?.length) throw new Error("No encontré tareas en el texto");

      this.dumpPlan = data.tasks;
      this.dom.dumpSummary.textContent = data.summary || "";
      this.dom.dumpQuestion.hidden = !data.question;
      this.dom.dumpQuestion.textContent = data.question || "";
      this.renderDumpPlan();
      this.dom.dumpForm.hidden = true;
      this.dom.dumpPreview.hidden = false;
    } catch (err) {
      this.showToast(err.message || "No se pudo organizar");
    } finally {
      this.dumpBusy = false;
      btn.disabled = false;
      btn.textContent = "Organizar";
    }
  }

  renderDumpPlan() {
    const list = this.dom.dumpList;
    list.innerHTML = "";
    const plan = this.dumpPlan || [];
    const steps = plan.reduce((n, t) => n + t.subtasks.length, 0);
    this.dom.btnDumpSave.textContent = `Guardar ${plan.length} tarea${plan.length === 1 ? "" : "s"}${steps ? ` (${steps} paso${steps === 1 ? "" : "s"})` : ""}`;
    this.dom.btnDumpSave.disabled = plan.length === 0;

    const el = (tag, props = {}) => Object.assign(document.createElement(tag), props);
    const fragment = document.createDocumentFragment();

    plan.forEach((task, i) => {
      const li = el("li", { className: `plan-task plan-task--p${task.priority}` });
      li.dataset.i = String(i);

      const row = el("div", { className: "plan-task__row" });
      const title = el("input", { className: "plan-task__title", value: task.title, maxLength: 240 });
      title.dataset.field = "title";
      title.setAttribute("aria-label", "Tarea");
      const remove = el("button", { type: "button", className: "plan-task__remove", textContent: "✕" });
      remove.dataset.remove = "task";
      remove.setAttribute("aria-label", "Quitar tarea");
      row.append(title, remove);

      const meta = el("div", { className: "plan-task__meta" });

      const prio = el("select");
      prio.dataset.field = "priority";
      prio.setAttribute("aria-label", "Prioridad");
      [3, 2, 1].forEach((p) => {
        prio.appendChild(el("option", { value: String(p), textContent: PRIORITY_LABELS[p], selected: task.priority === p }));
      });

      const client = el("select");
      client.dataset.field = "clientId";
      client.setAttribute("aria-label", "Cliente");
      client.appendChild(el("option", { value: "", textContent: "Sin cliente" }));
      this.clients.forEach((c) => {
        client.appendChild(el("option", { value: c.id, textContent: c.name, selected: task.clientId === c.id }));
      });

      const area = el("input", { value: task.area, placeholder: "Área", maxLength: 40, hidden: !!task.clientId });
      area.dataset.field = "area";
      area.setAttribute("list", "areaOptions");
      area.setAttribute("aria-label", "Área");

      const due = el("input", { type: "date", value: task.dueDate, disabled: task.someday });
      due.dataset.field = "dueDate";
      due.setAttribute("aria-label", "Fecha");

      const somedayLabel = el("label", { className: "plan-task__check" });
      const someday = el("input", { type: "checkbox", checked: task.someday });
      someday.dataset.field = "someday";
      somedayLabel.append(someday, document.createTextNode(" Algún día"));

      meta.append(prio, client, area, due, somedayLabel);
      li.append(row, meta);

      if (task.notes) {
        li.appendChild(el("p", { className: "plan-task__notes", textContent: task.notes }));
      }

      if (task.subtasks.length) {
        const subs = el("ol", { className: "plan-task__subs" });
        task.subtasks.forEach((sub, j) => {
          const subLi = el("li");
          subLi.dataset.j = String(j);
          const subTitle = el("input", { value: sub.title, maxLength: 240 });
          subTitle.dataset.field = "title";
          subTitle.setAttribute("aria-label", "Paso");
          const subRemove = el("button", { type: "button", className: "plan-task__remove", textContent: "✕" });
          subRemove.dataset.remove = "sub";
          subRemove.setAttribute("aria-label", "Quitar paso");
          subLi.append(subTitle, subRemove);
          subs.appendChild(subLi);
        });
        li.appendChild(subs);
      }

      fragment.appendChild(li);
    });
    list.appendChild(fragment);
  }

  /** Los inputs del preview escriben directo en this.dumpPlan: no hay estado paralelo en el DOM. */
  handleDumpEdit(e) {
    const input = e.target.closest("[data-field]");
    const li = e.target.closest(".plan-task");
    if (!input || !li || !this.dumpPlan) return;
    const task = this.dumpPlan[Number(li.dataset.i)];
    if (!task) return;

    const subLi = input.closest("[data-j]");
    if (subLi) {
      task.subtasks[Number(subLi.dataset.j)].title = input.value;
      return;
    }

    const field = input.dataset.field;
    if (field === "someday") {
      task.someday = input.checked;
      if (task.someday) task.dueDate = "";
      const due = li.querySelector('[data-field="dueDate"]');
      due.disabled = task.someday;
      due.value = task.dueDate;
    } else if (field === "priority") {
      task.priority = Number(input.value) || 2;
      li.className = `plan-task plan-task--p${task.priority}`;
    } else if (field === "clientId") {
      task.clientId = input.value;
      li.querySelector('[data-field="area"]').hidden = !!task.clientId;
    } else {
      task[field] = input.value;
    }
  }

  handleDumpRemove(e) {
    const btn = e.target.closest("[data-remove]");
    const li = e.target.closest(".plan-task");
    if (!btn || !li || !this.dumpPlan) return;
    const i = Number(li.dataset.i);
    if (btn.dataset.remove === "sub") {
      this.dumpPlan[i].subtasks.splice(Number(btn.closest("[data-j]").dataset.j), 1);
    } else {
      this.dumpPlan.splice(i, 1);
    }
    this.renderDumpPlan();
  }

  async saveDumpPlan() {
    const plan = (this.dumpPlan || []).filter((t) => t.title.trim());
    if (!plan.length) return;

    const created = [];
    plan.forEach((t) => {
      const shared = {
        clientId: t.clientId || "",
        area: t.clientId ? "" : (t.area || "").trim().slice(0, 40),
        priority: t.priority,
        status: t.someday ? "someday" : "open",
      };
      const parent = TaskModule.create({
        ...shared,
        title: t.title.trim(),
        notes: t.notes || "",
        dueDate: t.someday ? "" : t.dueDate || "",
      });
      created.push(parent);
      t.subtasks
        .filter((s) => s.title.trim())
        .forEach((s) => {
          created.push(TaskModule.create({
            ...shared,
            title: s.title.trim(),
            parentId: parent.id,
            dueDate: t.someday ? "" : s.dueDate || "",
          }));
        });
    });

    const prev = this.tasks;
    this.tasks = [...this.tasks, ...created];
    try {
      await this.persistState();
      this.dom.dumpText.value = "";
      this.dumpPlan = null;
      this.closeModal("dumpModal");
      this.renderAgenda();
      this.showToast(`${plan.length} tarea${plan.length === 1 ? "" : "s"} en tu agenda`);
    } catch {
      this.tasks = prev;
    }
  }

  /* ---------- Plan para IA ---------- */
  buildDayPlan() {
    const items = this.agendaItems();
    const today = BillingModule.toISODate(new Date());
    const doneToday = this.tasks.filter(
      (t) => t.doneAt && TaskModule.isRoot(t) && BillingModule.toISODate(new Date(t.doneAt)) === today
    );

    const lines = [
      `Sos mi asistente de productividad. Te paso mi agenda de hoy, ${BillingModule.formatLong(today)}, ordenada por urgencia (primero lo más urgente).`,
      "",
      "Ayudame así:",
      "1. Armá un plan del día realista en bloques de tiempo, atacando primero lo urgente. Si no alcanza el día, decime qué mover.",
      "2. Dame el paso a paso concreto de la primera tarea.",
      "3. Si algo se puede delegar, automatizar o soltar, decímelo.",
      "4. Preguntame lo que te falte antes de asumir.",
      "",
      'Después vamos tarea por tarea: cuando te diga "listo", pasamos a la siguiente.',
    ];

    const sections = [
      [3, "Urgente (vencido o para hoy)"],
      [2, "Importante (hoy o próximos días)"],
      [1, "Si queda tiempo"],
    ];
    let n = 0;
    sections.forEach(([severity, heading]) => {
      const group = items.filter((i) => i.severity === severity);
      if (!group.length) return;
      lines.push("", `## ${heading}`);
      group.forEach((item) => {
        n += 1;
        const tags = [
          item.priority === 3 ? "[Alta]" : "",
          `[${Agenda.GROUPS[item.group] || item.group}]`,
        ].filter(Boolean).join(" ");
        const context = [item.clientName, item.detail].filter(Boolean).join(" · ");
        lines.push(`${n}. ${tags} ${item.title}${context ? ` — ${context}` : ""}`);
        (item.subtasks || []).forEach((s) => lines.push(`   - [${s.done ? "x" : " "}] ${s.title}`));
      });
    });

    if (!n) lines.push("", "No tengo pendientes para hoy. Ayudame a elegir en qué avanzar.");
    if (doneToday.length) {
      lines.push("", "## Ya hice hoy", ...doneToday.map((t) => `- ${t.title}`));
    }
    return lines.join("\n");
  }

  openExport() {
    this.dom.exportText.value = this.buildDayPlan();
    this.openModal("exportModal");
    this.dom.exportText.scrollTop = 0;
  }

  async copyExport({ openGemini = false } = {}) {
    const text = this.dom.exportText.value;
    // Gemini no acepta el prompt por URL: la pestaña se abre en el mismo gesto del click
    // (si no, el bloqueador de popups la corta) y el texto queda en el portapapeles.
    if (openGemini) window.open("https://gemini.google.com/app", "_blank", "noopener");
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      this.dom.exportText.select();
      document.execCommand("copy");
    }
    this.showToast(openGemini ? "Copiado. Pegalo en Gemini con Ctrl+V" : "Plan copiado");
  }

  downloadExport() {
    const blob = new Blob([this.dom.exportText.value], { type: "text/markdown;charset=utf-8" });
    const url = URL.createObjectURL(blob);
    const a = Object.assign(document.createElement("a"), {
      href: url,
      download: `plan-${BillingModule.toISODate(new Date())}.md`,
    });
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  /* ---------- Revisión semanal ---------- */
  reviewBuckets() {
    const children = TaskModule.childrenMap(this.tasks);
    const weekAgo = Date.now() - 7 * 86400000;
    const buckets = { done: [], overdue: [], stale: [], undated: [], someday: [] };

    this.tasks.forEach((t) => {
      if (!TaskModule.isRoot(t)) return;
      if (t.doneAt) {
        if (t.doneAt >= weekAgo) buckets.done.push(t);
        return;
      }
      if (t.status === "someday") {
        buckets.someday.push(t);
        return;
      }
      const subs = children.get(t.id) || [];
      const due = TaskModule.effectiveDue(t, subs);
      if (due && BillingModule.daysUntil(due) < 0) buckets.overdue.push(t);
      else if (TaskModule.isStale(t, subs)) buckets.stale.push(t);
      else if (!due) buckets.undated.push(t);
    });
    return buckets;
  }

  reviewDue() {
    const today = BillingModule.toISODate(new Date());
    const last = localStorage.getItem(Store.KEYS.lastReview) || "";
    if (last === today || localStorage.getItem(Store.KEYS.lastReview + ".snooze") === today) return false;
    if (new Date().getDay() === 0) return true;
    return !!last && BillingModule.daysUntil(last) < -7;
  }

  renderReviewBanner() {
    const banner = this.dom.reviewBanner;
    if (!banner) return;
    const b = this.reviewBuckets();
    const pending = b.overdue.length + b.stale.length;
    const show = this.reviewDue() && (pending > 0 || b.someday.length > 0 || b.done.length > 0);
    banner.hidden = !show;
    if (!show) return;

    const parts = [
      b.done.length ? `${b.done.length} hecha${b.done.length === 1 ? "" : "s"} esta semana` : "",
      b.overdue.length ? `${b.overdue.length} vencida${b.overdue.length === 1 ? "" : "s"}` : "",
      b.stale.length ? `${b.stale.length} estancada${b.stale.length === 1 ? "" : "s"}` : "",
      b.someday.length ? `${b.someday.length} en Algún día` : "",
    ].filter(Boolean);
    this.dom.reviewBannerText.textContent = `Revisión semanal · ${parts.join(" · ")}. 10 minutos y arrancás la semana limpio.`;
  }

  openReview() {
    this.openModal("reviewModal");
    this.renderReview();
  }

  renderReview() {
    if (!this.dom.reviewModal || this.dom.reviewModal.hidden) return;
    const b = this.reviewBuckets();
    const body = this.dom.reviewBody;
    body.innerHTML = "";

    const clientName = (t) => this.clients.find((c) => c.id === t.clientId)?.name || t.area || "";
    const section = (title, tasks, actionsFor, hint = "") => {
      if (!tasks.length) return;
      const wrap = document.createElement("section");
      wrap.className = "review__section";
      const h = document.createElement("h4");
      h.textContent = `${title} · ${tasks.length}`;
      wrap.appendChild(h);
      if (hint) {
        const p = document.createElement("p");
        p.className = "field__hint";
        p.textContent = hint;
        wrap.appendChild(p);
      }
      const ul = document.createElement("ul");
      ul.className = "review__list";
      tasks.forEach((t) => {
        const li = document.createElement("li");
        li.className = "review-row";
        const text = document.createElement("div");
        const strong = document.createElement("strong");
        strong.textContent = t.title;
        const meta = document.createElement("span");
        meta.textContent = [
          clientName(t),
          t.dueDate ? BillingModule.formatShort(t.dueDate) : "",
          t.priority === 3 ? "Alta" : "",
        ].filter(Boolean).join(" · ");
        text.append(strong, meta);
        const actions = document.createElement("div");
        actions.className = "review-row__actions";
        actionsFor(t).forEach(([label, act, primary]) => {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = `chip-btn${primary ? " chip-btn--primary" : ""}${act === "task-delete" ? " chip-btn--subtle" : ""}`;
          btn.dataset.act = act;
          btn.dataset.value = t.id;
          btn.textContent = label;
          actions.appendChild(btn);
        });
        li.append(text, actions);
        ul.appendChild(li);
      });
      wrap.appendChild(ul);
      body.appendChild(wrap);
    };

    const decide = () => [
      ["Hecho", "task-done", true],
      ["Reprogramar", "task-reschedule"],
      ["Algún día", "task-someday"],
      ["Soltar", "task-delete"],
    ];

    if (b.done.length) {
      const p = document.createElement("p");
      p.className = "review__win";
      p.textContent = `Cerraste ${b.done.length} tarea${b.done.length === 1 ? "" : "s"} en los últimos 7 días.`;
      body.appendChild(p);
    }
    section("Vencidas", b.overdue, decide, "Si no la vas a hacer esta semana, no merece una fecha.");
    section("Estancadas", b.stale, decide, `Sin fecha y abiertas hace más de ${STALE_UNDATED_DAYS} días.`);
    section("Sin fecha", b.undated, () => [
      ["Esta semana", "task-reschedule", true],
      ["Algún día", "task-someday"],
      ["Soltar", "task-delete"],
    ]);
    section("Algún día", b.someday, () => [
      ["Activar", "task-activate", true],
      ["Soltar", "task-delete"],
    ]);

    if (!body.childElementCount) {
      const p = document.createElement("p");
      p.className = "review__win";
      p.textContent = "Todo en orden. Nada que decidir.";
      body.appendChild(p);
    }
  }

  finishReview() {
    localStorage.setItem(Store.KEYS.lastReview, BillingModule.toISODate(new Date()));
    this.closeModal("reviewModal");
    this.renderAgenda();
    this.showToast("Semana revisada");
  }

  snoozeReview() {
    localStorage.setItem(Store.KEYS.lastReview + ".snooze", BillingModule.toISODate(new Date()));
    this.renderAgenda();
  }

  /* ---------- SEO ---------- */
  /** Hosts ocultados a propósito desde Clientes/SEO. */
  ignoredHostSet() {
    return new Set((this.ignoredHosts || []).map((item) => String(item.host || "").toLowerCase()).filter(Boolean));
  }

  /**
   * Sitios operables: los de clientes con web asociada, más las propiedades que
   * el bot ya ve en Search Console (aunque aún no estén vinculadas a un cliente).
   * Los ignorados se ocultan en ambas pestañas.
   */
  clientForHost(host) {
    const key = String(host || "").toLowerCase();
    if (!key) return null;
    return this.clients.find((client) => GscModule.hostsOf(client).includes(key)) || null;
  }

  seoHosts() {
    const seen = new Map();
    const ignored = this.ignoredHostSet();

    this.clients.forEach((client) => {
      GscModule.hostsOf(client).forEach((host, index) => {
        if (!host || seen.has(host)) return;
        seen.set(host, { host, label: client.name, clientId: client.id, alias: index > 0 });
      });
    });

    (this.rankRent || []).forEach((item) => {
      const host = RankRentModule.hostOf(item);
      if (host && seen.has(host) && !seen.get(host).rankRentId) {
        // Espejo: el cliente sigue siendo cliente, pero SEO sabe que también es un activo R&R.
        seen.get(host).rankRentId = item.id;
        return;
      }
      if (!host || seen.has(host)) return;
      seen.set(host, { host, label: item.title || host, clientId: "", rankRentId: item.id });
    });

    [...this.seoProperties.map((p) => p.host), ...(this.seoConnection?.hosts || [])].forEach(
      (host) => {
        if (!host || seen.has(host) || ignored.has(host)) return;
        seen.set(host, { host, label: host, clientId: "" });
      }
    );

    return [...seen.values()];
  }

  /** Sitios que SEO ve y todavía no tienen cliente ni activo Rank & Rent vinculado. */
  unlinkedHosts() {
    return this.seoHosts().filter((entry) => !entry.clientId && !entry.rankRentId);
  }

  /** Precarga en background: respeta caché local/server (6h). Solo pide a Google lo viejo o faltante. */
  async warmSeo() {
    if (this.warming) return;
    this.warming = true;

    try {
      this.seoConnection = await GscModule.sites();
      this.seoProperties = this.seoConnection.properties || [];
    } catch (err) {
      this.seoConnection = { connected: false, error: err.message };
    }
    this.renderStats();
    this.renderUnlinked();
    this.renderRrGscDatalist();
    this.loadGaCatalog();
    if (this.module === "seo") this.renderSeo();
    if (this.module === "rankrent") this.renderRankRent();

    try {
      const hosts = this.seoHosts().map((h) => h.host).filter(Boolean);
      const freshLocalSec = 5.5 * 3600; // un poco bajo el TTL server de 6h
      const now = Date.now() / 1000;
      const missing = hosts.filter((h) => {
        const cached = SeoStore.get(h);
        if (!cached || cached.error) return true;
        const at = Number(cached.fetchedAt || 0);
        if (!at) return true;
        return now - at > freshLocalSec;
      });

      const queue = [];
      if (this.seoHost && missing.includes(this.seoHost)) queue.push(this.seoHost);
      missing.forEach((h) => {
        if (!queue.includes(h)) queue.push(h);
      });

      const pauseMs = this.isLite ? 220 : 90;
      let loaded = 0;

      for (const host of queue) {
        try {
          SeoStore.set(host, await GscModule.site(host));
        } catch (err) {
          SeoStore.set(host, { error: err.message, signals: [] });
        }
        loaded += 1;
        if (loaded === 1 || loaded % 3 === 0 || loaded === queue.length) {
          this.renderStats();
          this.renderUnlinked();
          if (this.module === "clients") this.renderSwarm();
          if (this.module === "seo" && host === this.seoHost) this.renderSeo();
          if (this.module === "rankrent") this.renderRankRent();
          if (this.profileClientId) this.renderClientProfile();
        }
        await new Promise((r) => setTimeout(r, pauseMs));
      }

      this.renderStats();
      this.renderAgenda();
      if (this.module === "seo") this.renderSeo();
      if (this.module === "rankrent") this.renderRankRent();
    } finally {
      this.warming = false;
    }
  }

  selectSeoHost(host) {
    if (this.apiInspectorOpen) this.closeApiInspector();
    const fold = document.getElementById("radiografiaFold");
    if (fold) fold.open = false;
    this.radioOpen = false;
    this.inspectSerpIdx = 0;
    this.seoHost = host;
    localStorage.setItem(Store.KEYS.seoHost, host);
    this.renderSeo();
    if (!SeoStore.get(host)) this.loadSeoHost(host);
    else {
      if (!this.auditData.has(host)) this.refreshAuditStatus();
      if (!this.gbpData.has(host)) this.loadGbpHost(host);
    }
  }

  async loadSeoHost(host, fresh = false) {
    if (!host || this.seoLoadingHosts.has(host)) return;
    this.seoLoadingHosts.add(host);
    const notice = (text) => {
      if (host !== this.seoHost) return;
      this.dom.seoNotice.hidden = false;
      this.dom.seoNotice.className = "notice";
      this.dom.seoNotice.textContent = text;
    };
    if (host === this.seoHost) {
      this.dom.btnGscRefresh.disabled = true;
      notice(fresh ? "1/5 Search Console completo…" : "Consultando Search Console…");
    }
    try {
      SeoStore.set(host, await GscModule.site(host, fresh));
      if (fresh) this.auditData.delete(host);
    } catch (err) {
      SeoStore.set(host, { error: err.message, signals: [] });
    } finally {
      this.seoLoadingHosts.delete(host);
      if (host === this.seoHost) this.dom.btnGscRefresh.disabled = false;
      this.renderSeo();
      this.renderStats();
      this.renderAgenda();
    }
    // Secuencial: Keywords → Maps → HTML (si falta) → contexto GA4/PSI/DataForSEO → status auditoría.
    if (fresh) {
      notice("2/5 Keywords…");
      await this.loadKeywords(host, true);
      notice("3/5 Google Maps…");
      await this.loadGbpHost(host, true);
      notice("4/5 Leyendo HTML del sitio…");
      try {
        const preStatus = await SeoAuditModule.status(host, this.githubRepoForHost(host), this.auditFocus);
        if (!preStatus?.dom?.complete) {
          let guard = 0;
          do {
            const batch = await SeoAuditModule.domBatch(host, false);
            if (!batch.partial && batch.complete) break;
            guard += 1;
          } while (guard < 8 && this.seoHost === host);
        }
      } catch {
        /* continúa con el contexto aunque el HTML quede parcial */
      }
      notice("5/5 Analytics, PageSpeed, DataForSEO y repo…");
      try {
        await SeoAuditModule.refreshContext(host, this.githubRepoForHost(host), true);
      } catch (err) {
        if (host === this.seoHost) {
          this.showToast(err.message || "Contexto GA4/PSI/DataForSEO incompleto", 4200);
        }
      }
      await this.refreshAuditStatus();
      if (host === this.seoHost) {
        this.dom.seoNotice.hidden = true;
        this.showToast("Sitio sincronizado · datos actualizados");
      }
    } else {
      this.loadGbpHost(host, false);
    }
  }

  async loadGbpHost(host, fresh = false) {
    if (!host || !this.dom.gbpPanel) return;
    try {
      const data = await GbpModule.status(host, fresh);
      this.gbpData.set(host, data);
    } catch (err) {
      this.gbpData.set(host, { error: err.message, apiKeyConfigured: false });
    }
    if (host === this.seoHost) {
      this.renderGbpPanel();
      this.paintSourceBar();
      if (this.apiInspectorOpen && this.apiInspectorSource === "maps") this.paintApiInspector("maps");
    }
  }

  static KW_TABS = {
    striking: {
      label: "Oportunidades",
      hint: "Posición 4–20 con demanda real. Es el crecimiento más barato: Google ya las asocia al sitio, falta empujarlas al top 3 o a página 1.",
      gain: "gain",
    },
    lowCtr: {
      label: "CTR bajo",
      hint: "Ya rankean arriba pero casi nadie hace clic. Reescribe title y meta description de esa URL con la query exacta y un gancho.",
      gain: "ctrGain",
    },
    rising: {
      label: "En alza",
      hint: "Demanda nueva o creciendo vs los 28 días previos. Refuerza la página antes de que un competidor tome el espacio.",
    },
    falling: {
      label: "Cayendo",
      hint: "Pierden clics o posición. Revisa cambios recientes en la URL, la competencia o si cambió la intención de búsqueda.",
    },
    top: {
      label: "Más buscadas",
      hint: "Lo que hoy trae el tráfico. Protégelo: no cambies slug ni title de estas URLs sin medir antes.",
    },
    cannibal: {
      label: "Canibalización",
      hint: "Varias URLs compiten por la misma búsqueda y se restan fuerza. Consolida en una o diferencia la intención de cada una.",
    },
  };

  async loadKeywords(host, fresh = false) {
    if (!host || this.kwLoading.has(host)) return;
    this.kwLoading.add(host);
    if (host === this.seoHost) this.renderKeywords();
    try {
      this.kwData.set(host, await GscModule.keywords(host, fresh));
    } catch (err) {
      this.kwData.set(host, { error: err.message });
    } finally {
      this.kwLoading.delete(host);
      if (this.module === "seo" && host === this.seoHost) this.renderKeywords();
    }
  }

  renderKeywords() {
    const host = this.seoHost;
    const seo = host ? SeoStore.get(host) : null;
    if (!host || !seo?.totals) {
      this.dom.kwPanel.hidden = true;
      return;
    }
    this.dom.kwPanel.hidden = false;

    const kw = this.kwData.get(host);
    if (!kw && !this.kwLoading.has(host)) {
      this.loadKeywords(host);
      return;
    }
    const loading = this.kwLoading.has(host);
    const ready = Boolean(kw?.buckets) && !kw.error;

    this.dom.kwTabs.hidden = !ready;
    this.dom.kwHint.hidden = !ready;
    this.dom.kwHead.closest(".seo-table-wrap").hidden = !ready;
    if (this.dom.btnKwAi) this.dom.btnKwAi.hidden = !ready;
    this.dom.kwStats.innerHTML = "";

    if (!ready) {
      this.dom.kwMeta.textContent = loading ? "Consultando queries en Search Console…" : "";
      this.dom.kwEmpty.hidden = false;
      this.dom.kwEmpty.textContent = loading ? "Cargando…" : kw?.error || "Sin datos de keywords.";
      return;
    }

    const summary = kw.summary || {};
    const counts = summary.counts || {};
    const ageH = kw.fetchedAt ? (Date.now() / 1000 - kw.fetchedAt) / 3600 : null;
    const age = ageH == null ? "" : ageH < 1 ? " · recién consultado" : ` · caché ${Math.round(ageH)}h`;
    this.dom.kwMeta.textContent =
      `${GscModule.fmt(summary.queries)} queries · ${kw.range?.start} → ${kw.range?.end}${loading ? " · actualizando…" : age}`
      + " · la estrategia entra en el Plan de crecimiento";

    const stats = [
      { value: `+${GscModule.fmt(summary.potentialClicks)}`, label: "clics/mes recuperables", tone: "accent" },
      {
        value: `${Math.round((summary.brandShare || 0) * 100)}%`,
        label: "clics de marca",
        tone: summary.brandShare > 0.6 ? "warn" : "",
        title: summary.brandShare > 0.6
          ? "Más del 60% de los clics viene de gente que ya conoce la marca: el sitio casi no capta demanda nueva."
          : "",
      },
      { value: counts.striking || 0, label: "en posición 4–20" },
      { value: counts.cannibal || 0, label: "canibalizadas", tone: counts.cannibal ? "warn" : "" },
    ];
    if (summary.hiddenClicks > 0) {
      stats.push({
        value: `${GscModule.fmt(summary.hiddenClicks)} / ${GscModule.fmt(summary.siteClicks)}`,
        label: "clics en búsquedas ocultas",
        tone: summary.hiddenClicks / summary.siteClicks > 0.5 ? "warn" : "",
        title:
          "Google no entrega las queries poco frecuentes por privacidad. Estos clics son reales: vienen de búsquedas de cola larga que no aparecen en la lista.",
      });
    }
    stats.forEach((s) => {
      const box = document.createElement("div");
      box.className = `kw__stat${s.tone ? ` is-${s.tone}` : ""}`;
      if (s.title) box.title = s.title;
      const strong = document.createElement("strong");
      strong.textContent = String(s.value);
      const span = document.createElement("span");
      span.textContent = s.label;
      box.append(strong, span);
      this.dom.kwStats.appendChild(box);
    });
    if (!AppController.KW_TABS[this.kwTab]) this.kwTab = "striking";
    this.dom.kwTabs.querySelectorAll("[data-kw-tab]").forEach((btn) => {
      const id = btn.dataset.kwTab;
      btn.classList.toggle("is-active", id === this.kwTab);
      btn.setAttribute("aria-selected", String(id === this.kwTab));
      btn.textContent = AppController.KW_TABS[id].label;
      const count = document.createElement("span");
      count.className = "kw__count";
      count.textContent = String(counts[id] || 0);
      btn.appendChild(count);
    });

    const tab = AppController.KW_TABS[this.kwTab];
    this.dom.kwHint.textContent = tab.hint;
    const rows = kw.buckets[this.kwTab] || [];
    this.dom.kwEmpty.hidden = rows.length > 0;
    this.dom.kwEmpty.textContent = "Nada en este grupo. Buena señal o poca data: revisa otro rango más adelante.";

    if (this.kwTab === "cannibal") this.#renderKwCannibal(rows);
    else this.#renderKwRows(rows, tab.gain);

    this.renderKeywordAi(kw);
  }

  #renderKwHead(labels) {
    this.dom.kwHead.innerHTML = "";
    const tr = document.createElement("tr");
    labels.forEach((label) => {
      const th = document.createElement("th");
      th.textContent = label;
      tr.appendChild(th);
    });
    this.dom.kwHead.appendChild(tr);
  }

  #renderKwRows(rows, gainKey) {
    this.#renderKwHead(["Keyword", "Clics", "Imp.", "CTR", "Pos.", ...(gainKey ? ["Potencial"] : [])]);
    this.dom.kwBody.innerHTML = "";
    const fragment = document.createDocumentFragment();

    rows.forEach((row) => {
      const tr = document.createElement("tr");
      const name = document.createElement("td");
      const q = document.createElement("strong");
      q.className = "kw__q";
      q.textContent = row.q;
      name.appendChild(q);
      [
        row.brand && ["marca", "neutral"],
        row.isNew && ["nueva", "up"],
        row.lost && ["perdida", "down"],
        row.pages > 1 && [`${row.pages} URLs`, "push"],
      ]
        .filter(Boolean)
        .forEach(([text, tone]) => {
          const tag = document.createElement("span");
          tag.className = `seo-tag is-${tone}`;
          tag.textContent = text;
          name.appendChild(tag);
        });
      if (row.page) {
        const link = document.createElement("a");
        link.href = row.page;
        link.target = "_blank";
        link.rel = "noopener";
        link.className = "kw__page";
        link.textContent = GscModule.pagePath(row.page);
        name.appendChild(link);
      }

      const cell = (text, deltaValue, opts) => {
        const td = document.createElement("td");
        td.textContent = text;
        if (deltaValue != null) {
          const d = GscModule.delta(deltaValue, opts);
          if (d.text !== "sin cambio") {
            const span = document.createElement("span");
            span.className = `seo-delta ${d.cls}`;
            span.textContent = d.text;
            td.appendChild(span);
          }
        }
        return td;
      };

      tr.append(
        name,
        cell(GscModule.fmt(row.clicks), row.dClicks, {}),
        cell(GscModule.fmt(row.impressions), row.dImpr, {}),
        cell(GscModule.pct(row.ctr)),
        cell(row.position ? GscModule.pos(row.position) : "—", row.isNew || row.lost ? null : row.dPos, { position: true })
      );
      if (gainKey) {
        const td = document.createElement("td");
        td.className = "kw__gain";
        td.textContent = row[gainKey] > 0 ? `+${GscModule.fmt(row[gainKey])}` : "—";
        td.title = "Clics extra al mes estimados con la curva de CTR por posición";
        tr.appendChild(td);
      }
      fragment.appendChild(tr);
    });
    this.dom.kwBody.appendChild(fragment);
  }

  #renderKwCannibal(rows) {
    this.#renderKwHead(["Keyword", "Imp.", "URLs que compiten"]);
    this.dom.kwBody.innerHTML = "";
    const fragment = document.createDocumentFragment();
    rows.forEach((row) => {
      const tr = document.createElement("tr");
      const name = document.createElement("td");
      const q = document.createElement("strong");
      q.className = "kw__q";
      q.textContent = row.q;
      name.appendChild(q);

      const impr = document.createElement("td");
      impr.textContent = GscModule.fmt(row.impressions);

      const pages = document.createElement("td");
      pages.className = "kw__split";
      (row.pages || []).forEach((p) => {
        const line = document.createElement("a");
        line.href = p.url;
        line.target = "_blank";
        line.rel = "noopener";
        line.className = "kw__split-row";
        line.style.setProperty("--share", `${Math.round(p.share * 100)}%`);
        const path = document.createElement("span");
        path.textContent = GscModule.pagePath(p.url);
        const meta = document.createElement("small");
        meta.textContent = `${Math.round(p.share * 100)}% · pos ${GscModule.pos(p.position)}`;
        line.append(path, meta);
        pages.appendChild(line);
      });

      tr.append(name, impr, pages);
      fragment.appendChild(tr);
    });
    this.dom.kwBody.appendChild(fragment);
  }

  static KW_ACTION_TYPES = {
    title_meta: "Title / meta",
    ampliar_contenido: "Ampliar contenido",
    contenido_nuevo: "Contenido nuevo",
    enlazado_interno: "Enlazado interno",
    canibalizacion: "Canibalización",
    tecnico: "Técnico",
  };

  renderKeywordAi(kw) {
    // Sin botón ni caja propios: la lectura de keywords viaja dentro del Prompt de Oro.
    if (!this.dom.kwAi && !this.dom.btnKwAi) return;
    const ai = kw?.ai;
    const insights = ai?.insights;
    const btn = this.dom.btnKwAi;
    if (btn) {
      btn.disabled = this.kwAnalyzing || !(kw?.summary?.queries > 0);
      btn.textContent = this.kwAnalyzing
        ? "Analizando…"
        : !insights
          ? "Solo keywords IA"
          : ai.stale
            ? "Actualizar keywords IA"
            : "Rehacer keywords IA";
    }

    const box = this.dom.kwAi;
    box.innerHTML = "";
    if (!insights && !this.kwAnalyzing) {
      box.hidden = true;
      return;
    }
    box.hidden = false;
    box.classList.toggle("is-loading", this.kwAnalyzing);

    const node = (tag, cls, text) => {
      const el = document.createElement(tag);
      if (cls) el.className = cls;
      if (text != null) el.textContent = text;
      return el;
    };
    const chips = (queries) => {
      const wrap = node("div", "seo-query-list");
      (queries || []).forEach((q) => wrap.appendChild(node("span", "seo-query", q)));
      return wrap;
    };

    const head = node("div", "kw-ai__head");
    head.appendChild(node("strong", "kw-ai__title", "Lectura IA"));
    if (insights) {
      const when = new Date(Number(ai.generatedAt || 0) * 1000);
      const meta = Number.isNaN(when.getTime()) ? "Lectura lista" : when.toLocaleString("es-CL", { dateStyle: "short", timeStyle: "short" });
      head.appendChild(node("span", "kw-ai__meta", meta));
      if (ai.stale) head.appendChild(node("span", "seo-tag is-push", "datos más nuevos disponibles"));
    }
    box.appendChild(head);

    if (!insights) {
      box.appendChild(node("p", "kw-ai__summary", `Gemini está cruzando ${GscModule.fmt(kw.summary?.queries)} queries con tus páginas…`));
      return;
    }

    if (insights.resumen) box.appendChild(node("p", "kw-ai__summary", insights.resumen));

    if (insights.acciones?.length) {
      box.appendChild(node("h4", "kw-ai__label", "Plan de acción"));
      const list = node("ol", "kw-ai__actions");
      insights.acciones.forEach((a, i) => {
        const item = node("li", `kw-action is-${a.impacto}`);
        const top = node("div", "kw-action__top");
        top.appendChild(node("strong", "", a.titulo));
        const tags = node("div", "kw-action__tags");
        tags.append(
          node("span", "seo-tag", AppController.KW_ACTION_TYPES[a.tipo] || a.tipo),
          node("span", `seo-tag is-${a.impacto === "alto" ? "up" : "neutral"}`, `Impacto ${a.impacto}`),
          node("span", "seo-tag", `Esfuerzo ${a.esfuerzo}`)
        );
        top.appendChild(tags);
        item.appendChild(top);
        if (a.detalle) item.appendChild(node("p", "kw-action__detail", a.detalle));
        if (a.queries?.length) item.appendChild(chips(a.queries));

        const foot = node("div", "kw-action__foot");
        if (a.url) {
          const link = node("a", "kw__page", GscModule.pagePath(a.url));
          link.href = a.url;
          link.target = "_blank";
          link.rel = "noopener";
          foot.appendChild(link);
        }
        const taskBtn = node("button", "chip-btn chip-btn--primary", "Anotar tarea");
        taskBtn.type = "button";
        taskBtn.dataset.kwTask = String(i);
        foot.appendChild(taskBtn);
        item.appendChild(foot);
        list.appendChild(item);
      });
      box.appendChild(list);
    }

    if (insights.clusters?.length) {
      box.appendChild(node("h4", "kw-ai__label", "Temas detectados"));
      const grid = node("div", "kw-ai__clusters");
      insights.clusters.forEach((c) => {
        const card = node("article", "kw-cluster");
        const top = node("div", "kw-action__top");
        top.append(node("strong", "", c.tema), node("span", "seo-tag", c.intencion));
        card.appendChild(top);
        if (c.lectura) card.appendChild(node("p", "kw-action__detail", c.lectura));
        card.appendChild(chips(c.queries));
        grid.appendChild(card);
      });
      box.appendChild(grid);
    }

    if (insights.ideas?.length) {
      box.appendChild(node("h4", "kw-ai__label", "Contenido nuevo sugerido"));
      const list = node("ul", "kw-ai__ideas");
      insights.ideas.forEach((idea) => {
        const li = node("li");
        li.appendChild(node("strong", "", idea.titulo));
        if (idea.keyword) li.appendChild(node("span", "seo-query", idea.keyword));
        if (idea.porque) li.appendChild(node("p", "kw-action__detail", idea.porque));
        list.appendChild(li);
      });
      box.appendChild(list);
    }
  }

  async analyzeKeywords() {
    const host = this.seoHost;
    const kw = this.kwData.get(host);
    if (!host || !kw?.buckets || this.kwAnalyzing) return;
    this.kwAnalyzing = true;
    this.renderKeywords();
    try {
      // Solo forzamos a Gemini si el análisis vigente ya corresponde a estos datos.
      const fresh = Boolean(kw.ai?.insights && !kw.ai.stale);
      const data = await GscModule.keywordsAi(host, fresh);
      const current = this.kwData.get(host);
      if (current) current.ai = data.ai;
      this.showToast("Análisis de keywords listo");
    } catch (err) {
      this.showToast(err.message || "No se pudo analizar con IA", 4200);
    } finally {
      this.kwAnalyzing = false;
      if (this.module === "seo" && host === this.seoHost) this.renderKeywords();
    }
  }

  githubRepoForHost(host) {
    const client = this.clientForHost(host);
    const rr = (this.rankRent || []).find((item) => RankRentModule.hostOf(item) === host);
    const raw = String(client?.githubRepo || rr?.githubRepo || "").trim();
    if (!raw) return "";
    // Mandar siempre owner/repo: evita líos de encoding con URLs en query/POST.
    const fromUrl = raw.match(/github\.com[/:]([^/\s?#]+)\/([^/\s?#]+)/i);
    if (fromUrl) return `${fromUrl[1]}/${fromUrl[2].replace(/\.git$/i, "")}`;
    const slug = raw.match(/^([A-Za-z0-9_.-]+)\/([A-Za-z0-9_.-]+)\/?$/);
    return slug ? `${slug[1]}/${slug[2]}` : raw;
  }

  async refreshAuditStatus() {
    const host = this.seoHost;
    if (!host || this.auditBusy) {
      this.renderCursorAudit();
      this.renderRadiografia();
      return;
    }
    try {
      const status = await SeoAuditModule.status(host, this.githubRepoForHost(host), this.auditFocus);
      this.auditData.set(host, status);
      if (typeof status?.geminiConfigured === "boolean") {
        this.geminiConfigured = status.geminiConfigured;
      }
      if (status?.radiografia?.ready && !this.radiografiaData.has(host)) {
        try {
          const cached = await SeoAuditModule.radiografiaCached(host);
          if (cached?.markdown) this.radiografiaData.set(host, cached);
        } catch {
          /* sin caché aún */
        }
      }
    } catch (err) {
      this.auditData.set(host, { error: err.message, host });
    }
    if (this.module === "seo" && host === this.seoHost) {
      this.renderGaPanel();
      this.renderAutoHealth();
      this.renderSeoPages(SeoStore.get(host));
      this.renderCursorAudit();
      this.renderRadiografia();
      this.paintSourceBar();
      if (this.apiInspectorOpen && this.apiInspectorSource) this.paintApiInspector(this.apiInspectorSource);
    }
  }

  motorMoney(value) {
    const amount = Number(value);
    if (!Number.isFinite(amount)) return "—";
    return `US$${amount.toFixed(4)}`;
  }

  motorFmt(value) {
    const amount = Number(value);
    if (!Number.isFinite(amount)) return "—";
    return new Intl.NumberFormat("es-CL").format(amount);
  }

  async motorRequest(path, options) {
    const res = await fetch(path, options);
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.error) throw new Error(data.error || `Error ${res.status}`);
    return data;
  }

  renderMotor() {
    // La keyword de la SERP la elige el plan desde Search Console.
    if (this.dom.motorPanel) this.dom.motorPanel.hidden = true;
  }

  paintMotorLocked(message) {
    if (this.dom.motorNotice) {
      this.dom.motorNotice.hidden = false;
      this.dom.motorNotice.textContent = message;
    }
    if (this.dom.btnMotorRun) this.dom.btnMotorRun.disabled = true;
    if (this.dom.btnMotorForce) this.dom.btnMotorForce.disabled = true;
    if (this.dom.motorKpis) this.dom.motorKpis.hidden = true;
    if (this.dom.motorTableWrap) this.dom.motorTableWrap.hidden = true;
    if (this.dom.motorTasks) this.dom.motorTasks.replaceChildren();
    if (this.dom.motorCost) this.dom.motorCost.textContent = "Última consulta — · Acumulado —";
  }

  paintMotor() {
    const plan = this.motorPlan;
    const costs = this.motorCosts || { lastRunUsd: 0, totalUsd: 0 };
    if (this.dom.motorCost) {
      this.dom.motorCost.textContent = `Última consulta ${this.motorMoney(costs.lastRunUsd)} · Acumulado ${this.motorMoney(costs.totalUsd)}`;
    }
    const busy = this.motorBusy;
    if (this.dom.btnMotorRun) {
      this.dom.btnMotorRun.disabled = busy;
      this.dom.btnMotorRun.textContent = busy ? "Diagnosticando…" : "Ejecutar Diagnóstico";
    }
    if (this.dom.btnMotorForce) this.dom.btnMotorForce.disabled = busy;
    this.dom.motorPanel?.classList.toggle("is-busy", busy);
    this.fillMotorUrls();
    this.paintMotorKpis(plan);
    this.paintMotorTable(plan);
    this.paintMotorTasks(plan);
    const bits = [];
    if (plan?.location_label) bits.push(plan.location_label);
    if (plan?.fetchedAt) {
      bits.push(new Date(plan.fetchedAt * 1000).toLocaleString("es-CL", { dateStyle: "short", timeStyle: "short" }));
    }
    if (plan?.expiresAt) bits.push(`caché hasta ${new Date(plan.expiresAt * 1000).toLocaleDateString("es-CL")}`);
    if (plan?.fromCache) bits.push("sin cargo nuevo");
    if (this.dom.motorMeta) this.dom.motorMeta.textContent = bits.join(" · ");
    this.prefillMotor(plan);
  }

  fillMotorUrls() {
    const select = this.dom.motorUrl;
    const host = this.seoHost;
    if (!select || !host) return;
    const previous = select.value;
    const data = SeoStore.get(host);
    const signature = [
      host,
      ...(data?.pages || []).map((page) => page.url),
      this.motorPlan?.url || "",
    ].join("\n");
    if (signature === this.motorUrlSig && select.options.length) return;
    this.motorUrlSig = signature;
    const urls = [];
    const push = (url, label) => {
      if (!url || urls.some((item) => item.url === url)) return;
      urls.push({ url, label: label || url });
    };
    push(`https://${host}/`, "Home");
    (data?.pages || []).forEach((page) => push(page.url, page.label && page.label !== page.url ? page.label : page.url));
    if (this.motorPlan?.url) push(this.motorPlan.url, this.motorPlan.url);
    select.replaceChildren();
    urls.forEach((item) => {
      const opt = document.createElement("option");
      opt.value = item.url;
      opt.textContent = item.label;
      select.appendChild(opt);
    });
    if (urls.some((item) => item.url === previous)) select.value = previous;
  }

  prefillMotor(plan) {
    if (!plan) return;
    if (!this.motorUrlTouched && this.dom.motorUrl && plan.url) {
      if ([...this.dom.motorUrl.options].some((opt) => opt.value === plan.url)) this.dom.motorUrl.value = plan.url;
    }
    if (this.dom.motorKeyword && !this.dom.motorKeyword.value && plan.keyword) {
      this.dom.motorKeyword.value = plan.keyword;
    }
    const label = plan.location_label || plan.location_name || "";
    if (this.dom.motorCity && !this.dom.motorCity.value && label) {
      this.dom.motorCity.value = label;
      this.motorLocationName = label;
      this.motorLocationCode = Number(plan.location_code) || 0;
    }
  }

  paintMotorKpis(plan) {
    const box = this.dom.motorKpis;
    if (!box) return;
    if (!plan?.serp_local_data) {
      box.hidden = true;
      return;
    }
    box.hidden = false;
    const pos = plan.serp_local_data.position;
    if (this.dom.motorPos) this.dom.motorPos.textContent = pos == null ? "Fuera del top 10" : String(pos);
    if (this.dom.motorPosMeta) {
      const pack = plan.serp_local_data.local_pack ? "Local Pack" : "Sin Local Pack";
      const ai = plan.serp_local_data.ai_overview?.present ? " · AI Overview" : "";
      this.dom.motorPosMeta.textContent = pack + ai;
    }
    if (this.dom.motorLeads) {
      this.dom.motorLeads.textContent = `${this.motorFmt(plan.gsc_data?.clicks)} clics · ${this.motorFmt(plan.ga4_data?.page?.key_events)} leads`;
    }
    if (this.dom.motorLeadsMeta) {
      const page = plan.ga4_data?.page || {};
      this.dom.motorLeadsMeta.textContent = `Móvil ${this.motorFmt(page.sessions_mobile)} · Desktop ${this.motorFmt(page.sessions_desktop)}`;
    }
    if (this.dom.motorScore) {
      const mine = plan.onpage_comparison?.own_score;
      const avg = plan.onpage_comparison?.top3_avg_score;
      this.dom.motorScore.textContent = `${mine == null ? "—" : mine} vs ${avg == null ? "—" : avg}`;
    }
    if (this.dom.motorScoreMeta) this.dom.motorScoreMeta.textContent = "Score propio vs promedio top 3";
  }

  static cleanAiExcerpt(raw, maxLen = 320) {
    let text = String(raw || "").trim();
    if (!text) return "";
    text = text
      .replace(/`?\[(?:Inicio|Fin)\s+del?\s+resaltado\]`?/gi, "")
      .replace(/`?\[(?:Start|End)\s+of\s+highlight\]`?/gi, "")
      .replace(/\[\[?\d+(?:\s*,\s*\d+)*\]?\]\([^)]*\)/g, "")
      .replace(/\[\[?\d+(?:\s*,\s*\d+)*\]?\]\([^\)]*$/g, "")
      .replace(/\[\[\d+(?:\s*,\s*\d+)*\]\]|\[\d+(?:\s*,\s*\d+)*\]/g, "")
      .replace(/\[\[?\d*$/g, "")
      .replace(/\[([^\]]+)\]\([^)]*\)/g, "$1")
      .replace(/\[([^\]]+)\]\([^\)]*$/g, "$1")
      .replace(/`/g, "")
      .replace(/\*\*|__/g, "")
      .replace(/\s*https?:\/\/\S*$/gi, "")
      .replace(/\s*\[[^\]]*$/g, "")
      .replace(/\s+([,.;:!?])/g, "$1")
      .replace(/\s+/g, " ")
      .trim();
    if (!text || maxLen <= 0) return "";
    if (text.length <= maxLen) return text;
    let cut = text.slice(0, maxLen - 1);
    const spacePos = cut.lastIndexOf(" ");
    if (spacePos >= Math.floor(maxLen * 0.6)) cut = cut.slice(0, spacePos);
    cut = cut.replace(/[\s,;:(\[\{-]+$/g, "");
    return cut ? `${cut}…` : "";
  }

  static clipSnippet(raw, maxLen = 120) {
    const text = String(raw || "").replace(/\s+/g, " ").trim();
    if (!text) return "";
    if (text.length <= maxLen) return text;
    let cut = text.slice(0, maxLen - 1);
    const spacePos = cut.lastIndexOf(" ");
    if (spacePos >= Math.floor(maxLen * 0.6)) cut = cut.slice(0, spacePos);
    return `${cut.replace(/[\s,;:(\[\{-]+$/g, "")}…`;
  }

  paintMotorTable(plan) {
    const wrap = this.dom.motorTableWrap;
    const body = this.dom.motorTableBody;
    if (!wrap || !body) return;
    const rows = plan?.onpage_comparison?.rows;
    if (!rows?.length) {
      wrap.hidden = true;
      body.replaceChildren();
      this.motorTableSig = "";
      return;
    }
    wrap.hidden = false;
    const sig = JSON.stringify(rows);
    if (sig === this.motorTableSig) return;
    this.motorTableSig = sig;
    body.replaceChildren();
    rows.forEach((row) => {
      const tr = document.createElement("tr");
      if (row.role === "ours") tr.className = "is-ours";
      const posTd = document.createElement("td");
      posTd.textContent = row.rank_label || (row.rank != null ? `#${row.rank}` : (row.role === "ours" ? ">10" : "—"));
      const domTd = document.createElement("td");
      const domLabel = row.domain || (row.url ? String(row.url).replace(/^https?:\/\/(?:www\.)?/i, "").split("/")[0] : "—");
      if (row.url) {
        const a = document.createElement("a");
        a.href = row.url;
        a.target = "_blank";
        a.rel = "noopener";
        a.className = "serp-domain-link";
        a.textContent = domLabel;
        domTd.appendChild(a);
      } else {
        domTd.textContent = domLabel;
      }
      if (row.role === "ours") {
        const badge = document.createElement("span");
        badge.className = "seo-tag is-good";
        badge.textContent = "Tú";
        domTd.append(" ", badge);
      }
      const titleTd = document.createElement("td");
      titleTd.textContent = row.title || "—";
      const snipTd = document.createElement("td");
      snipTd.className = "serp-snippet";
      snipTd.textContent = AppController.clipSnippet(row.description || "", 120) || "—";
      tr.append(posTd, domTd, titleTd, snipTd);
      body.appendChild(tr);
    });
  }

  paintMotorTasks(plan) {
    const root = this.dom.motorTasks;
    if (!root) return;
    const tasks = Array.isArray(plan?.tasks) ? plan.tasks : [];
    const sig = JSON.stringify(tasks);
    if (sig === this.motorTaskSig && root.childElementCount) return;
    this.motorTaskSig = sig;
    root.replaceChildren();
    if (!tasks.length) {
      const empty = document.createElement("p");
      empty.className = "signal-empty";
      empty.textContent = plan
        ? "Esta consulta no dejó tareas nuevas. La comparativa y el historial aplicado quedan arriba."
        : "Ejecutá un diagnóstico para ver la comparativa. No corre solo.";
      root.appendChild(empty);
      return;
    }
    const levels = [
      ["alta", "Prioridad alta"],
      ["media", "Prioridad media"],
      ["baja", "Prioridad baja"],
    ];
    const cats = {
      quick_wins_seo: "Quick win SEO",
      alertas_cro: "CRO",
      brecha_tecnica_vs_top1: "Brecha vs #1",
      oportunidades_locales: "Oportunidad local",
    };
    const impact = { trafico: "Tráfico", ctr: "CTR", leads: "Leads" };
    levels.forEach(([level, label]) => {
      const group = tasks.filter((task) => task.prioridad === level);
      if (!group.length) return;
      const section = document.createElement("section");
      section.className = "motor-group";
      const heading = document.createElement("h4");
      heading.textContent = label;
      section.appendChild(heading);
      group.forEach((task) => {
        const row = document.createElement("label");
        row.className = `motor-task${task.estado === "aplicado" ? " is-done" : ""}`;
        const box = document.createElement("input");
        box.type = "checkbox";
        box.checked = task.estado === "aplicado";
        box.dataset.taskId = task.id;
        const copy = document.createElement("span");
        const kicker = document.createElement("small");
        kicker.textContent = `${cats[task.categoria] || task.categoria} · ${impact[task.impacto] || task.impacto}`;
        const action = document.createElement("span");
        action.className = "motor-task__action";
        action.textContent = task.accion_exacta;
        copy.append(kicker, action);
        if (task.estado === "aplicado" && task.appliedOn) {
          const when = document.createElement("em");
          when.textContent = `Aplicado el ${task.appliedOn}`;
          copy.appendChild(when);
        }
        row.append(box, copy);
        section.appendChild(row);
      });
      root.appendChild(section);
    });
  }

  async loadMotorStatus(key) {
    const host = this.seoHost;
    const client = this.clientForHost(host);
    const seq = ++this.motorSeq;
    if (!client?.id) return;
    try {
      const qs = new URLSearchParams({ action: "status", proyecto_id: client.id, host });
      const data = await this.motorRequest(`./api/compile_growth_plan.php?${qs}`, {
        headers: { Accept: "application/json" },
      });
      if (seq !== this.motorSeq || this.motorFor !== key) return;
      this.motorConfigured = !!data.configured;
      this.motorCosts = data.costs || { lastRunUsd: 0, totalUsd: 0 };
      this.motorPlan = data.plan || null;
      this.motorTaskSig = "";
      this.motorTableSig = "";
      this.paintMotor();
      if (!data.configured && this.dom.motorNotice) {
        this.dom.motorNotice.hidden = false;
        this.dom.motorNotice.textContent = "Falta ers/data/dataforseo.json con DATAFORSEO_LOGIN y DATAFORSEO_PASSWORD.";
      } else if (data.plan?.warnings?.length && this.dom.motorNotice) {
        this.dom.motorNotice.hidden = false;
        this.dom.motorNotice.textContent = data.plan.warnings.join(" ");
      }
    } catch (err) {
      if (seq !== this.motorSeq || this.motorFor !== key) return;
      if (this.dom.motorNotice) {
        this.dom.motorNotice.hidden = false;
        this.dom.motorNotice.textContent = err.message || "No se pudo leer el motor.";
      }
    }
  }

  queueCitySearch() {
    clearTimeout(this.motorCityTimer);
    const query = this.dom.motorCity?.value.trim() || "";
    if (query.length < 2) {
      if (this.dom.motorCityList) {
        this.dom.motorCityList.hidden = true;
        this.dom.motorCityList.replaceChildren();
      }
      this.dom.motorCity?.setAttribute("aria-expanded", "false");
      return;
    }
    this.motorCityTimer = setTimeout(() => this.searchCities(query), 220);
  }

  async searchCities(query) {
    const client = this.clientForHost(this.seoHost);
    if (!client?.id) return;
    const seq = ++this.motorCitySeq;
    try {
      const qs = new URLSearchParams({ action: "locations", proyecto_id: client.id, q: query });
      const data = await this.motorRequest(`./api/compile_growth_plan.php?${qs}`, {
        headers: { Accept: "application/json" },
      });
      if (seq !== this.motorCitySeq) return;
      this.renderCityMatches(data.matches || []);
    } catch (err) {
      if (seq !== this.motorCitySeq) return;
      if (this.dom.motorCityList) this.dom.motorCityList.hidden = true;
      this.showToast(err.message || "No se pudieron leer las ciudades");
    }
  }

  renderCityMatches(matches) {
    const list = this.dom.motorCityList;
    if (!list) return;
    list.replaceChildren();
    if (!matches.length) {
      list.hidden = true;
      this.dom.motorCity?.setAttribute("aria-expanded", "false");
      return;
    }
    matches.forEach((match) => {
      const item = document.createElement("li");
      const btn = document.createElement("button");
      btn.type = "button";
      btn.textContent = match.label || match.location_name;
      btn.addEventListener("mousedown", (e) => {
        e.preventDefault();
        this.motorLocationCode = Number(match.location_code) || 0;
        this.motorLocationName = btn.textContent;
        this.dom.motorCity.value = this.motorLocationName;
        list.hidden = true;
        this.dom.motorCity.setAttribute("aria-expanded", "false");
      });
      item.appendChild(btn);
      list.appendChild(item);
    });
    list.hidden = false;
    this.dom.motorCity?.setAttribute("aria-expanded", "true");
  }

  async runMotor(force) {
    if (this.motorBusy) return;
    const client = this.clientForHost(this.seoHost);
    if (!client?.id) return;
    const url = this.dom.motorUrl?.value || "";
    const keyword = this.dom.motorKeyword?.value.trim() || "";
    if (!url || keyword.length < 2 || !this.motorLocationCode) {
      this.showToast("Completá URL, keyword y una ciudad del listado.");
      return;
    }
    this.motorBusy = true;
    this.paintMotor();
    if (this.dom.motorNotice) {
      this.dom.motorNotice.hidden = false;
      this.dom.motorNotice.textContent = force
        ? "Actualizando contra DataForSEO. Puede tardar cerca de un minuto."
        : "Ejecutando diagnóstico. Si la caché de 7 días sigue vigente, no se vuelve a cobrar.";
    }
    try {
      const data = await this.motorRequest("./api/compile_growth_plan.php", {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({
          action: "run",
          proyecto_id: client.id,
          url_objetivo: url,
          keyword,
          location_code: this.motorLocationCode,
          force: !!force,
        }),
      });
      this.motorPlan = data.plan || null;
      this.motorCosts = data.costs || this.motorCosts;
      this.motorTaskSig = "";
      this.motorTableSig = "";
      this.motorBusy = false;
      this.paintMotor();
      if (this.dom.motorNotice) {
        const warnings = data.plan?.warnings || [];
        if (warnings.length) {
          this.dom.motorNotice.hidden = false;
          this.dom.motorNotice.textContent = warnings.join(" ");
        } else {
          this.dom.motorNotice.hidden = true;
        }
      }
      this.showToast(data.fromCache || Number(data.chargedUsd) === 0
        ? "Diagnóstico en caché, sin cargo nuevo."
        : "Diagnóstico listo.");
    } catch (err) {
      this.motorBusy = false;
      this.paintMotor();
      if (this.dom.motorNotice) {
        this.dom.motorNotice.hidden = false;
        this.dom.motorNotice.textContent = err.message || "El diagnóstico no se pudo completar.";
      }
      this.showToast(err.message || "El diagnóstico no se pudo completar.");
    }
  }

  async motorSetTask(taskId, applied) {
    const client = this.clientForHost(this.seoHost);
    if (!client?.id || !this.motorPlan) return;
    const previous = this.motorPlan.tasks.map((task) => ({ ...task }));
    try {
      const data = await this.motorRequest("./api/compile_growth_plan.php", {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({
          action: "task",
          proyecto_id: client.id,
          host: this.seoHost,
          task_id: taskId,
          estado: applied ? "aplicado" : "pendiente",
        }),
      });
      this.motorPlan = data.plan;
      this.motorTaskSig = "";
      this.paintMotorTasks(this.motorPlan);
    } catch (err) {
      this.motorPlan = { ...this.motorPlan, tasks: previous };
      this.motorTaskSig = "";
      this.paintMotorTasks(this.motorPlan);
      this.showToast(err.message || "No se guardó el estado");
    }
  }

  sprintRows(insights) {
    const cambios = insights?.cambios || [];
    const acciones = Array.isArray(insights?.top_acciones) && insights.top_acciones.length
      ? insights.top_acciones
      : cambios.slice(0, 7).map((c) => ({
          id: c.findingId || c.key || "",
          titulo: c.titulo || "",
          layer: c.layer || "",
          layerLabel: c.layerLabel || "",
          fuentes: c.fuentes || [],
          fuentesLabel: c.fuentesLabel || "",
          categoria: "",
          impacto: c.impacto || "medio",
          archivo: c.archivo || "",
          url: c.url || "",
          evidencia: c.porque || "",
          accion: "",
          cursor_spec: c.cursorSpec || "",
        }));
    return acciones.slice(0, 7).map((accion) => {
      const id = String(accion.id || "");
      let idx = cambios.findIndex((c) => id && (c.findingId === id || c.key === id));
      if (idx < 0 && accion.titulo) idx = cambios.findIndex((c) => c.titulo === accion.titulo);
      const c = idx >= 0 ? cambios[idx] : {
        titulo: accion.titulo || "",
        impacto: accion.impacto || "medio",
        porque: "",
        findingId: id,
        status: "",
        url: accion.url || "",
        archivo: accion.archivo || "",
        layer: accion.layer || "",
        layerLabel: accion.layerLabel || "",
        fuentes: accion.fuentes || [],
        fuentesLabel: accion.fuentesLabel || "",
        cursorSpec: accion.cursor_spec || "",
      };
      return { c, idx, accion };
    });
  }

  paintVerdict(status, audit) {
    const plan = this.dom.badgePlan;
    if (plan) {
      const when = audit?.generatedAt ? SeoAuditModule.fmtStampShort(audit.generatedAt) : "";
      if (!audit?.ready) {
        plan.textContent = "Plan sin generar";
        plan.className = "seo-badge";
      } else if (audit.stale) {
        plan.textContent = when ? `Desactualizado · ${when}` : "Desactualizado";
        plan.className = "seo-badge is-warn";
      } else {
        plan.textContent = when ? `Al día · ${when}` : "Al día";
        plan.className = "seo-badge is-ok";
      }
    }
    const board = status?.board || {};
    const first = Array.isArray(board.serp) ? board.serp[0] : null;
    if (this.dom.badgeSerp) {
      if (!first) {
        this.dom.badgeSerp.hidden = true;
      } else {
        this.dom.badgeSerp.hidden = false;
        this.dom.badgeSerp.textContent = first.position
          ? `Competencia #${first.position}`
          : "Competencia sin ranking";
      }
    }
    if (this.dom.badgeGeo) {
      const cited = (board.serp || []).some((row) => row?.aiOverview?.cited);
      const present = (board.serp || []).some((row) => row?.aiOverview?.present);
      this.dom.badgeGeo.hidden = !cited && !present;
      this.dom.badgeGeo.textContent = cited ? "La IA cita el sitio" : "La IA no cita el sitio";
    }
    if (this.dom.badgeSprint) {
      const cambios = audit?.insights?.cambios || [];
      const applied = cambios.filter((c) => c.status === "applied" || c.status === "verified").length;
      const total = cambios.length || Number(audit?.coverage?.sprintCount || (audit?.insights?.top_acciones || []).length || 0);
      this.dom.badgeSprint.textContent = `Plan de Mejoras (${applied} de ${total} aplicadas)`;
    }
  }

  paintCursorFiles(insights) {
    const list = this.dom.cursorFiles;
    if (!list) return;
    list.replaceChildren();
    (insights?.cambios_cursor || []).forEach((row) => {
      if (!row?.archivo) return;
      const li = document.createElement("li");
      if (row.url) {
        const a = document.createElement("a");
        a.href = row.url;
        a.target = "_blank";
        a.rel = "noopener";
        a.textContent = row.archivo;
        li.appendChild(a);
      } else {
        li.textContent = row.archivo;
      }
      list.appendChild(li);
    });
  }

  syncPromptBox() {
    const box = this.dom.cursorAuditPrompt;
    const btn = this.dom.btnPromptToggle;
    if (box) box.hidden = !this.promptOpen;
    if (btn) {
      btn.setAttribute("aria-expanded", this.promptOpen ? "true" : "false");
      btn.textContent = this.promptOpen ? "Ocultar Info de Oro" : "Inspeccionar Info de Oro";
    }
  }

  async toggleSinglePageMode() {
    const host = this.seoHost;
    if (!host || this.auditBusy) return;
    const status = this.auditData.get(host);
    const current = Boolean(status?.singlePage ?? status?.board?.host?.singlePage);
    const next = !current;
    if (this.dom.btnSinglePageToggle) this.dom.btnSinglePageToggle.disabled = true;
    try {
      await GscModule.saveConfig({ host, singlePage: next });
      await this.refreshAuditStatus();
      this.showToast(
        next
          ? "Modo One-Page activado · Info de Oro prohíbe landings extra"
          : "Modo Multi-página activado · Info de Oro permite rutas internas"
      );
    } catch (err) {
      this.showToast(err.message || "No se pudo actualizar el modo de arquitectura", 4000);
    } finally {
      if (this.dom.btnSinglePageToggle) this.dom.btnSinglePageToggle.disabled = false;
    }
  }

  togglePrompt() {
    this.promptOpen = !this.promptOpen;
    this.syncPromptBox();
  }

  syncAuditFocusButtons() {
    if (!this.dom.auditFocusToggle) return;
    const status = this.seoHost ? this.auditData.get(this.seoHost) : null;
    const modes = status?.availableModes || {};
    this.dom.auditFocusToggle.querySelectorAll("[data-audit-focus]").forEach((btn) => {
      const mode = btn.dataset.auditFocus;
      const active = mode === this.auditFocus;
      btn.classList.toggle("is-active", active);
      btn.classList.toggle("has-cache", Boolean(modes[mode]));
      btn.setAttribute("aria-checked", active ? "true" : "false");
    });
  }

  renderCursorAudit() {
    this.syncAuditFocusButtons();
    const host = this.seoHost;
    const seo = host ? SeoStore.get(host) : null;
    const panel = this.dom.cursorAuditPanel;
    const known = host ? this.auditData.get(host) : null;
    if (!host || (!seo?.totals && !known)) {
      panel.hidden = true;
      return;
    }
    panel.hidden = false;
    panel.classList.toggle("is-busy", this.auditBusy);

    const status = this.auditData.get(host);
    const dom = status?.dom || {};
    const repo = status?.repo || {};
    const audit = status?.audit || {};
    const done = Number(dom.done || 0);
    const total = Number(dom.total || seo.pages?.length || 0);
    const pct = total > 0 ? Math.round((done / Math.max(total, 1)) * 100) : Number(dom.pct || 0);

    const showProgress = this.auditBusy || (Boolean(status) && !dom.complete && total > done);
    this.dom.cursorAuditProgress.hidden = !showProgress;
    this.dom.cursorAuditBar.style.width = `${Math.min(100, pct)}%`;
    this.paintVerdict(status, audit);

    const parts = [];
    if (status?.error) {
      parts.push(status.error);
    } else if (!status) {
      parts.push("Cargando progreso…");
    } else {
      parts.push(`HTML ${done}/${total || "—"}`);
      if (repo.configured) {
        const sha = String(audit.commitSha || repo.commitSha || "");
        const short = sha ? `@${sha.slice(0, 7)}` : "";
        parts.push(repo.ready ? `Repo ${repo.slug || "listo"}${short}` : "Repo pendiente");
      } else {
        parts.push("Sin repo (opcional)");
      }
      if (audit.ready) {
        parts.push(audit.stale ? "Análisis desactualizado" : "Análisis listo");
      }
    }
    this.dom.cursorAuditStatus.textContent = parts.join(" · ");
    const coverage = status?.coverage || audit.coverage?.sources || {};
    const freshness = status?.freshness || {};
    const sourceLabels = [
      ["gsc", "Search Console"],
      ["ga4", "Analytics"],
      ["psi", "PageSpeed"],
      ["dom", "HTML"],
      ["repo", "Repo"],
      ["keywords", "Keywords"],
      ["gbp", "Google Maps"],
      ["plan", "Plan"],
    ];
    const coverageEl = this.dom.cursorAuditCoverage;
    if (coverageEl) {
    coverageEl.hidden = !status || status.error;
    coverageEl.replaceChildren();
    if (!coverageEl.hidden) {
      sourceLabels.forEach(([key, label]) => {
        const chip = document.createElement("span");
        const fr = freshness[key] || {};
        const gbpLive = key === "gbp" && Boolean(this.gbpData.get(this.seoHost)?.gbp?.ok);
        const on = Boolean(
          coverage[key]
          || (key === "keywordsAi" && (audit.keywordsAi?.insights || audit.insights?.keywords))
          || (key === "plan" && audit.ready)
          || gbpLive
        );
        const state = fr.state || (on ? "fresh" : "missing");
        chip.className = on ? `is-on is-${state}` : "is-off";
        let ageBit = "";
        if (key === "dom" && fr.done != null) {
          ageBit = ` ${fr.done}/${fr.total || "—"}`;
          if (fr.newestUrlAt) ageBit += ` · ${SeoAuditModule.fmtStampShort(fr.newestUrlAt)}`;
        } else if (key === "repo" && fr.commitSha) {
          ageBit = ` @${String(fr.commitSha).slice(0, 7)}`;
          if (fr.updatedAt) ageBit += ` · ${SeoAuditModule.fmtStampShort(fr.updatedAt)}`;
        } else if (key === "gsc" && fr.isPartialRadar) {
          ageBit = ` parcial · ${SeoAuditModule.fmtStampShort(fr.radarRefreshedAt || fr.updatedAt)}`;
        } else if (fr.updatedAt) {
          ageBit = ` · ${SeoAuditModule.fmtStampShort(fr.updatedAt)}`;
        } else if (key === "keywordsAi" && (audit.keywordsAi?.generatedAt || fr.aiGeneratedAt)) {
          ageBit = ` · ${SeoAuditModule.fmtStampShort(audit.keywordsAi?.generatedAt || fr.aiGeneratedAt)}`;
        } else if (key === "plan" && audit.generatedAt) {
          ageBit = ` · ${SeoAuditModule.fmtStampShort(audit.generatedAt)}`;
        }
        chip.textContent = `${on ? "✓" : "○"} ${label}${ageBit}`;
        const tipParts = [label];
        if (fr.updatedAt) tipParts.push(SeoAuditModule.fmtStamp(fr.updatedAt));
        if (fr.fullFetchedAt) tipParts.push(`completo ${SeoAuditModule.fmtStamp(fr.fullFetchedAt)}`);
        if (fr.radarRefreshedAt) tipParts.push(`radar ${SeoAuditModule.fmtStamp(fr.radarRefreshedAt)}`);
        if (state && state !== "missing") tipParts.push(state);
        chip.title = tipParts.join(" · ");
        coverageEl.appendChild(chip);
      });
      if (coverage.ga4 && !coverage.keyEvents) {
        const chip = document.createElement("span");
        chip.className = "is-off";
        chip.textContent = "Sin contactos medidos";
        coverageEl.appendChild(chip);
      }
    }
    }
    const counts = status?.findingCounts || {};
    const countEl = this.dom.cursorAuditCounts;
    const integralMeta = repo.configured
      ? `Un plan integral para subir de nivel: Search Console, keywords, Analytics, Maps, velocidad, HTML y ${repo.slug || "el repo"}.`
      : "Un plan integral para subir de nivel: Search Console, keywords, Analytics, Maps, velocidad y HTML. El repo se suma desde la ficha del cliente.";
    if (!countEl) {
      this.dom.cursorAuditMeta.textContent = integralMeta;
    } else {
    const countLabels = [
      ["index", "Indexación"],
      ["demand", "Demanda"],
      ["onpage", "Página"],
      ["conversion", "Contactos"],
      ["speed", "Velocidad"],
      ["local", "Local"],
      ["code", "Código"],
    ];
    const countBits = countLabels
      .filter(([key]) => Number(counts[key] || 0) > 0)
      .map(([key, label]) => `${label} ${counts[key]}`);
    countEl.hidden = countBits.length === 0;
    countEl.textContent = countBits.length
      ? `${counts.total || countBits.length} hallazgos · ${countBits.join(" · ")}`
      : "";
    this.dom.cursorAuditMeta.textContent = integralMeta;
    }
    if (Number(counts.index || 0) > 0) {
      this.dom.cursorAuditMeta.textContent += " La indexación de páginas públicas va primera. Login, gracias, admin y carrito no se tocan.";
    }
    if (!coverage.ga4 && status?.gaMessage) {
      this.dom.cursorAuditMeta.textContent += ` Analytics: ${status.gaMessage}`;
    }
    if (audit.codeUnchanged) {
      this.dom.cursorAuditMeta.textContent += " El repo sigue en el mismo commit y el HTML leído no cambió: el plan anterior sigue vigente.";
    } else if (audit.codeChanged && audit.commitSha) {
      this.dom.cursorAuditMeta.textContent += ` Plan armado sobre el commit ${String(audit.commitSha).slice(0, 7)}.`;
    }

    const canGenerate = Boolean(status?.canGenerate) && !this.auditBusy;
    const isSinglePage = Boolean(status?.singlePage ?? status?.board?.host?.singlePage);
    if (this.dom.btnSinglePageToggle) {
      this.dom.btnSinglePageToggle.classList.toggle("is-active", isSinglePage);
      this.dom.btnSinglePageToggle.setAttribute("aria-pressed", isSinglePage ? "true" : "false");
    }
    if (this.dom.singlePageToggleLabel) {
      this.dom.singlePageToggleLabel.textContent = isSinglePage ? "One-Page · Solo Index (Activo)" : "One-Page · Solo Index";
    }
    this.dom.btnAuditBatch.disabled = this.auditBusy || (status && !status.siteReady);
    this.dom.btnAuditBatch.textContent = this.auditBusy
      ? "Leyendo…"
      : dom.complete
        ? "Releer HTML"
        : done > 0
          ? "Completar HTML"
          : "Leer HTML";
    this.dom.btnAuditGenerate.hidden = false;
    this.dom.btnAuditGenerate.disabled = !canGenerate && !(audit.ready && audit.stale);
    this.dom.btnAuditGenerate.textContent = this.auditBusy
      ? "Sintetizando…"
      : audit.ready && !audit.stale
        ? "Refrescar Veredicto IA"
        : "Veredicto IA";
    if (this.dom.btnAuditNext) {
      this.dom.btnAuditNext.hidden = true;
    }
    if (this.dom.cursorAuditScore) {
      this.dom.cursorAuditScore.hidden = true;
    }

    const insights = audit.insights;
    const goldenPayload = String(insights?.goldenInfo || insights?.cursorPrompt || status?.goldenInfo || "").trim();
    const result = this.dom.cursorAuditResult;
    if (!insights && !goldenPayload) {
      result.hidden = true;
      this.dom.cursorAuditSummary.textContent = status?.siteReady
        ? "Sincronizá el sitio o leé el HTML al menos una vez para ensamblar la Info de Oro verificada."
        : "Sincronizá Search Console para ensamblar la telemetría de este dominio.";
      this.dom.cursorAuditChanges.innerHTML = "";
      this.dom.cursorAuditPrompt.value = "";
      this.paintCursorFiles(null);
      this.renderEvidence();
      if (this.dom.btnAuditVerify) this.dom.btnAuditVerify.hidden = true;
      return;
    }

    result.hidden = false;
    this.dom.cursorAuditPrompt.value = goldenPayload;
    this.syncPromptBox();
    this.dom.btnAuditCopy.disabled = !goldenPayload;

    if (!insights) {
      const flags = this.sourceFlags(host);
      const activeApis = ["gsc", "ga4", "serp", "maps", "psi", "gemini"].filter((k) => flags[k]?.on).length;
      const serpFirst = status?.board?.serp?.[0];
      const serpBit = serpFirst
        ? `SERP «${serpFirst.keyword}» (${serpFirst.locationLabel || "Chile"}): ${serpFirst.position ? `#${serpFirst.position}` : ">20"}`
        : "SERP DataForSEO pendiente de medir";
      const archBit = isSinglePage ? "Arquitectura: One-Page estricta (solo index.html)." : "Arquitectura: Multi-página.";
      this.dom.cursorAuditSummary.textContent = `Info de Oro ensamblada en vivo con ${activeApis}/6 nodos conectados · ${serpBit}.\n${archBit} Lista para copiar y pegar directamente en Antigravity.`;
      this.dom.cursorAuditChanges.innerHTML = "";
      this.paintCursorFiles(null);
      this.renderEvidence();
      this.paintSourceBar();
      return;
    }
    const narrative = audit.narrative || "";
    let summaryText = insights.diagnostico_ejecutivo || insights.resumenSimple || "";
    if (narrative === "fallback") {
      summaryText = `${summaryText}${summaryText ? "\n\n" : ""}Redacción base: el plan sale de los hallazgos.`;
      this.dom.cursorAuditSummary.title = "Redacción base";
    } else {
      this.dom.cursorAuditSummary.removeAttribute("title");
    }
    delete this.dom.cursorAuditSummary.dataset.model;
    if (insights.veredicto === "mantener") {
      summaryText = `Veredicto: mantener.${summaryText ? `\n${summaryText}` : ""}`;
    }
    // Lectura de keywords integrada: reemplaza al viejo botón "Keywords IA".
    const kwReading = (insights.lectura_keywords || []).slice(0, 6).map((k) => `· ${k.tipo}: “${k.query}” — ${k.lectura}`);
    if (kwReading.length) summaryText += `${summaryText ? "\n\n" : ""}Keywords\n${kwReading.join("\n")}`;
    this.dom.cursorAuditSummary.textContent = summaryText;
    this.dom.cursorAuditPrompt.value = goldenPayload;
    this.syncPromptBox();
    this.dom.btnAuditCopy.disabled = !goldenPayload;
    // Cuenta desde store y desde los checks visibles: el botón no puede quedar “muerto”.
    const appliedFromStore = (status?.applied || audit.applied || []).filter(
      (x) => x.status === "applied" || x.status === "verified"
    ).length;
    const appliedFromCambios = (insights.cambios || []).filter(
      (c) => c.status === "applied" || c.status === "verified"
    ).length;
    const appliedPending = (status?.applied || audit.applied || []).filter((x) => x.status === "applied").length
      + (insights.cambios || []).filter((c) => c.status === "applied").length;
    const appliedCount = Math.max(appliedFromStore, appliedFromCambios);
    const totalCambios = this.sprintRows(insights).length;
    if (this.dom.sprintFoldSummary) {
      this.dom.sprintFoldSummary.textContent = `Checklist de tareas (${appliedCount} de ${totalCambios} aplicadas) — clic para desplegar`;
    }
    if (this.dom.btnAuditVerify) {
      this.dom.btnAuditVerify.hidden = !audit.ready;
      this.dom.btnAuditVerify.disabled = this.auditBusy;
      this.dom.btnAuditVerify.textContent = this.auditBusy
        ? "Verificando…"
        : appliedPending > 0
          ? "Verificar mejoras"
          : appliedCount > 0
            ? "Verificar de nuevo"
            : "Verificar mejoras";
      this.dom.btnAuditVerify.title = "Relee el HTML de todas las mejoras del plan y marca las que ya no están";
    }

    const list = this.dom.cursorAuditChanges;
    list.innerHTML = "";
    this.sprintRows(insights).forEach(({ c, idx, accion }) => {
      const statusKey = c.status || "";
      const done = statusKey === "applied" || statusKey === "verified";
      const li = document.createElement("li");
      li.className = `kw-action is-${c.impacto || "medio"}${done ? ` is-${statusKey}` : ""}`;
      li.dataset.cambioIndex = String(idx);
      li.dataset.findingId = String(accion.id || c.findingId || c.key || "");

      const checkLabel = document.createElement("label");
      checkLabel.className = "kw-action__check";
      const check = document.createElement("input");
      check.type = "checkbox";
      check.checked = done;
      check.disabled = this.auditBusy || !li.dataset.findingId;
      check.dataset.act = "cambio-check";
      check.setAttribute("aria-label", "Marcar acción como hecha");
      const checkText = document.createElement("span");
      checkText.className = "visually-hidden";
      checkText.textContent = statusKey === "verified" ? "Comprobado" : done ? "Hecho" : "Pendiente";
      checkLabel.append(check, checkText);

      const strong = document.createElement("strong");
      strong.textContent = c.titulo || accion.titulo || "";

      const layerKey = String(accion.layer || c.layer || "").toLowerCase();
      const layerMap = { tecnica: "Técnica", competitiva: "Competitiva", comercial: "Comercial" };
      const layerText = accion.layerLabel || c.layerLabel || layerMap[layerKey] || "";
      const sourcesArr = Array.isArray(accion.fuentes) && accion.fuentes.length
        ? accion.fuentes
        : (Array.isArray(c.fuentes) ? c.fuentes : []);
      const sourcesText = accion.fuentesLabel || c.fuentesLabel || sourcesArr.join(" + ");

      const tags = document.createElement("div");
      tags.className = "kw-action__tags";
      if (layerText) {
        const layerTag = document.createElement("span");
        layerTag.className = `kw-layer kw-layer--${layerMap[layerKey] ? layerKey : "competitiva"}`;
        layerTag.textContent = layerText;
        tags.appendChild(layerTag);
      }
      if (sourcesText) {
        const srcTag = document.createElement("span");
        srcTag.className = "kw-sources";
        srcTag.textContent = sourcesText;
        tags.appendChild(srcTag);
      }
      if (accion.categoria) {
        const cat = document.createElement("span");
        cat.className = `seo-tag is-cat is-${accion.categoria}`;
        cat.textContent = accion.categoria;
        tags.appendChild(cat);
      }
      const impact = document.createElement("span");
      impact.className = `seo-tag${(accion.impacto || c.impacto) === "alto" ? " is-up" : ""}`;
      impact.textContent = accion.impacto || c.impacto || "medio";
      tags.appendChild(impact);
      if (statusKey === "verified") {
        const verified = document.createElement("span");
        verified.className = "seo-tag is-up";
        const vAt = Number(c.verifiedAt || 0);
        verified.textContent = vAt
          ? `Comprobado ${SeoAuditModule.fmtStampShort(vAt)}`
          : "Comprobado";
        if (vAt) verified.title = SeoAuditModule.fmtStamp(vAt);
        tags.appendChild(verified);
      } else if (statusKey === "applied") {
        const pending = document.createElement("span");
        pending.className = "seo-tag";
        const aAt = Number(c.appliedAt || 0);
        const manualHint = /google|maps|gbp|fotograf|photo|reseñ|business profile|ficha/i.test(
          `${c.titulo || ""} ${c.url || ""} ${c.archivo || ""}`
        ) || (!c.url && !c.archivo);
        pending.textContent = manualHint
          ? "Manual · sin auto-check"
          : aAt
            ? `Hecho ${SeoAuditModule.fmtStampShort(aAt)}`
            : "Pendiente verificar";
        if (aAt) pending.title = SeoAuditModule.fmtStamp(aAt);
        tags.appendChild(pending);
      }
      // Rastreo Google pendiente: lastCrawl anterior a verified/applied.
      const crawlPending = (() => {
        if (!c.url || !seo?.pages) return false;
        const page = seo.pages.find((p) => p.url === c.url || GscModule.pagePath(p.url) === GscModule.pagePath(c.url));
        const lastCrawl = page?.indexStatus?.lastCrawl || page?.lastCrawl || "";
        const crawlTs = lastCrawl ? Date.parse(lastCrawl) / 1000 : 0;
        const markAt = Number(c.verifiedAt || c.appliedAt || 0);
        return markAt > 0 && crawlTs > 0 && crawlTs < markAt;
      })();
      if (crawlPending) {
        const crawl = document.createElement("button");
        crawl.type = "button";
        crawl.className = "seo-tag is-push cursor-audit__crawl-btn";
        crawl.textContent = "Pendiente rastreo Google";
        crawl.title = "El HTML ya cambió pero Google aún no volvió a rastrear. Pedí inspección.";
        crawl.addEventListener("click", async (ev) => {
          ev.preventDefault();
          ev.stopPropagation();
          try {
            await GscModule.indexUrls({ host, urls: [c.url] });
            this.showToast("Solicitud de indexación enviada");
          } catch (err) {
            this.showToast(err.message || "No se pudo pedir indexación", 4200);
          }
        });
        tags.appendChild(crawl);
      }
      const line = document.createElement("div");
      line.className = "kw-action__line";
      const metaPills = document.createElement("div");
      metaPills.className = "kw-action__line-meta";
      if (layerText) {
        const layerPill = document.createElement("span");
        layerPill.className = `kw-layer kw-layer--${layerMap[layerKey] ? layerKey : "competitiva"}`;
        layerPill.textContent = layerText;
        metaPills.appendChild(layerPill);
      }
      if (sourcesText) {
        const srcPill = document.createElement("span");
        srcPill.className = "kw-sources";
        srcPill.textContent = sourcesText;
        metaPills.appendChild(srcPill);
      }
      const targetFile = String(c.archivo || accion.archivo || "");
      const fileName = targetFile.split(/[/\\]/).pop();
      const fileBadge = document.createElement("span");
      fileBadge.className = "seo-tag kw-action__file";
      if (fileName) {
        fileBadge.textContent = fileName;
        metaPills.appendChild(fileBadge);
      }
      const tools = document.createElement("div");
      tools.className = "kw-action__tools";
      const copyBtn = document.createElement("button");
      copyBtn.type = "button";
      copyBtn.className = "btn btn--neon btn--sm";
      copyBtn.dataset.act = "copy-cambio";
      copyBtn.textContent = "Copiar para Cursor";
      tools.appendChild(copyBtn);
      line.append(checkLabel, strong);
      if (metaPills.childNodes.length) line.appendChild(metaPills);
      line.appendChild(tools);

      const cursorSpec = String(accion.cursor_spec || accion.cursorSpec || c.cursorSpec || "").trim();
      const targetUrl = String(c.url || accion.url || "");
      const singlePrompt = [
        `# Tarea para Cursor — ${host}`,
        `Acción: ${c.titulo || accion.titulo || ""}`,
        layerText ? `Capa estratégica: ${layerText}${sourcesText ? ` (${sourcesText})` : ""}` : "",
        targetFile ? `Archivo objetivo: ${targetFile}` : "",
        targetUrl ? `URL objetivo: ${targetUrl}` : "",
        (accion.evidencia || c.porque) ? `Evidencia: ${accion.evidencia || c.porque}` : "",
        accion.accion ? `Objetivo: ${accion.accion}` : "",
        cursorSpec ? `Especificación técnica:\n${cursorSpec}` : "",
        "Stack obligatorio: HTML5 semántico (jerarquía H1-H3 estricta), CSS3 nativo mobile-first, Vanilla JS modular sin dependencias y PHP puro. Prohibido plugins WP, React o librerías pesadas.",
      ].filter(Boolean).join("\n");
      li.dataset.cursorSpec = singlePrompt;

      const more = document.createElement("details");
      more.className = "kw-action__more";
      const summary = document.createElement("summary");
      summary.textContent = "Detalle";
      const moreBody = document.createElement("div");
      moreBody.className = "kw-action__more-body";
      if (tags.childNodes.length) moreBody.appendChild(tags);
      const evidence = accion.evidencia || c.porque || "";
      if (evidence) {
        const p = document.createElement("p");
        p.className = "kw-action__detail";
        p.textContent = evidence;
        moreBody.appendChild(p);
      }
      if (accion.accion) {
        const act = document.createElement("p");
        act.className = "kw-action__action";
        act.textContent = accion.accion;
        moreBody.appendChild(act);
      }
      if (cursorSpec && cursorSpec !== accion.accion) {
        const specEl = document.createElement("pre");
        specEl.className = "kw-action__spec";
        specEl.textContent = cursorSpec;
        moreBody.appendChild(specEl);
      }
      const foot = document.createElement("div");
      foot.className = "kw-action__foot";
      if (targetUrl) {
        const a = document.createElement("a");
        a.className = "kw__page";
        a.href = targetUrl;
        a.target = "_blank";
        a.rel = "noopener";
        a.textContent = GscModule.pagePath(targetUrl);
        foot.appendChild(a);
      }
      if (targetFile) {
        const file = document.createElement("span");
        file.className = "seo-tag";
        file.textContent = targetFile;
        foot.appendChild(file);
      }
      if (foot.childNodes.length) moreBody.appendChild(foot);
      const verify = document.createElement("button");
      verify.type = "button";
      verify.className = "btn btn--ghost btn--sm";
      verify.dataset.act = "verify-cambio";
      verify.textContent = "Verificar mejoras";
      moreBody.appendChild(verify);
      more.append(summary, moreBody);
      li.append(line, more);
      list.appendChild(li);
    });
    this.paintCursorFiles(insights);
    this.renderEvidence();
    this.paintSourceBar();
  }

  handleCambioClick(e) {
    const copy = e.target.closest("[data-act='copy-cambio']");
    if (copy) {
      const li = copy.closest("li");
      let text = li?.dataset.cursorSpec || "";
      if (!text) {
        const title = li?.querySelector("strong")?.textContent || "";
        const file = li?.querySelector(".kw-action__file")?.textContent || "";
        const detail = li?.querySelector(".kw-action__detail")?.textContent || "";
        const action = li?.querySelector(".kw-action__action")?.textContent || "";
        text = [title, detail, action, file ? `Archivo: ${file}` : ""].filter(Boolean).join("\n");
      }
      if (!text || !navigator.clipboard) return;
      navigator.clipboard.writeText(text).then(
        () => this.showToast("Especificación copiada para Cursor"),
        () => this.showToast("No se pudo copiar", 3200)
      );
      return;
    }
    const verify = e.target.closest("[data-act='verify-cambio']");
    if (verify) {
      if (this.dom.btnAuditVerify?.disabled) {
        this.showToast("La verificación no está disponible todavía");
        return;
      }
      this.dom.btnAuditVerify?.click();
    }
  }

  async handleCambioCheck(e) {
    const input = e.target;
    if (!(input instanceof HTMLInputElement) || input.dataset.act !== "cambio-check") return;
    const host = this.seoHost;
    if (!host) return;
    const li = input.closest("li");
    const idx = Number(li?.dataset.cambioIndex ?? -1);
    const status = this.auditData.get(host);
    const findingId = li?.dataset.findingId || "";
    let cambio = idx >= 0 ? status?.audit?.insights?.cambios?.[idx] : null;
    if (!cambio && findingId) {
      cambio = (status?.audit?.insights?.cambios || []).find((row) => row.findingId === findingId || row.key === findingId) || null;
    }
    if (!cambio && findingId) {
      cambio = { findingId, titulo: li.querySelector("strong")?.textContent || findingId, key: findingId };
    }
    if (!cambio) return;
    const key = cambio.key || cambio.findingId || "";
    input.disabled = true;
    try {
      if (input.checked) {
        const data = await SeoAuditModule.markApplied(host, cambio, status?.audit?.commitSha || "");
        cambio.status = "applied";
        cambio.key = data.item?.id || key;
        cambio.appliedAt = data.item?.appliedAt || Date.now() / 1000;
        status.applied = data.items || status.applied;
        li.classList.add("is-applied");
        this.showToast("Mejora marcada como hecha. El próximo plan no la vuelve a pedir.");
      } else {
        const data = await SeoAuditModule.unmarkApplied(host, key || cambio.titulo);
        cambio.status = "";
        cambio.appliedAt = 0;
        cambio.verifiedAt = 0;
        status.applied = data.items || [];
        li.classList.remove("is-applied", "is-verified");
        this.showToast("Check quitado");
      }
      const stored = status.audit?.insights?.cambios;
      if (Array.isArray(stored) && !stored.includes(cambio)) stored.push(cambio);
      this.auditData.set(host, status);
      this.renderCursorAudit();
    } catch (err) {
      input.checked = !input.checked;
      this.showToast(err.message || "No se pudo guardar el check", 4500);
    } finally {
      input.disabled = false;
    }
  }

  cambioIsManual(cambio) {
    const blob = `${cambio?.titulo || ""} ${cambio?.archivo || ""} ${cambio?.url || ""} ${cambio?.findingId || ""}`.toLowerCase();
    if (/google business|business profile|google maps|\bgbp\b|ficha de google|fotograf|photo|reseñ|review|maps\.google/.test(blob)) {
      return true;
    }
    return !cambio?.url && !cambio?.archivo;
  }

  planClosure(host) {
    const status = host ? this.auditData.get(host) : null;
    const cambios = status?.audit?.insights?.cambios || [];
    const checkable = cambios.filter((cambio) => !this.cambioIsManual(cambio));
    const verified = checkable.filter((cambio) => cambio.status === "verified").length;
    const pct = checkable.length ? Math.round((verified / checkable.length) * 100) : 0;
    const seo = host ? SeoStore.get(host) : null;
    const period = GscModule.periodOf(seo, "28d");
    const drop = Number(period?.delta?.clicks || 0) <= -5;
    const stale = Boolean(status?.audit?.stale) || drop;
    return {
      pct,
      verified,
      checkable: checkable.length,
      closed: Boolean(status?.audit?.ready) && checkable.length > 0 && pct === 100 && !stale,
      stale,
      drop,
    };
  }

  async verifyAppliedImprovements() {
    const host = this.seoHost;
    if (!host || this.auditBusy) return;
    const current = this.auditData.get(host);
    const cambios = current?.audit?.insights?.cambios || [];
    if (!cambios.length) {
      this.showToast("No hay un plan para verificar", 4200);
      return;
    }
    this.auditBusy = true;
    this.renderCursorAudit();
    try {
      for (const c of cambios) {
        if (this.cambioIsManual(c) || c.status === "verified") continue;
        const already = (current?.applied || []).some(
          (x) => x.id === (c.key || c.findingId) || (c.findingId && x.findingId === c.findingId)
        );
        if (already) continue;
        try {
          const saved = await SeoAuditModule.markApplied(host, c, current?.audit?.commitSha || "");
          current.applied = saved.items || current.applied;
          if (saved.item?.id) c.key = saved.item.id;
          if (saved.item?.findingId) c.findingId = saved.item.findingId;
        } catch {
          /* sigue con lo que haya en store */
        }
      }
      this.auditData.set(host, current);

      const data = await SeoAuditModule.verifyApplied(host);
      const status = await SeoAuditModule.status(host, this.githubRepoForHost(host), this.auditFocus);
      status.applied = data.items || status.applied;
      if (status.audit?.insights?.cambios) {
        status.audit.insights.cambios = status.audit.insights.cambios.map((c) => {
          const hit = (status.applied || []).find(
            (x) => x.id === (c.key || "") || (c.findingId && x.findingId === c.findingId)
              || (c.titulo && x.titulo === c.titulo)
          );
          if (!hit) return c;
          return {
            ...c,
            status: hit.status,
            key: hit.id || c.key,
            findingId: hit.findingId || c.findingId,
            appliedAt: hit.appliedAt || 0,
            verifiedAt: hit.verifiedAt || 0,
          };
        });
      }
      this.auditData.set(host, status);
      const closure = this.planClosure(host);
      if (closure.closed) {
        this.showToast("Sitio al 100% de este plan");
        return;
      }
      const verified = Number(data.autoVerified || 0);
      const pending = Number(data.pending || 0);
      const manual = Number(data.manual || 0);
      const repaired = Number(data.repaired || 0);
      if (data.note) {
        this.showToast(data.note, 7200);
      } else if (verified > 0 && pending === 0) {
        this.showToast(`Listo: ${verified} mejora${verified === 1 ? "" : "s"} comprobada${verified === 1 ? "" : "s"} en el HTML`);
      } else if (verified > 0) {
        this.showToast(`${verified} verificada${verified === 1 ? "" : "s"} · ${pending} aún pendiente${pending === 1 ? "" : "s"}`, 6200);
      } else if (manual > 0 && pending === manual) {
        this.showToast("Esas mejoras son manuales/Maps: no se pueden comprobar solas. Desmarcá el check si no las hiciste.", 7200);
      } else if (pending > 0) {
        this.showToast(`Todavía se ve el problema en ${pending} mejora${pending === 1 ? "" : "s"}. Revisá deploy o push.`, 6200);
      } else if (repaired > 0) {
        this.showToast("Se corrigieron comprobaciones sin evidencia", 5200);
      } else {
        this.showToast("Nada pendiente de verificar");
      }
    } catch (err) {
      this.showToast(err.message || "No se pudo verificar", 4500);
    } finally {
      this.auditBusy = false;
      if (this.module === "seo" && host === this.seoHost) this.renderCursorAudit();
    }
  }

  async runAuditBatch({ autoContinue = false } = {}) {
    const host = this.seoHost;
    if (!host || this.auditBusy) return;
    this.auditBusy = true;
    this.auditAutoLoop = autoContinue;
    const restart = Boolean(this.auditData.get(host)?.dom?.complete);
    this.renderCursorAudit();
    try {
      const repo = this.githubRepoForHost(host);
      if (repo) {
        try {
          await SeoAuditModule.repoScan(host, repo, false);
        } catch (err) {
          // El HTML sigue siendo útil aunque falle el repo.
          this.showToast(err.message || "No se pudo leer el repo", 4200);
        }
      }

      let guard = 0;
      let first = true;
      do {
        const batch = await SeoAuditModule.domBatch(host, first && restart);
        first = false;
        const status = await SeoAuditModule.status(host, repo, this.auditFocus);
        this.auditData.set(host, status);
        this.renderCursorAudit();
        if (!batch.partial && batch.complete) break;
        if (!this.auditAutoLoop) break;
        guard += 1;
      } while (guard < 40 && this.seoHost === host && this.auditAutoLoop);

      const finalStatus = this.auditData.get(host);
      if (finalStatus?.dom?.complete) {
        this.showToast("HTML del sitio completo");
      } else if (finalStatus?.dom?.done > 0) {
        this.showToast(`Lote listo · ${finalStatus.dom.done}/${finalStatus.dom.total} páginas`);
      }
    } catch (err) {
      this.showToast(err.message || "No se pudo continuar el lote", 4200);
      try {
        this.auditData.set(host, await SeoAuditModule.status(host, this.githubRepoForHost(host), this.auditFocus));
      } catch {
        /* ignore */
      }
    } finally {
      this.auditBusy = false;
      this.auditAutoLoop = false;
      if (this.module === "seo" && host === this.seoHost) this.renderCursorAudit();
    }
  }

  async generateCursorAudit() {
    const host = this.seoHost;
    if (!host || this.auditBusy) return;
    this.auditBusy = true;
    this.renderCursorAudit();
    try {
      const repo = this.githubRepoForHost(host);
      let scan = null;
      if (repo) {
        try {
          scan = await SeoAuditModule.repoScan(host, repo, false);
        } catch (err) {
          this.showToast(err.message || "No se pudo leer el repo", 4200);
        }
      }
      const prev = this.auditData.get(host);
      if (scan?.commitChanged) {
        const urls = [`https://${host}/`];
        for (const cambio of prev?.audit?.insights?.cambios || []) {
          if (cambio?.url) urls.push(cambio.url);
        }
        try {
          await SeoAuditModule.domTouch(host, urls);
        } catch {
          /* El plan igual cita el código nuevo. */
        }
      }
      const fresh = Boolean(prev?.audit?.ready);
      const data = await SeoAuditModule.cursorAudit(host, fresh, this.auditFocus);
      const status = await SeoAuditModule.status(host, repo, this.auditFocus).catch((err) => {
        if (!data.insights || !prev) throw err;
        // El plan ya está listo aunque falle la lectura auxiliar del tablero.
        return { ...prev };
      });
      if (data.insights) {
        status.audit = {
          ready: true,
          stale: false,
          generatedAt: data.generatedAt,
          model: data.model,
          thinkingLevel: data.thinkingLevel || "",
          narrative: data.narrative || "gemini",
          insights: data.insights,
          keywordsAi: data.keywordsAi || null,
          coverage: data.coverage,
          commitSha: data.commitSha || "",
          codeChanged: Boolean(data.codeChanged),
          codeUnchanged: Boolean(data.codeUnchanged),
          codeNote: data.codeNote || "",
          applied: data.applied || status.applied || [],
        };
        status.applied = data.applied || status.applied || [];
      }
      this.auditData.set(host, status);
      // Sincroniza la lectura de keywords en el panel (ya no hace falta el botón aparte).
      const kwAi = data.keywordsAi || (data.insights?.keywords
        ? { insights: data.insights.keywords, generatedAt: data.generatedAt, model: data.model, basedOn: 0, stale: false }
        : null);
      if (kwAi?.insights) {
        const current = this.kwData.get(host);
        if (current) {
          current.ai = {
            model: kwAi.model || data.model || "",
            generatedAt: kwAi.generatedAt || data.generatedAt || 0,
            basedOn: kwAi.basedOn || current.fetchedAt || 0,
            stale: false,
            insights: kwAi.insights,
          };
        }
      }
      if (data.codeUnchanged) {
        this.showToast(data.codeNote || "El repo no tiene commits nuevos. Hacé push y volvé a generar el plan.", 6800);
      } else if (data.narrative === "fallback") {
        this.showToast("Plan listo con los hallazgos guardados. Gemini no pudo completar la redacción.", 5600);
      } else if (data.codeChanged) {
        const short = String(data.commitSha || "").slice(0, 7);
        this.showToast(short ? `Plan nuevo sobre el commit ${short}` : "Plan nuevo sobre el código actual");
      } else if (kwAi?.insights) {
        this.showToast("Plan de crecimiento listo · keywords incluidas");
      } else {
        this.showToast("Plan de crecimiento listo");
      }
    } catch (err) {
      this.showToast(err.message || "No se pudo generar el plan", 4500);
    } finally {
      this.auditBusy = false;
      if (this.module === "seo" && host === this.seoHost) {
        this.renderCursorAudit();
        this.renderKeywords();
      }
    }
  }

  renderRadiografia() {
    const host = this.seoHost;
    const panel = this.dom.radiografiaPanel;
    if (!panel) return;
    const seo = host ? SeoStore.get(host) : null;
    const fold = document.getElementById("radiografiaFold");
    if (!host || !seo?.totals) {
      panel.hidden = true;
      if (fold) fold.hidden = true;
      return;
    }
    panel.hidden = false;
    if (fold) fold.hidden = false;
    panel.classList.toggle("is-busy", this.radiografiaBusy);

    const status = this.auditData.get(host);
    const meta = status?.radiografia || {};
    const data = this.radiografiaData.get(host);
    const win = data?.windows || meta.windows;
    const bits = [];
    if (win?.start && win?.end) {
      bits.push(`${win.start} → ${win.end} vs semana previa`);
    } else {
      bits.push("7d vs 7d previos (lag GSC −3 días)");
    }
    if (meta.stale) bits.push("desactualizada");
    if (data?.cached) bits.push("caché");
    if (data?.narrative === "fallback") bits.push("redacción base");
    if (meta.generatedAt) bits.push(SeoAuditModule.fmtStampShort(meta.generatedAt) || SeoAuditModule.fmtStamp(meta.generatedAt));
    this.dom.radiografiaMeta.textContent = bits.filter(Boolean).join(" · ");

    const btn = this.dom.btnRadiografiaGenerate;
    if (btn) {
      btn.disabled = this.radiografiaBusy || this.auditBusy || !status?.siteReady;
      btn.textContent = this.radiografiaBusy
        ? "Armando radiografía…"
        : data?.markdown
          ? (meta.stale ? "Actualizar radiografía" : "Regenerar radiografía")
          : "Generar radiografía";
    }

    const hasMd = Boolean(data?.markdown);
    const open = this.radioOpen && hasMd;
    if (this.dom.radiografiaEmpty) this.dom.radiografiaEmpty.hidden = hasMd || open;
    if (this.dom.radiografiaBody) this.dom.radiografiaBody.hidden = !open;
    if (this.dom.radiografiaToggle) this.dom.radiografiaToggle.setAttribute("aria-expanded", open ? "true" : "false");
    if (this.dom.btnRadiografiaCopy) this.dom.btnRadiografiaCopy.disabled = !hasMd || this.radiografiaBusy;
    this.paintRadioLamp(data);

    if (!hasMd) {
      if (this.dom.radiografiaTableWrap) this.dom.radiografiaTableWrap.innerHTML = "";
      if (this.dom.radiografiaChips) this.dom.radiografiaChips.innerHTML = "";
      if (this.dom.radiografiaMarkdown) this.dom.radiografiaMarkdown.textContent = "";
      return;
    }

    const tableWrap = this.dom.radiografiaTableWrap;
    if (tableWrap) {
      tableWrap.innerHTML = "";
      const rows = Array.isArray(data.table) ? data.table : [];
      if (rows.length) {
        const table = document.createElement("table");
        table.className = "seo-table radiografia__table";
        table.innerHTML = "<thead><tr><th>Métrica</th><th>7d anteriores</th><th>Últimos 7d</th><th>Diferencia</th></tr></thead>";
        const tbody = document.createElement("tbody");
        rows.forEach((row) => {
          const tr = document.createElement("tr");
          ["metric", "prev", "now", "diff"].forEach((key) => {
            const td = document.createElement("td");
            td.textContent = String(row?.[key] ?? "—");
            tr.appendChild(td);
          });
          tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        tableWrap.appendChild(table);
      }
    }

    const chips = this.dom.radiografiaChips;
    if (chips) {
      chips.innerHTML = "";
      (data.detectors || []).forEach((d) => {
        if (!d || d.id === "gscLag" || d.id === "positionTrend") return;
        const span = document.createElement("span");
        span.className = `seo-tag${d.severity === "alto" ? " is-up" : ""}`;
        span.textContent = d.title || d.id;
        span.title = d.line || "";
        chips.appendChild(span);
      });
      if (data.deviceScope) {
        const scope = document.createElement("span");
        scope.className = "seo-tag";
        scope.textContent = data.deviceScope === "home" ? "Device: home" : "Device: sitio";
        chips.appendChild(scope);
      }
    }

    this.dom.radiografiaMarkdown.textContent = data.markdown;
    this.paintLivePages(data?.live?.pages || []);
  }

  paintRadioLamp(data) {
    const lamp = this.dom.radiografiaLamp;
    if (!lamp) return;
    const detectors = Array.isArray(data?.detectors) ? data.detectors : [];
    const hard = new Set(["liveHttp", "liveNoindex", "liveCanonical", "liveCta"]);
    const pages = Array.isArray(data?.live?.pages) ? data.live.pages : [];
    const pageAlert = pages.some((page) => {
      const http = Number(page?.http || 0);
      const canonicalOff = page?.canonicalPath && page.canonicalPath !== page.path;
      const lostCta = page?.prevHasCta === true && !page?.hasCta;
      return (http > 0 && http !== 200) || page?.noindex || canonicalOff || lostCta;
    });
    const red = pageAlert || detectors.some((item) => hard.has(item.id) || item.severity === "alto");
    const yellow = !red && detectors.some((item) => item.id !== "gscLag" && item.id !== "positionTrend");
    lamp.dataset.state = !data?.markdown ? "idle" : red ? "bad" : yellow ? "warn" : "ok";
  }

  paintLivePages(pages) {
    const root = this.dom.radiografiaLive;
    if (!root) return;
    root.replaceChildren();
    if (!pages.length) return;
    const table = document.createElement("table");
    table.className = "seo-table";
    table.innerHTML = "<thead><tr><th>URL</th><th>HTTP</th><th>Index</th><th>Canonical</th><th>CTA</th></tr></thead>";
    const body = document.createElement("tbody");
    pages.slice(0, 6).forEach((page) => {
      const tr = document.createElement("tr");
      const http = Number(page.http || 0);
      const cells = [
        page.path || "/",
        http ? String(http) : "—",
        page.noindex ? "noindex" : "index",
        page.canonicalPath && page.canonicalPath !== page.path ? "otra URL" : "ok",
        page.prevHasCta === true && !page.hasCta ? "desapareció" : page.hasCta ? "sí" : "no",
      ];
      cells.forEach((text) => {
        const td = document.createElement("td");
        td.textContent = text;
        tr.appendChild(td);
      });
      body.appendChild(tr);
    });
    table.appendChild(body);
    root.appendChild(table);
  }

  async generateRadiografia() {
    const host = this.seoHost;
    if (!host || this.radiografiaBusy || this.auditBusy) return;
    this.radiografiaBusy = true;
    this.renderRadiografia();
    try {
      const repo = this.githubRepoForHost(host);
      const fresh = Boolean(this.radiografiaData.get(host)?.markdown);
      const data = await SeoAuditModule.radiografia(host, repo, fresh);
      this.radiografiaData.set(host, data);
      const status = this.auditData.get(host) || { host };
      status.radiografia = {
        ready: true,
        stale: false,
        generatedAt: data.generatedAt || Math.floor(Date.now() / 1000),
        narrative: data.narrative || "",
        model: data.model || "",
        windows: data.windows || null,
        detectorCount: Array.isArray(data.detectors) ? data.detectors.length : 0,
      };
      this.auditData.set(host, status);
      if (data.narrative === "fallback") {
        this.showToast("Radiografía lista con redacción base (sin Gemini JSON)", 5200);
      } else if (data.cached) {
        this.showToast("Radiografía desde caché");
      } else {
        this.showToast("Radiografía 7 días lista");
      }
    } catch (err) {
      this.showToast(err.message || "No se pudo armar la radiografía", 4500);
    } finally {
      this.radiografiaBusy = false;
      if (this.module === "seo" && host === this.seoHost) this.renderRadiografia();
    }
  }

  async copyRadiografia() {
    const text = this.dom.radiografiaMarkdown?.textContent || "";
    if (!text) {
      this.showToast("Todavía no hay radiografía");
      return;
    }
    try {
      await navigator.clipboard.writeText(text);
      this.showToast("Radiografía copiada");
    } catch {
      this.showToast("No se pudo copiar", 3500);
    }
  }

  async copyCursorPrompt() {
    const status = this.seoHost ? this.auditData.get(this.seoHost) : null;
    const text = this.dom.cursorAuditPrompt.value || status?.goldenInfo || "";
    if (!text) {
      this.showToast("Todavía no hay Info de Oro ensamblada");
      return;
    }
    try {
      await navigator.clipboard.writeText(text);
    } catch {
      this.dom.cursorAuditPrompt.hidden = false;
      this.dom.cursorAuditPrompt.select();
      document.execCommand("copy");
      this.syncPromptBox();
    }
    const btn = this.dom.btnAuditCopy;
    const previous = btn?.textContent || "";
    if (btn) btn.textContent = "✓ Info de Oro copiada";
    this.showToast("Info de Oro copiada · Pegala en Antigravity");
    if (btn) setTimeout(() => { btn.textContent = previous || "Copiar Info de Oro para Antigravity"; }, 1800);
  }

  async taskFromKeywordAction(index) {
    const host = this.seoHost;
    const action = this.kwData.get(host)?.ai?.insights?.acciones?.[index];
    if (!action) return;
    if (this.tasks.some((t) => !t.doneAt && t.title === action.titulo)) {
      this.showToast("Ya está en tu lista");
      return;
    }
    const client = this.clientForHost(host);
    const queries = action.queries?.length ? `\nQueries: ${action.queries.join(", ")}` : "";
    await this.addTask({
      title: action.titulo,
      clientId: client?.id || "",
      kind: "seo-keyword",
      ref: action.url || "",
      priority: { alto: 3, medio: 2, bajo: 1 }[action.impacto] || 2,
      notes: `${action.detalle || ""}${queries}`.trim().slice(0, 1000),
    });
  }

  async loadSeoRadar() {
    this.seoRadarLoading = true;
    try {
      const res = await fetch("./api/actions.php?action=radar", {
        headers: { Accept: "application/json" },
        cache: "no-store",
      });
      const data = await res.json().catch(() => ({}));
      this.seoRadar = Array.isArray(data.sites) ? data.sites : [];
      this.seoKpiBoard = Array.isArray(data.kpis) ? data.kpis : [];
    } catch {
      this.seoRadar = [];
      this.seoKpiBoard = [];
    } finally {
      this.seoRadarLoading = false;
      this.seoRadarLoaded = true;
      if (this.module === "seo") this.renderSeoRadar();
      if (this.module === "rankrent") this.renderRankRent();
    }
  }

  paintSourceBar() {
    const bar = document.getElementById("sourceBar");
    if (!bar) return;
    const host = this.seoHost;
    const seo = host ? SeoStore.get(host) : null;
    if (!host || !seo?.totals) {
      bar.hidden = true;
      return;
    }
    bar.hidden = false;
    if (!this.toolFlags && !this.toolFlagsLoading) {
      this.toolFlagsLoading = true;
      fetch(`./api/report.php?action=status&_=${Date.now()}`, { headers: { Accept: "application/json" }, cache: "no-store" })
        .then((res) => res.json())
        .then((data) => {
          this.toolFlags = { pdf: Boolean(data?.pdf), gemini: Boolean(data?.gemini) };
          if (typeof data?.gemini === "boolean") this.geminiConfigured = data.gemini;
        })
        .catch(() => {
          this.toolFlags = { pdf: false, gemini: this.geminiConfigured === true };
        })
        .finally(() => {
          this.toolFlagsLoading = false;
          if (this.seoHost === host) {
            this.paintSourceBar();
            if (this.apiInspectorOpen && this.apiInspectorSource === "pdf") this.paintApiInspector("pdf");
          }
        });
    }
    const flags = this.sourceFlags(host);
    const coreKeys = ["gsc", "ga4", "serp", "maps", "psi", "gemini"];
    const activeCount = coreKeys.filter((k) => Boolean(flags[k]?.on)).length;
    if (this.dom.hudApiCount) {
      this.dom.hudApiCount.textContent = `${activeCount}/${coreKeys.length} ACTIVAS`;
      this.dom.hudApiCount.dataset.full = activeCount >= 5 ? "true" : "false";
    }
    bar.querySelectorAll("[data-source]").forEach((chip) => {
      const flag = flags[chip.dataset.source];
      if (!flag) return;
      chip.classList.toggle("is-on", Boolean(flag.on));
      chip.classList.toggle("is-warn", flag.tone === "warn" || flag.tone === "pending");
      chip.classList.toggle("is-off", !flag.on && flag.tone !== "warn" && flag.tone !== "pending");
      const state = chip.querySelector(".source-chip__state");
      if (state) state.textContent = flag.state;
    });
  }

  sourceFlags(host) {
    const seo = host ? SeoStore.get(host) : null;
    const status = host ? this.auditData.get(host) : null;
    const coverage = status?.coverage || status?.audit?.coverage?.sources || {};
    const freshness = status?.freshness || {};
    const board = status?.board || {};
    const gbpPack = this.gbpData.get(host);
    const gbp = gbpPack?.gbp || gbpPack?.raw || gbpPack;
    const gaState = freshness.ga4?.state || "";
    const psiState = freshness.psi?.state || "";
    const serp = board.serp;
    const gaOn = Boolean(coverage.ga4) || (gaState && gaState !== "missing");
    const mapsOn = Boolean(gbp?.linked || gbp?.ok || gbp?.placeId || coverage.gbp);
    const psiOn = Boolean(coverage.psi) || (psiState && psiState !== "missing");
    const serpOn = Array.isArray(serp) && serp.length > 0;
    const serpConfigured = status?.serpConfigured;
    const serpError = status?.serpError || "";

    const gscLabel = seo?.totals
      ? `${GscModule.fmt(seo.totals.clicks || 0)} clics · Pos ${GscModule.pos(seo.totals.position || 0)}`
      : "Conectado";
    const gaSessions = board.ga?.sessions;
    const gaLabel = gaOn
      ? (gaSessions != null
        ? `${GscModule.fmt(gaSessions)} ses · ${coverage.keyEvents ? `${GscModule.fmt(board.ga?.contacts || board.ga?.keyEvents || 0)} conv` : "Sin eventos"}`
        : "Conectado")
      : "Vincular →";
    const firstSerp = serpOn ? serp[0] : null;
    const serpFlag = serpOn
      ? {
          on: true,
          state: `${(firstSerp?.locationLabel || "Chile").split(",")[0]} · ${firstSerp?.position ? `#${firstSerp.position}` : ">20"}`,
          tone: "on",
        }
      : serpError
        ? { on: false, state: "Error API", tone: "warn" }
        : serpConfigured === false
          ? { on: false, state: "Sin clave", tone: "off" }
          : serpConfigured === true
            ? { on: false, state: "Listo · Sincronizar", tone: "pending" }
            : { on: false, state: "Pendiente", tone: "pending" };
    const mapsLabel = mapsOn
      ? (gbp?.rating != null ? `${gbp.rating}★ · ${GscModule.fmt(gbp.userRatingCount || 0)} res.` : "Vinculado")
      : "Vincular →";
    const homePage = (board.pages || []).find((p) => p.path === "/") || board.pages?.[0];
    const psiLabel = psiOn
      ? (homePage?.psiScore != null ? `Móvil ${homePage.psiScore}/100` : "Medido")
      : "Sin medir";
    const geminiOn = status?.geminiConfigured ?? (this.toolFlags?.gemini ?? this.geminiConfigured !== false);
    return {
      gsc: { on: true, state: gscLabel, tone: "on" },
      ga4: { on: gaOn, state: gaLabel, tone: gaOn ? (coverage.keyEvents ? "on" : "warn") : "off" },
      maps: { on: mapsOn, state: mapsLabel, tone: mapsOn ? "on" : "off" },
      serp: serpFlag,
      psi: { on: psiOn, state: psiLabel, tone: psiOn ? "on" : "off" },
      gemini: { on: Boolean(geminiOn), state: geminiOn ? "Carbon · Activo" : "Sin clave", tone: geminiOn ? "on" : "off" },
      pdf: this.toolFlags
        ? { on: Boolean(this.toolFlags.pdf), state: this.toolFlags.pdf ? "Conectado" : "Sin datos", tone: this.toolFlags.pdf ? "on" : "off" }
        : { on: false, state: "Pendiente", tone: "pending" },
    };
  }

  focusSource(source) {
    this.openApiInspector(source);
  }

  openApiInspector(source) {
    const drawer = document.getElementById("apiInspectorDrawer");
    const backdrop = document.getElementById("apiInspectorBackdrop");
    if (!drawer || !backdrop) return;
    const scroller = document.querySelector(".canvas__scroll");
    if (!this.apiInspectorOpen) {
      this._inspectorScroll = scroller ? scroller.scrollTop : 0;
      this._inspectorTrigger = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    }
    this.apiInspectorOpen = true;
    this.apiInspectorSource = source;
    this.paintApiInspector(source);
    this.openDrawer(drawer, backdrop);
    document.getElementById("btnApiInspectorClose")?.focus();
  }

  closeApiInspector({ restoreFocus = true } = {}) {
    const drawer = document.getElementById("apiInspectorDrawer");
    const backdrop = document.getElementById("apiInspectorBackdrop");
    this.closeDrawer(drawer, backdrop);
    const wasOpen = Boolean(this.apiInspectorOpen);
    this.apiInspectorOpen = false;
    this.apiInspectorSource = "";
    const scroller = document.querySelector(".canvas__scroll");
    if (wasOpen && scroller && Number.isFinite(this._inspectorScroll)) {
      scroller.scrollTop = this._inspectorScroll;
    }
    if (wasOpen && restoreFocus && this._inspectorTrigger?.isConnected) {
      this._inspectorTrigger.focus();
    }
    this._inspectorTrigger = null;
  }

  paintApiInspector(source) {
    const host = this.seoHost;
    const names = {
      gsc: "Search Console",
      ga4: "Google Analytics 4",
      maps: "Google Maps",
      serp: "DataForSEO",
      psi: "PageSpeed",
      gemini: "Gemini AI",
      pdf: "API2PDF",
    };
    const title = document.getElementById("apiInspectorTitle");
    const stateEl = document.getElementById("apiInspectorState");
    const body = document.getElementById("apiInspectorBody");
    const logo = document.getElementById("apiInspectorLogo");
    if (title) title.textContent = names[source] || "Fuente";
    const flag = this.sourceFlags(host)[source] || { on: false, state: "Sin datos" };
    if (stateEl) {
      stateEl.textContent = flag.state;
      const cls = flag.on ? " is-on" : flag.state === "Pendiente" ? " is-pending" : " is-off";
      stateEl.className = `api-inspector__state${cls}`;
    }
    if (logo) {
      logo.replaceChildren();
      const svg = document.querySelector(`#sourceBar [data-source="${source}"] svg`);
      if (svg) logo.appendChild(svg.cloneNode(true));
    }
    if (!body) return;
    body.replaceChildren();
    const paint = {
      gsc: () => this.#inspectGsc(body, host),
      ga4: () => this.#inspectGa4(body, host),
      serp: () => this.#inspectSerp(body, host),
      maps: () => this.#inspectMaps(body, host),
      psi: () => this.#inspectPsi(body, host),
      gemini: () => this.#inspectGemini(body, host),
      pdf: () => this.#inspectPdf(body),
    }[source];
    if (paint) paint();
  }

  #inspectSectionTitle(parent, text) {
    const h = document.createElement("h3");
    h.className = "api-inspector__section-title";
    h.textContent = text;
    parent.appendChild(h);
  }

  #inspectNote(parent, text) {
    const p = document.createElement("p");
    p.className = "api-inspector__note";
    p.textContent = text;
    parent.appendChild(p);
  }

  #inspectFacts(parent, rows) {
    const grid = document.createElement("div");
    grid.className = "api-inspector__facts";
    rows.forEach(([label, value]) => {
      const item = document.createElement("div");
      const span = document.createElement("span");
      span.textContent = label;
      const strong = document.createElement("strong");
      strong.textContent = value == null || value === "" ? "—" : String(value);
      item.append(span, strong);
      grid.appendChild(item);
    });
    parent.appendChild(grid);
  }

  #inspectTable(parent, heads, rows) {
    const wrap = document.createElement("div");
    wrap.className = "api-inspector__table-wrap";
    const table = document.createElement("table");
    table.className = "api-inspector__table";
    const thead = document.createElement("thead");
    const hr = document.createElement("tr");
    heads.forEach((head) => {
      const th = document.createElement("th");
      th.textContent = head;
      hr.appendChild(th);
    });
    thead.appendChild(hr);
    const tbody = document.createElement("tbody");
    rows.forEach((row) => {
      const tr = document.createElement("tr");
      row.forEach((cell) => {
        const td = document.createElement("td");
        td.textContent = cell == null || cell === "" ? "—" : String(cell);
        tr.appendChild(td);
      });
      tbody.appendChild(tr);
    });
    table.append(thead, tbody);
    wrap.appendChild(table);
    parent.appendChild(wrap);
  }

  #inspectGsc(body, host) {
    const data = host ? SeoStore.get(host) : null;
    const period = data ? GscModule.periodOf(data, this.seoPeriod || "28d") : null;
    const totals = period?.totals || data?.totals || {};
    if (!data?.totals) {
      this.#inspectNote(body, "Sin datos vinculados en este periodo.");
      return;
    }
    this.#inspectFacts(body, [
      ["Clics", GscModule.fmt(totals.clicks || 0)],
      ["Impresiones", GscModule.fmt(totals.impressions || 0)],
      ["CTR", GscModule.pct(totals.ctr || 0)],
      ["Posición media", GscModule.pos(totals.position || 0)],
    ]);
    const seen = new Set();
    const queries = [];
    const pushQuery = (text) => {
      const q = String(text || "").trim();
      if (!q || seen.has(q.toLowerCase())) return;
      seen.add(q.toLowerCase());
      queries.push(q);
    };
    (this.kwData.get(host)?.buckets?.top || []).forEach((row) => pushQuery(row?.q || row?.query));
    (data.pages || []).forEach((page) => {
      (page.queries || []).forEach((item) => pushQuery(typeof item === "string" ? item : item?.query || item?.q));
    });
    if (queries.length) {
      this.#inspectSectionTitle(body, "Top queries");
      const list = document.createElement("ul");
      list.className = "api-inspector__list";
      queries.slice(0, 8).forEach((q) => {
        const li = document.createElement("li");
        li.textContent = q;
        list.appendChild(li);
      });
      body.appendChild(list);
    }
    const alerts = (data.pages || []).filter((page) => page?.indexStatus?.tone && page.indexStatus.tone !== "indexed").slice(0, 6);
    const notIndexed = Number(data.inventory?.notIndexed || 0);
    const crawlSignals = (this.visibleSignals(host) || []).slice(0, 4);
    if (notIndexed || alerts.length || crawlSignals.length) {
      this.#inspectSectionTitle(body, notIndexed ? `Indexación y rastreo (${notIndexed} fuera de índice)` : "Alertas de indexación y rastreo");
      if (alerts.length) {
        this.#inspectTable(body, ["Página", "Estado"], alerts.map((page) => [
          GscModule.pagePath(page.url),
          page.indexStatus.label || page.indexStatus.reason || page.indexStatus.tone,
        ]));
      }
      if (crawlSignals.length) {
        const sigList = document.createElement("ul");
        sigList.className = "api-inspector__list";
        crawlSignals.forEach((sig) => {
          const li = document.createElement("li");
          li.textContent = sig.title || sig.message || sig.label || "Alerta detectada";
          sigList.appendChild(li);
        });
        body.appendChild(sigList);
      }
    } else {
      this.#inspectNote(body, "Sin alertas activas de indexación ni rastreo.");
    }
  }

  #inspectGa4(body, host) {
    const status = host ? this.auditData.get(host) : null;
    const gaState = status?.freshness?.ga4?.state || "";
    const pages = status?.board?.pages || [];
    const linked = Boolean(status?.coverage?.ga4) || (gaState && gaState !== "missing");
    if (!linked) {
      const detail = status?.gaMessage
        ? `Falta vincular Google Analytics 4 (${status.gaMessage}).`
        : "Falta vincular la propiedad de Google Analytics 4 en Host (ID numérico GA4 y acceso de la cuenta de servicio). Sin eso no hay sesiones ni contactos.";
      this.#inspectNote(body, detail);
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "btn btn--neon btn--sm";
      btn.textContent = "Vincular Analytics";
      btn.addEventListener("click", () => {
        this.closeApiInspector({ restoreFocus: false });
        if (this.dom.seoDeepDive) this.dom.seoDeepDive.open = true;
        document.getElementById("gaPanel")?.scrollIntoView({ behavior: "smooth", block: "nearest" });
        this.dom.gaQuickSelect?.focus();
      });
      body.appendChild(btn);
      return;
    }
    const sessions = pages.reduce((sum, page) => sum + Number(page.sessions || 0), 0);
    const events = pages.reduce((sum, page) => sum + Number(page.keyEvents || 0), 0);
    const contacts = pages.reduce((sum, page) => sum + Number(page.contacts || 0), 0);
    const convRate = sessions > 0 ? `${((Math.max(contacts, events) / sessions) * 100).toFixed(1)}%` : "0.0%";
    this.#inspectFacts(body, [
      ["Sesiones", GscModule.fmt(sessions)],
      ["Eventos clave", GscModule.fmt(events)],
      ["Contactos", GscModule.fmt(contacts)],
      ["Tasa contacto", convRate],
    ]);
    this.#inspectNote(body, "Contactos agrupa WhatsApp, llamadas, formularios y correo medidos en el sitio. El mix completo por canal se despliega en el Informe Estudio / Cliente.");
    const ranked = pages.filter((page) => Number(page.sessions) > 0).sort((a, b) => Number(b.sessions || 0) - Number(a.sessions || 0)).slice(0, 6);
    if (ranked.length) {
      this.#inspectSectionTitle(body, "Tráfico y contactos por página");
      const maxSess = Math.max(...ranked.map((p) => Number(p.sessions || 0)), 1);
      const bars = document.createElement("div");
      bars.className = "api-bars";
      ranked.forEach((page, i) => {
        const s = Number(page.sessions || 0);
        const c = Number(page.contacts || 0);
        const pct = Math.max(4, Math.round((s / maxSess) * 100));
        const row = document.createElement("div");
        row.className = "api-bars__row";
        row.style.setProperty("--i", String(i));
        row.innerHTML = `
          <div class="api-bars__head">
            <span class="api-bars__label">${this.#esc(page.path || "/")}</span>
            <strong class="api-bars__val">${GscModule.fmt(s)} ses. · ${GscModule.fmt(c)} cont.</strong>
          </div>
          <div class="api-bars__track"><span class="api-bars__fill" style="--w:${pct}%"></span></div>
        `;
        bars.appendChild(row);
      });
      body.appendChild(bars);
    } else {
      this.#inspectNote(body, "La propiedad está vinculada, pero este periodo no trae sesiones por página.");
    }
  }

  #inspectSerp(body, host) {
    const status = this.auditData.get(host);
    const packs = status?.board?.serp || [];
    if (!packs.length) {
      if (status?.serpConfigured === false) {
        this.#inspectNote(
          body,
          "Falta configurar DataForSEO en el servidor: copia ers/data/dataforseo.example.json a ers/data/dataforseo.json con DATAFORSEO_LOGIN y DATAFORSEO_PASSWORD."
        );
        return;
      }
      if (status?.serpError) {
        this.#inspectNote(body, `Último error de DataForSEO: ${status.serpError}`);
      } else {
        this.#inspectNote(
          body,
          "Credenciales listas. Al sincronizar el sitio o medir una keyword en «Competencia e IA», DataForSEO mide el Top 5 orgánico, AI Overview y People Also Ask."
        );
      }
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "btn btn--neon btn--sm";
      btn.textContent = "Sincronizar ahora";
      btn.addEventListener("click", () => {
        this.closeApiInspector({ restoreFocus: false });
        this.loadSeoHost(host, true);
      });
      body.appendChild(btn);
      return;
    }
    if (packs.length > 1) {
      const switcher = document.createElement("div");
      switcher.className = "api-inspector__tabs";
      packs.forEach((p, idx) => {
        const b = document.createElement("button");
        b.type = "button";
        b.className = `chip-btn${idx === (this.inspectSerpIdx % packs.length) ? " is-active" : ""}`;
        b.textContent = p.keyword || `Corte ${idx + 1}`;
        b.addEventListener("click", () => {
          this.inspectSerpIdx = idx;
          this.paintApiInspector("serp");
        });
        switcher.appendChild(b);
      });
      body.appendChild(switcher);
    }
    const pack = packs[this.inspectSerpIdx % packs.length] || packs.find((row) => row?.position) || packs[0];
    const aio = pack.aiOverview || {};
    const locStr = pack.locationName || pack.locationLabel || "";
    const kwLabel = locStr ? `${pack.keyword || "—"} (${locStr})` : (pack.keyword || "—");
    const lpRank = pack.localPackOursRank != null ? `Sí (#${pack.localPackOursRank})` : (pack.localPack ? "Presente · No salimos" : "No");
    this.#inspectFacts(body, [
      ["Keyword monitoreada", kwLabel],
      ["Posición orgánica", pack.position ? `#${pack.position}` : ">20 (fuera del top 20)"],
      ["Local Pack (Maps)", lpRank],
      ["AI Overview", !aio.present ? "No" : aio.cited ? "Sí · cita el sitio" : "Sí · sin citar"],
    ]);
    const cleanExcerpt = AppController.cleanAiExcerpt(aio.excerpt || "", 320);
    if (aio.present && cleanExcerpt) {
      this.#inspectNote(body, `Extracto AI Overview: ${cleanExcerpt}`);
    }
    const aiRefs = Array.isArray(aio.references) ? aio.references : [];
    if (aiRefs.length) {
      this.#inspectSectionTitle(body, "Fuentes citadas por Google AI Overview");
      this.#inspectTable(body, ["Dominio", "Título / Fuente"], aiRefs.slice(0, 5).map((r) => [
        r.domain || "—",
        r.title || r.url || "—",
      ]));
    }
    const lpItems = Array.isArray(pack.localPackItems) ? pack.localPackItems : [];
    if (lpItems.length) {
      this.#inspectSectionTitle(body, "Competidores en Google Maps (Local Pack)");
      this.#inspectTable(body, ["#", "Negocio", "Rating", "Dominio"], lpItems.slice(0, 4).map((lp) => [
        lp.rank ? `#${lp.rank}` : "—",
        lp.title || "—",
        lp.rating != null ? `${lp.rating}★ (${lp.reviews || 0})` : "—",
        lp.domain || "—",
      ]));
    }
    const rows = Array.isArray(pack.rows) ? pack.rows : [];
    if (rows.length) {
      this.#inspectSectionTitle(body, "Radiografía On-Page: Top 5 orgánico vs tu sitio");
      const wrap = document.createElement("div");
      wrap.className = "api-inspector__table-wrap";
      const table = document.createElement("table");
      table.className = "api-inspector__table";
      table.innerHTML = "<thead><tr><th>Pos.</th><th>Dominio</th><th>Palabras / Score</th><th>Title / H1</th></tr></thead>";
      const tbody = document.createElement("tbody");
      rows.forEach((row, idx) => {
        const tr = document.createElement("tr");
        const isOurs = row.role === "ours";
        if (isOurs) tr.className = "is-ours";
        const posTd = document.createElement("td");
        posTd.textContent = row.rankLabel || (row.rank != null ? `#${row.rank}` : (isOurs ? ">20" : "—"));
        const domTd = document.createElement("td");
        const domLabel = isOurs ? host : (row.domain || `Competidor #${row.rank ?? idx + 1}`);
        if (row.url) {
          const a = document.createElement("a");
          a.href = row.url;
          a.target = "_blank";
          a.rel = "noopener";
          a.className = "serp-domain-link";
          a.textContent = domLabel;
          domTd.appendChild(a);
        } else {
          domTd.textContent = domLabel;
        }
        if (isOurs) {
          const tag = document.createElement("span");
          tag.className = "seo-tag is-good";
          tag.textContent = "Tú";
          domTd.append(" ", tag);
        }
        const metricsTd = document.createElement("td");
        const mBits = [];
        if (row.words != null) mBits.push(`${GscModule.fmt(row.words)} pal.`);
        if (row.onpageScore != null) mBits.push(`Score ${row.onpageScore}`);
        if (Array.isArray(row.schema) && row.schema.length) mBits.push(row.schema.slice(0, 2).join(", "));
        metricsTd.textContent = mBits.join(" · ") || "—";

        const titleTd = document.createElement("td");
        titleTd.className = "serp-snippet";
        const h1Bit = row.h1 ? ` · H1: ${AppController.clipSnippet(row.h1, 70)}` : "";
        titleTd.textContent = `${AppController.clipSnippet(row.title || "—", 80)}${h1Bit}`;
        tr.append(posTd, domTd, metricsTd, titleTd);
        tbody.appendChild(tr);
      });
      table.appendChild(tbody);
      wrap.appendChild(table);
      body.appendChild(wrap);
    }
    const kwMetrics = Array.isArray(status?.board?.keywordMetrics) ? status.board.keywordMetrics : [];
    if (kwMetrics.length) {
      this.#inspectSectionTitle(body, "Volumen mensual y CPC en Chile (DataForSEO)");
      this.#inspectTable(
        body,
        ["Keyword", "Vol/mes", "CPC", "KD / Intención"],
        kwMetrics.slice(0, 8).map((m) => [
          m.keyword || "—",
          m.volume != null ? GscModule.fmt(m.volume) : "—",
          m.cpc != null ? `US$${m.cpc}` : "—",
          [m.difficulty != null ? `KD ${m.difficulty}` : "", m.intent || ""].filter(Boolean).join(" · ") || "—",
        ])
      );
    }
    const gap = status?.board?.competitorGap;
    if (gap?.domain && Array.isArray(gap.keywords) && gap.keywords.length) {
      this.#inspectSectionTitle(body, `Brecha de Keywords del Rival #1 (${gap.domain})`);
      this.#inspectTable(
        body,
        ["Keyword", "Pos. Rival", "Vol/mes", "CPC"],
        gap.keywords.slice(0, 8).map((g) => [
          g.keyword || "—",
          g.rival_position ? `#${g.rival_position}` : "—",
          g.volume != null ? GscModule.fmt(g.volume) : "—",
          g.cpc != null ? `US$${g.cpc}` : "—",
        ])
      );
    }
    const cfgBtn = document.createElement("button");
    cfgBtn.type = "button";
    cfgBtn.className = "btn btn--ghost btn--sm";
    cfgBtn.style.marginTop = "12px";
    cfgBtn.textContent = "Cambiar keyword o ciudad SERP";
    cfgBtn.addEventListener("click", () => {
      this.closeApiInspector({ restoreFocus: false });
      if (this.dom.seoDeepDive) this.dom.seoDeepDive.open = true;
      this.switchSeoTab("serp");
      document.getElementById("serpMonitorForm")?.scrollIntoView({ behavior: "smooth", block: "nearest" });
      this.dom.serpMonitorKeyword?.focus();
    });
    body.appendChild(cfgBtn);
  }

  #inspectMaps(body, host) {
    const pack = this.gbpData.get(host);
    const gbp = pack?.gbp || pack?.raw || pack;
    const coverageLinked = Boolean(this.auditData.get(host)?.coverage?.gbp);
    if (!pack && coverageLinked) {
      this.loadGbpHost(host);
      this.#inspectNote(body, "Cargando ficha de Google Maps vinculada…");
      return;
    }
    const linked = Boolean(gbp?.linked || gbp?.ok || gbp?.placeId);
    if (!linked || !gbp?.ok) {
      this.#inspectNote(body, "Sin ficha vinculada. El placeId se asigna desde Host, buscando el negocio en Google Maps.");
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "btn btn--neon btn--sm";
      btn.textContent = "Vincular ficha";
      btn.addEventListener("click", () => {
        this.closeApiInspector({ restoreFocus: false });
        if (this.dom.seoDeepDive) this.dom.seoDeepDive.open = true;
        document.getElementById("gbpPanel")?.scrollIntoView({ behavior: "smooth", block: "nearest" });
        this.dom.gbpSearchInput?.focus();
      });
      body.appendChild(btn);
      return;
    }
    this.#inspectFacts(body, [
      ["Ficha", gbp.displayName || "—"],
      ["Calificación", gbp.rating != null ? `${gbp.rating} ★` : "—"],
      ["Reseñas", GscModule.fmt(gbp.userRatingCount || 0)],
      ["placeId", gbp.placeId || "Vinculado"],
    ]);
  }

  #inspectGaugeCard(label, score, sub = "") {
    const num = score != null && Number.isFinite(Number(score)) ? Math.max(0, Math.min(100, Math.round(Number(score)))) : null;
    const tone = num == null ? "idle" : num >= 90 ? "good" : num >= 50 ? "warn" : "bad";
    const r = 28;
    const c = 2 * Math.PI * r;
    const offset = num == null ? c : c * (1 - num / 100);
    const card = document.createElement("div");
    card.className = `psi-gauge psi-gauge--${tone}`;
    card.innerHTML = `
      <svg class="psi-gauge__svg" viewBox="0 0 72 72" aria-hidden="true">
        <circle class="psi-gauge__bg" cx="36" cy="36" r="${r}" />
        <circle class="psi-gauge__arc" cx="36" cy="36" r="${r}" stroke-dasharray="${c.toFixed(1)}" style="--arc-c:${c.toFixed(1)};--arc-off:${offset.toFixed(1)}" />
      </svg>
      <div class="psi-gauge__center">
        <strong>${num == null ? "—" : num}</strong>
      </div>
      <span class="psi-gauge__label">${this.#esc(label)}</span>
      ${sub ? `<small class="psi-gauge__sub">${this.#esc(sub)}</small>` : ""}
    `;
    return card;
  }

  #inspectPsi(body, host) {
    const allPages = this.auditData.get(host)?.board?.pages || [];
    const pages = allPages.filter((page) => page?.psiScore != null || page?.psiDesktop != null);
    if (!pages.length) {
      this.#inspectNote(body, "Sin puntajes de PageSpeed cargados en el dossier actual.");
      return;
    }
    const ordered = [...pages].sort((a, b) => (a.path === "/" ? -1 : 0) - (b.path === "/" ? -1 : 0));
    const home = ordered.find((p) => p.path === "/") || ordered[0];
    const hasDesktop = ordered.some((page) => page.psiDesktop != null);
    const mobScores = ordered.map((p) => Number(p.psiScore)).filter((n) => Number.isFinite(n));
    const avgMob = mobScores.length ? Math.round(mobScores.reduce((a, b) => a + b, 0) / mobScores.length) : null;

    const gauges = document.createElement("div");
    gauges.className = "psi-gauges";
    gauges.appendChild(this.#inspectGaugeCard("Home Móvil", home?.psiScore ?? null, home?.psiLcp ? `LCP ${home.psiLcp}` : ""));
    gauges.appendChild(
      hasDesktop
        ? this.#inspectGaugeCard("Home Desktop", home?.psiDesktop ?? null, home?.psiCls ? `CLS ${home.psiCls}` : "")
        : this.#inspectGaugeCard("Promedio Móvil", avgMob, `${ordered.length} URL${ordered.length === 1 ? "" : "s"}`)
    );
    body.appendChild(gauges);

    this.#inspectSectionTitle(body, "Detalle por URL");
    this.#inspectTable(body, ["URL", "Móvil", "Desktop", "LCP"], ordered.map((page) => {
      const mobile = page.psiScore != null ? `${Number(page.psiScore)}/100` : "—";
      const desktop = page.psiDesktop != null ? `${Number(page.psiDesktop)}/100` : "—";
      return [page.path || "/", mobile, desktop, page.psiLcp || "—"];
    }));
    if (!hasDesktop) {
      this.#inspectNote(body, "Pulsa «Actualizar» en el sitio para incorporar los puntajes Desktop junto a Móvil en caché.");
    }
  }

  #inspectGemini(body, host) {
    const audit = this.auditData.get(host)?.audit;
    if (!audit?.ready && !audit?.insights) {
      this.#inspectNote(body, "Todavía no hay diagnóstico generado para este sitio. Se crea al pulsar «Actualizar plan».");
      return;
    }
    const when = audit.generatedAt ? SeoAuditModule.fmtStampShort(audit.generatedAt) : "Sin fecha";
    const mode = audit.narrative === "fallback" ? "Respaldo" : "Análisis completo";
    this.#inspectFacts(body, [
      ["Último diagnóstico", when || "Sin fecha"],
      ["Estado", mode],
    ]);
    const summary = audit.insights?.diagnostico_ejecutivo || audit.insights?.resumenSimple || "";
    this.#inspectSectionTitle(body, "Resumen ejecutivo");
    this.#inspectNote(body, summary || "El plan no trae un resumen ejecutivo todavía.");
  }

  #inspectPdf(body) {
    const ready = this.toolFlags?.pdf === true;
    this.#inspectNote(body, ready
      ? "La exportación PDF está activa. El informe se arma y API2PDF genera el descargable."
      : this.toolFlags?.pdf === false
        ? "Falta la clave de API2PDF en el servidor. Los informes se pueden abrir e imprimir en pantalla."
        : "Comprobando si la exportación PDF está disponible…");
    const actions = document.createElement("div");
    actions.className = "api-inspector__actions";
    const studio = document.createElement("button");
    studio.type = "button";
    studio.className = "btn btn--ghost btn--sm";
    studio.textContent = "Informe Estudio (ERS)";
    studio.addEventListener("click", () => {
      this.closeApiInspector({ restoreFocus: false });
      this.dom.btnStudioReport?.click();
    });
    const client = document.createElement("button");
    client.type = "button";
    client.className = "btn btn--neon btn--sm";
    client.textContent = "Informe Cliente";
    client.addEventListener("click", () => {
      this.closeApiInspector({ restoreFocus: false });
      this.dom.btnClientReport?.click();
    });
    actions.append(studio, client);
    if (ready && this.dom.btnReportPdf && !this.dom.btnReportPdf.hidden) {
      const pdfBtn = document.createElement("button");
      pdfBtn.type = "button";
      pdfBtn.className = "btn btn--ghost btn--sm";
      pdfBtn.textContent = "Exportar PDF";
      pdfBtn.addEventListener("click", () => {
        this.closeApiInspector({ restoreFocus: false });
        this.dom.btnReportPdf?.click();
      });
      actions.appendChild(pdfBtn);
    }
    body.appendChild(actions);
  }

  /** Salud 1–5★ de un host: radar del servidor si lo tiene, si no el espejo local con lo ya cargado. */
  seoHealthFor(host) {
    const fromAudit = this.auditData.get(host)?.health;
    if (fromAudit && fromAudit.stars > 0) return fromAudit;
    const fromRadar = (this.seoRadar || []).find((s) => s.host === host)?.health;
    const data = SeoStore.get(host);
    if (fromRadar && fromRadar.stars > 0 && (!data || !data.totals)) return fromRadar;
    if (!data || data.error || !data.totals) return fromRadar || SeoStars.compute(null);
    return SeoStars.compute({
      available: true,
      clicks: data.totals.clicks,
      deltaClicks: data.totalsDelta?.clicks,
      critical: this.visibleSignals(host).filter((s) => s.severity >= 3).length,
      notIndexed: data.inventory?.notIndexed,
      potentialClicks: (this.seoRadar || []).find((s) => s.host === host)?.potentialClicks || 0,
    });
  }

  renderSeoRadar() {
    const root = this.dom.seoRadar;
    const list = this.dom.seoRadarList;
    if (!root || !list) return;
    const kpis = Array.isArray(this.seoKpiBoard) ? this.seoKpiBoard : [];
    root.hidden = kpis.length === 0;
    const esc = (value) => String(value ?? "").replace(/[&<>"']/g, (ch) => ({
      "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;",
    }[ch]));
    const clicksWord = (text) => String(text ?? "").replace(/\b(\d[\d.]*)\s+clic\b/gi, (all, raw) => {
      const n = Number(String(raw).replace(/\./g, ""));
      return `${raw} ${n === 1 ? "clic" : "clics"}`;
    });
    const toneOf = (kpi) => {
      if (kpi.tone) return kpi.tone;
      if (["clicks", "rise", "impressions", "ctr", "contacts"].includes(kpi.id)) return "positive";
      if (["drop", "position", "index"].includes(kpi.id)) return "alert";
      return "opportunity";
    };
    const iconOf = (id) => {
      const paths = {
        clicks: '<path d="M5 12l5 5L20 7"/>',
        rise: '<path d="M4 17l6-6 4 4 6-8"/><path d="M15 7h5v5"/>',
        drop: '<path d="M4 7l6 6 4-4 6 8"/><path d="M15 17h5v-5"/>',
        impressions: '<path d="M2 12s4-6 10-6 10 6 10 6-4 6-10 6-10-6-10-6z"/><circle cx="12" cy="12" r="2.5"/>',
        ctr: '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>',
        position: '<path d="M12 4v16M7 9l5-5 5 5"/>',
        recover: '<path d="M12 3l1.8 4.8L19 9.5l-4 3.4 1.2 5.1-4.2-2.7-4.2 2.7 1.2-5.1-4-3.4 5.2-1.7z"/>',
        index: '<circle cx="12" cy="12" r="8"/><path d="M12 8v4M12 16h.01"/>',
        page: '<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5"/>',
        maps: '<path d="M12 21s6-5.2 6-10a6 6 0 1 0-12 0c0 4.8 6 10 6 10z"/><circle cx="12" cy="11" r="2"/>',
        contacts: '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.2a2 2 0 0 1 2.1-.5c.9.3 1.8.6 2.8.7A2 2 0 0 1 22 16.9z"/>',
      };
      return `<svg class="seo-board__ico" viewBox="0 0 24 24" aria-hidden="true">${paths[id] || paths.page}</svg>`;
    };
    list.innerHTML = kpis.map((kpi) => {
      const tone = toneOf(kpi);
      return `<button type="button" class="seo-board__card is-tone-${esc(tone)}" data-tone="${esc(tone)}" data-radar-host="${esc(kpi.host)}">`
        + `<div class="seo-board__top">${iconOf(kpi.id)}<span>${esc(kpi.label)}</span></div>`
        + `<strong>${esc(clicksWord(kpi.value))}</strong>`
        + `<em>${esc(clicksWord(kpi.detail))}</em>`
        + `</button>`;
    }).join("");
  }

  renderSeo() {
    const hosts = this.seoHosts();
    if (!hosts.some((h) => h.host === this.seoHost)) {
      this.seoHost = hosts[0]?.host || "";
    }
    this.renderSeoPicker(hosts);
    if (!this.seoRadarLoaded && !this.seoRadarLoading) this.loadSeoRadar();
    this.renderSeoRadar();

    const data = this.seoHost ? SeoStore.get(this.seoHost) : null;
    const hasMetrics = Boolean(data?.totals);
    const criticalSignals = (data?.signals || []).filter((s) => Number(s.severity) >= 3);
    const notIndexed = Number(data?.inventory?.notIndexed || 0);

    this.dom.seoKpis.hidden = !hasMetrics;
    this.dom.seoInventory.hidden = !data?.inventory?.total;
    this.dom.seoPagesDrawer.hidden = !data?.pages?.length;
    if (this.dom.reportMenu) this.dom.reportMenu.hidden = !hasMetrics;
    this.dom.btnClientReport.hidden = !hasMetrics;
    if (this.dom.btnStudioReport) this.dom.btnStudioReport.hidden = !hasMetrics;
    if (this.dom.btnReportPdf) this.dom.btnReportPdf.hidden = !hasMetrics;
    this.paintSourceBar();
    this.dom.seoPeriodToggle.hidden = !hasMetrics;
    const resubmitCount = (data?.pages || []).filter((page) => GscModule.pageCanResubmit(page)).length;
    this.dom.btnSeoIndex.hidden = resubmitCount === 0;
    this.dom.btnSeoIndex.disabled = this.indexing;
    this.dom.btnSeoIndex.textContent = this.indexing ? "Reenviando sitemap…" : "Reenviar sitemap";
    this.renderSeoSticky();
    this.renderSeoHero();

    if (this.seoConnection && !this.seoConnection.connected) {
      this.#seoNotice(
        "Falta la cuenta de servicio en el servidor (ers/data/gsc-service-account.json).",
        "warn"
      );
      this.#seoCritical(null);
    } else if (!hosts.length) {
      this.#seoNotice(
        "Ningún sitio disponible. Agrega el sitio web de un cliente en la pestaña Clientes.",
        "warn"
      );
      this.#seoCritical(null);
      this.dom.seoSignals.innerHTML = "";
      this.dom.seoSignalsEmpty.hidden = true;
      if (this.dom.pageBoard) this.dom.pageBoard.hidden = true;
      if (this.dom.seoSticky) this.dom.seoSticky.hidden = true;
      if (this.dom.reportMenu) this.dom.reportMenu.hidden = true;
      this.dom.btnClientReport.hidden = true;
      if (this.dom.btnStudioReport) this.dom.btnStudioReport.hidden = true;
      if (this.dom.btnReportPdf) this.dom.btnReportPdf.hidden = true;
      document.getElementById("sourceBar")?.setAttribute("hidden", "");
      if (this.dom.connectionsGrid) this.dom.connectionsGrid.hidden = true;
      if (this.dom.autoHealthBar) this.dom.autoHealthBar.hidden = true;
      this.dom.growthPanel.hidden = true;
      this.dom.cursorAuditPanel.hidden = true;
      if (this.dom.gbpPanel) this.dom.gbpPanel.hidden = true;
      this.dom.seoPeriodToggle.hidden = true;
      this.dom.btnSeoIndex.hidden = true;
      this.dom.kwPanel.hidden = true;
      if (this.dom.motorPanel) this.dom.motorPanel.hidden = true;
      if (this.dom.radiografiaPanel) this.dom.radiografiaPanel.hidden = true;
      document.getElementById("radiografiaFold")?.setAttribute("hidden", "");
      if (this.dom.seoEvidence) this.dom.seoEvidence.hidden = true;
      return;
    } else if (data?.error) {
      this.#seoNotice(data.error, "warn");
      this.#seoCritical(null);
    } else if (!data) {
      this.#seoNotice("Sin datos cargados para este sitio.", "");
      this.#seoCritical(null);
    } else if (data.partial) {
      this.#seoNotice(
        "Análisis abreviado por tiempo: faltan keywords y estado de indexación en algunas páginas. Pulsa Sincronizar sitio para completarlo.",
        "warn"
      );
      this.#seoCritical({ notIndexed, criticalSignals, partial: true });
    } else {
      this.dom.seoNotice.hidden = true;
      this.#seoCritical({ notIndexed, criticalSignals, partial: false });
    }

    if (hasMetrics) this.renderSeoMetrics(data);
    this.renderSeoInventory(data);
    if (this.dom.connectionsGrid) this.dom.connectionsGrid.hidden = !this.seoHost;
    this.renderGaPanel();
    this.renderGbpPanel();
    this.renderAutoHealth();
    this.renderSeoSignals(data);
    this.renderSeoPages(data);
    this.renderKeywords();
    this.renderGrowth();
    if (this.dom.seoEvidence) this.dom.seoEvidence.hidden = false;
    this.renderCursorAudit();
    this.renderRadiografia();
    this.renderEvidence();
    this.renderMotor();
    this.renderGaHint();
    this.renderSeoDiagnostics(data);
    this.syncSeoForm(data);
    if (hasMetrics && this.seoHost && !this.auditData.has(this.seoHost) && !this.auditBusy) {
      this.refreshAuditStatus();
    }
    if (this.seoHost && !this.gbpData.has(this.seoHost)) {
      this.loadGbpHost(this.seoHost);
    }
  }

  renderSeoHero() {
    const hero = this.dom.seoSiteHero;
    if (!hero) return;
    const entry = this.seoHosts().find((h) => h.host === this.seoHost);
    const data = this.seoHost ? SeoStore.get(this.seoHost) : null;
    if (!entry || !data?.totals) {
      hero.hidden = true;
      return;
    }
    const health = this.seoHealthFor(entry.host);
    const verdict = this.auditData.get(entry.host)?.audit?.insights?.veredicto;
    const advice = {
      5: "Rendimiento óptimo. No toques títulos ni H1 que ya posicionan; copiá la Info de Oro solo si vas a evolucionar conversión.",
      4: "Base sólida con margen puntual. Copiá la Info de Oro para que Antigravity aplique micro-ajustes quirúrgicos.",
      3: "Oportunidad abierta en SERP/conversión. Copiá la Info de Oro y pedile lineamientos a Antigravity.",
      2: "Atención prioritaria: caída o brecha detectada. Copiá la Info de Oro y ejecutá con Antigravity.",
      1: "Intervención urgente en producción. Revisá nodos API y pasale la Info de Oro a Antigravity.",
      0: "Sincronizá la telemetría del sitio para calificarlo.",
    }[health.stars];
    hero.hidden = false;
    hero.dataset.stars = String(health.stars);
    this.dom.seoHeroStars.innerHTML = SeoStars.html(health);
    this.dom.seoHeroKicker.textContent = [entry.rankRentId ? "Rank & Rent" : entry.clientId ? "Cliente" : "Sin vincular", entry.host].join(" · ");
    this.dom.seoHeroTitle.textContent = `${health.label}${health.stars ? ` · ${health.advice}` : ""}`;
    this.dom.seoHeroAdvice.textContent = verdict === "mantener"
      ? "El último análisis concluyó: mantener. No hay evidencia para tocar más."
      : advice;
  }

  renderSeoSticky() {
    const bar = this.dom.seoSticky;
    if (!bar) return;
    const host = this.seoHost;
    if (!host) {
      bar.hidden = true;
      return;
    }
    bar.hidden = false;
    const client = this.clientForHost(host);
    if (this.dom.seoStickyName) this.dom.seoStickyName.textContent = client?.name || host;
    if (this.dom.seoStickyHost) this.dom.seoStickyHost.textContent = host;
  }

  renderGaPanel() {
    const panel = this.dom.gaPanel;
    if (!panel) return;
    const host = this.seoHost;
    if (!host) {
      panel.hidden = true;
      return;
    }
    panel.hidden = false;
    const data = SeoStore.get(host);
    const status = this.auditData.get(host);
    const gaBoard = status?.board?.ga || {};
    const props = this.gaCatalog?.properties || [];
    const savedId = String(this.dom.gscGa4Property?.value || data?.ga4Property || gaBoard.property || "").trim();
    const matched = props.filter((p) => p.host === host);
    const activeProp = props.find((p) => p.id === savedId) || (matched.length === 1 ? matched[0] : null);
    const connected = Boolean(gaBoard.ok || status?.coverage?.ga4);

    if (this.dom.gaBadge) {
      this.dom.gaBadge.textContent = connected
        ? "Conectado"
        : (savedId || matched.length === 1) ? "Listo · Sincronizar" : "Sin conectar";
      this.dom.gaBadge.className = `seo-badge ${connected ? "is-ok" : (savedId || matched.length === 1) ? "is-warn" : ""}`;
    }
    if (this.dom.gaMeta) {
      this.dom.gaMeta.textContent = activeProp
        ? `${activeProp.name || "Propiedad"} (${activeProp.id})`
        : savedId
          ? `Propiedad ${savedId}`
          : matched.length > 1
            ? "Múltiples propiedades coinciden · elige una"
            : "Sesiones y contactos del sitio";
    }
    const body = this.dom.gaBody;
    if (body) {
      body.replaceChildren();
      if (connected) {
        const bd = gaBoard.contactBreakdown || {};
        const contacts = Math.max(Number(gaBoard.contacts || 0), Number(gaBoard.keyEvents || 0));
        const parts = [];
        if (bd.whatsapp) parts.push(`${bd.whatsapp} WhatsApp`);
        if (bd.llamada) parts.push(`${bd.llamada} llamadas`);
        if (bd.formulario) parts.push(`${bd.formulario} form.`);
        if (bd.email) parts.push(`${bd.email} email`);
        const grid = document.createElement("div");
        grid.className = "ga-facts";
        [
          ["Sesiones 28d", GscModule.fmt(gaBoard.sessions || 0)],
          ["Orgánicas", GscModule.fmt(gaBoard.organicSessions || 0)],
          ["Contactos / Leads", GscModule.fmt(contacts)],
          ["Desglose", parts.length ? parts.join(" · ") : (gaBoard.hasKeyEvents ? "Eventos clave activos" : "Sin eventos de contacto")],
        ].forEach(([label, val]) => {
          const item = document.createElement("div");
          item.className = "ga-fact";
          const s = document.createElement("span");
          s.textContent = label;
          const st = document.createElement("strong");
          st.textContent = val;
          item.append(s, st);
          grid.appendChild(item);
        });
        body.appendChild(grid);
      } else {
        const p = document.createElement("p");
        p.className = "kw__meta";
        p.textContent = savedId || matched.length === 1
          ? "Propiedad detectada. Pulsa Sincronizar sitio para traer sesiones y contactos reales."
          : "Vincula la propiedad GA4 abajo para cruzar visitas contra WhatsApp, llamadas y formularios.";
        body.appendChild(p);
      }
    }
    const select = this.dom.gaQuickSelect;
    if (select) {
      select.replaceChildren();
      const autoOpt = document.createElement("option");
      autoOpt.value = "";
      autoOpt.textContent = matched.length === 1
        ? `Auto (${matched[0].id} · ${matched[0].name})`
        : "Autodetectar por dominio";
      select.appendChild(autoOpt);
      props.forEach((p) => {
        const opt = document.createElement("option");
        opt.value = p.id;
        opt.textContent = [p.name || p.id, p.host || "", `ID ${p.id}`].filter(Boolean).join(" · ");
        select.appendChild(opt);
      });
      if (savedId && !props.some((p) => p.id === savedId)) {
        const custom = document.createElement("option");
        custom.value = savedId;
        custom.textContent = `ID ${savedId}`;
        select.appendChild(custom);
      }
      select.value = savedId;
    }
    if (this.dom.gaQuickHint) {
      const email = this.gaCatalog?.email || this.seoConnection?.serviceEmail || "";
      if (this.gaCatalog?.error) {
        this.dom.gaQuickHint.textContent = this.gaCatalog.error;
      } else if (!props.length && email) {
        this.dom.gaQuickHint.textContent = `Agrega ${email} como Lector en GA4 para listar propiedades.`;
      } else if (!connected && email && matched.length === 0) {
        this.dom.gaQuickHint.textContent = `Si no ves la propiedad, invita a ${email} como Lector en Google Analytics.`;
      } else {
        this.dom.gaQuickHint.textContent = "";
      }
    }
  }

  async saveQuickGa4() {
    const host = this.seoHost;
    if (!host || !this.dom.gaQuickSelect) return;
    const val = this.dom.gaQuickSelect.value.trim();
    if (this.dom.gscGa4Property) this.dom.gscGa4Property.value = val;
    if (this.dom.btnGaQuickSave) this.dom.btnGaQuickSave.disabled = true;
    try {
      await GscModule.saveConfig({
        host,
        sitemapUrl: this.dom.gscSitemapUrl?.value.trim() || "",
        pages: GscModule.parsePages(this.dom.gscPages?.value || ""),
        ga4Property: val,
        locationCode: Number(this.dom.gscLocationCode?.value || 0),
        locationName: this.dom.gscLocationName?.value.trim() || "",
      });
      this.showToast("Propiedad GA4 guardada · sincronizando…");
      await this.loadSeoHost(host, true);
    } catch (err) {
      this.showToast(err.message || "No se pudo guardar GA4", 4200);
    } finally {
      if (this.dom.btnGaQuickSave) this.dom.btnGaQuickSave.disabled = false;
    }
  }

  renderAutoHealth() {
    const bar = this.dom.autoHealthBar;
    if (!bar) return;
    const host = this.seoHost;
    if (!host) {
      bar.hidden = true;
      return;
    }
    bar.hidden = false;
    const data = SeoStore.get(host);
    const status = this.auditData.get(host);
    const diag = data?.diagnostics || {};
    const smUrl = status?.sitemap?.url || diag.sitemapUrl || "";
    const smCount = Number(status?.sitemap?.count || diag.fromSitemap || 0);
    const smOk = Boolean(smUrl && smCount > 0);
    if (this.dom.sitemapHealthBadge) {
      this.dom.sitemapHealthBadge.className = `auto-health__badge ${smOk ? "is-ok" : "is-bad"}`;
      this.dom.sitemapHealthBadge.textContent = smOk ? "Sitemap activo" : "Sin Sitemap (Crítico)";
    }
    if (this.dom.sitemapHealthText) {
      this.dom.sitemapHealthText.textContent = smOk
        ? `${smCount} URLs descubiertas automáticamente`
        : "Es obligatorio para buen SEO e indexación. Configúralo o pídelo en el Prompt.";
    }
    const loc = status?.serpLocation || {};
    const effLabel = loc.effectiveName || loc.effectiveLabel || "Chile";
    const locSource = (Number(loc.configuredCode || 0) > 0 || Boolean(loc.configuredName))
      ? "manual"
      : Number(loc.autoCode || 0) > 0
        ? "auto desde Google Maps"
        : "país por defecto";
    if (this.dom.serpLocationText) {
      this.dom.serpLocationText.textContent = `Simulando búsquedas en: ${effLabel} (${locSource})`;
    }
  }

  renderGbpPanel() {
    const panel = this.dom.gbpPanel;
    if (!panel) return;
    const host = this.seoHost;
    if (!host) {
      panel.hidden = true;
      return;
    }
    panel.hidden = false;
    const pack = this.gbpData.get(host);
    const gbp = pack?.gbp || pack?.raw || null;
    const linked = Boolean(gbp?.linked || gbp?.ok || gbp?.placeId);
    const place = gbp?.ok ? gbp : null;
    const actions = this.dom.gbpActions;
    const body = this.dom.gbpBody;
    const searchWrap = this.dom.gbpSearchWrap;
    actions.innerHTML = "";
    body.innerHTML = "";

    if (!pack) {
      this.dom.gbpMeta.textContent = "Cargando ficha de Google Maps…";
      searchWrap.hidden = true;
      return;
    }
    if (pack.error && !linked) {
      this.dom.gbpMeta.textContent = pack.error;
    }

    if (!linked || !place?.ok) {
      this.dom.gbpMeta.textContent = pack.apiKeyConfigured === false
        ? "Falta API Key de Places (ers/data/places.json o la misma de psi.json)."
        : "Sin ficha vinculada. Buscá el negocio en Google Maps.";
      searchWrap.hidden = false;
      if (!this.dom.gbpSearchInput.value) {
        const client = this.clientForHost(host);
        this.dom.gbpSearchInput.value = client?.name ? `${client.name}` : host.replace(/\.(cl|com|net|org)$/i, "").replace(/[-_.]/g, " ");
      }
      const suggestBtn = document.createElement("button");
      suggestBtn.type = "button";
      suggestBtn.className = "btn btn--ghost";
      suggestBtn.dataset.gbpAct = "suggest";
      suggestBtn.textContent = "Buscar sugerencias";
      actions.appendChild(suggestBtn);
      return;
    }

    searchWrap.hidden = true;
    this.dom.gbpResults.hidden = true;
    this.dom.gbpResults.innerHTML = "";
    const status = String(place.businessStatus || "OPERATIONAL");
    const statusLabel = status === "OPERATIONAL" ? "Operativa" : status.replace(/_/g, " ").toLowerCase();
    const delta = Number(place.reviewsDelta || 0);
    const deltaText = delta > 0 ? ` (+${delta} este período)` : delta < 0 ? ` (${delta})` : "";
    this.dom.gbpMeta.textContent = [place.primaryTypeDisplayName, statusLabel].filter(Boolean).join(" · ");

    const head = document.createElement("div");
    head.className = "gbp-card";
    head.innerHTML = `
      <div class="gbp-card__rating">
        <strong>${GbpModule.stars(place.rating)}</strong>
        <span>${GscModule.fmt(place.userRatingCount || 0)} opiniones${deltaText}</span>
      </div>
      <div class="gbp-card__nap">
        <strong>${this.#esc(place.displayName || "—")}</strong>
        <span>${this.#esc(place.formattedAddress || "Sin dirección")}</span>
        <span>${this.#esc(place.internationalPhoneNumber || place.nationalPhoneNumber || "Sin teléfono")}</span>
        <span class="gbp-card__web">${this.#esc(place.websiteUri || "Sin sitio en la ficha")}</span>
      </div>
    `;
    body.appendChild(head);

    if (Array.isArray(place.reviews) && place.reviews.length) {
      const list = document.createElement("ul");
      list.className = "gbp-reviews";
      place.reviews.slice(0, 3).forEach((rev) => {
        const li = document.createElement("li");
        const tone = Number(rev.rating) <= 3 ? "is-bad" : Number(rev.rating) >= 5 ? "is-ok" : "";
        li.className = tone;
        li.innerHTML = `<strong>${"★".repeat(Number(rev.rating) || 0)}</strong>
          <span>${this.#esc(rev.author || "Cliente")} · ${this.#esc(rev.relativeTime || "")}</span>
          <p>${this.#esc((rev.text || "").slice(0, 180))}</p>`;
        list.appendChild(li);
      });
      body.appendChild(list);
    }

    const mk = (label, act, primary = false) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = primary ? "btn btn--neon" : "btn btn--ghost";
      btn.dataset.gbpAct = act;
      btn.textContent = label;
      return btn;
    };
    if (place.googleMapsUri) {
      const a = document.createElement("a");
      a.className = "btn btn--ghost";
      a.href = place.googleMapsUri;
      a.target = "_blank";
      a.rel = "noopener";
      a.textContent = "Abrir en Maps";
      actions.appendChild(a);
    }
    actions.appendChild(mk(this.gbpBusy ? "…" : "Actualizar", "refresh"));
    actions.appendChild(mk("Cambiar ficha", "relink"));
    actions.appendChild(mk("Desvincular", "unlink"));
  }

  #esc(value) {
    return String(value ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  async handleGbpClick(e) {
    const btn = e.target.closest("[data-gbp-act], [data-place-id]");
    if (!btn || !this.seoHost) return;
    const act = btn.dataset.gbpAct;
    const placeId = btn.dataset.placeId;
    if (placeId) {
      await this.linkGbp(placeId, this.dom.gbpSearchInput?.value || "");
      return;
    }
    if (act === "suggest" || act === "relink") {
      this.dom.gbpSearchWrap.hidden = false;
      if (act === "suggest") this.searchGbp();
      return;
    }
    if (act === "refresh") {
      this.gbpBusy = true;
      this.renderGbpPanel();
      try {
        const data = await GbpModule.refresh(this.seoHost);
        this.gbpData.set(this.seoHost, data);
        await this.loadSeoHost(this.seoHost, false);
        this.showToast("Ficha de Maps actualizada");
      } catch (err) {
        this.showToast(err.message);
      } finally {
        this.gbpBusy = false;
        this.renderGbpPanel();
      }
      return;
    }
    if (act === "unlink") {
      try {
        await GbpModule.unlink(this.seoHost);
        this.gbpData.delete(this.seoHost);
        await this.loadGbpHost(this.seoHost);
        await this.loadSeoHost(this.seoHost, false);
        this.showToast("Ficha desvinculada");
      } catch (err) {
        this.showToast(err.message);
      }
    }
  }

  async searchGbp() {
    if (!this.seoHost || this.gbpBusy) return;
    const q = this.dom.gbpSearchInput.value.trim();
    this.gbpBusy = true;
    this.dom.btnGbpSearch.disabled = true;
    try {
      const data = await GbpModule.search(this.seoHost, q);
      const list = this.dom.gbpResults;
      list.innerHTML = "";
      const results = data.results || [];
      if (!results.length) {
        list.hidden = false;
        list.innerHTML = "<li class=\"gbp-results__empty\">Sin coincidencias. Probá con nombre + ciudad.</li>";
        return;
      }
      list.hidden = false;
      results.forEach((row) => {
        const li = document.createElement("li");
        li.innerHTML = `
          <div>
            <strong>${this.#esc(row.displayName || row.placeId)}</strong>
            <span>${this.#esc(row.formattedAddress || "")}</span>
            <em>${row.websiteMatches ? "Coincide con el dominio" : this.#esc(row.websiteUri || "Sin sitio")}</em>
          </div>
          <button type="button" class="btn btn--neon" data-place-id="${this.#esc(row.placeId)}">Vincular</button>
        `;
        if (row.websiteMatches) li.classList.add("is-match");
        list.appendChild(li);
      });
    } catch (err) {
      this.showToast(err.message);
    } finally {
      this.gbpBusy = false;
      this.dom.btnGbpSearch.disabled = false;
    }
  }

  async linkGbp(placeId, placeQuery = "") {
    if (!this.seoHost || !placeId) return;
    this.gbpBusy = true;
    try {
      const data = await GbpModule.link(this.seoHost, placeId, placeQuery);
      this.gbpData.set(this.seoHost, data);
      this.dom.gbpSearchWrap.hidden = true;
      this.dom.gbpResults.hidden = true;
      await this.loadSeoHost(this.seoHost, false);
      this.showToast("Google Maps vinculado");
      this.refreshAuditStatus();
    } catch (err) {
      this.showToast(err.message);
    } finally {
      this.gbpBusy = false;
      this.renderGbpPanel();
    }
  }

  #seoNotice(text, tone) {
    this.dom.seoNotice.hidden = false;
    this.dom.seoNotice.className = `notice${tone ? ` notice--${tone}` : ""}`;
    this.dom.seoNotice.textContent = text;
  }

  /** Banner sticky cuando hay páginas fuera del índice u otros críticos. */
  #seoCritical(state) {
    const el = this.dom.seoCritical;
    if (!state || (!state.notIndexed && !state.criticalSignals?.length)) {
      el.hidden = true;
      el.innerHTML = "";
      return;
    }

    const parts = [];
    if (state.notIndexed > 0) {
      parts.push(
        state.notIndexed === 1
          ? "1 página fuera del índice"
          : `${state.notIndexed} páginas fuera del índice`
      );
    }
    const other = (state.criticalSignals || []).filter(
      (s) => s.kind !== "site-noindex" && s.kind !== "noindex"
    );
    if (other.length && !state.notIndexed) {
      parts.push(
        `${other.length} alerta${other.length === 1 ? "" : "s"} crítica${other.length === 1 ? "" : "s"}`
      );
    }
    if (state.partial) parts.push("inspección incompleta");

    const closing = state.notIndexed > 0
      ? "Sin indexación no hay tráfico orgánico."
      : "Revisar antes de cerrar el día.";

    el.hidden = false;
    el.innerHTML = "";
    const title = document.createElement("strong");
    title.textContent = "Incidente grave";
    const detail = document.createElement("span");
    detail.textContent = `${parts.join(" · ")}. ${closing}`;
    el.append(title, detail);
  }

  #seoHostScore(host) {
    const data = SeoStore.get(host);
    const critical = this.visibleSignals(host).filter((s) => s.severity >= 3).length;
    const notIndexed = Number(data?.inventory?.notIndexed || 0);
    if (data?.error) return 100;
    return notIndexed * 10 + critical;
  }

  renderSeoPicker(hosts) {
    this.dom.seoClients.innerHTML = "";
    const q = this.seoPickerQuery;
    const filter = this.seoFilter || "all";
    const starsOf = (host) => this.seoHealthFor(host).stars;
    const filtered = hosts.filter(({ host, label, rankRentId }) => {
      if (q && !(host.includes(q) || String(label || "").toLowerCase().includes(q))) return false;
      const n = starsOf(host);
      if (filter === "action") return n >= 1 && n <= 3;
      if (filter === "keep") return n === 5;
      if (filter === "rr") return Boolean(rankRentId);
      return true;
    });

    if (this.dom.seoPickerSearchWrap) {
      this.dom.seoPickerSearchWrap.hidden = hosts.length < 8;
    }
    this.#paintSeoFilter(hosts);

    // Menos estrellas primero (lo que pide mano); sin calificar al final; 5★ abajo de lo calificado.
    const rank = (host) => {
      const n = starsOf(host);
      return n === 0 ? 6 : n;
    };
    const byUrgency = (a, b) => rank(a.host) - rank(b.host)
      || this.#seoHostScore(b.host) - this.#seoHostScore(a.host)
      || String(a.label).localeCompare(String(b.label));
    const linked = filtered.filter((h) => h.clientId && !h.rankRentId).sort(byUrgency);
    const rankRentHosts = filtered.filter((h) => h.rankRentId).sort(byUrgency);
    const unlinked = filtered.filter((h) => !h.clientId && !h.rankRentId).sort(byUrgency);

    const fragment = document.createDocumentFragment();
    const appendGroup = (title, items) => {
      if (!items.length) return;
      const group = document.createElement("div");
      group.className = "site-picker__group";
      const heading = document.createElement("p");
      heading.className = "site-picker__label";
      heading.textContent = title;
      group.appendChild(heading);
      items.forEach((entry) => group.appendChild(this.#seoChip(entry)));
      fragment.appendChild(group);
    };

    appendGroup("Clientes", linked);
    appendGroup("Rank & Rent", rankRentHosts);
    appendGroup("Sin vincular", unlinked);

    if (!filtered.length) {
      const empty = document.createElement("p");
      empty.className = "site-picker__empty";
      empty.textContent = q ? "Ningún sitio coincide con la búsqueda." : "Sin sitios.";
      fragment.appendChild(empty);
    }

    this.dom.seoClients.appendChild(fragment);
  }

  #paintSeoFilter(hosts) {
    const bar = this.dom.seoFilter;
    if (!bar) return;
    bar.hidden = hosts.length < 2;
    const counts = {
      all: hosts.length,
      action: hosts.filter((h) => { const n = this.seoHealthFor(h.host).stars; return n >= 1 && n <= 3; }).length,
      keep: hosts.filter((h) => this.seoHealthFor(h.host).stars === 5).length,
      rr: hosts.filter((h) => h.rankRentId).length,
    };
    const active = this.seoFilter || "all";
    bar.querySelectorAll("[data-seo-filter]").forEach((btn) => {
      const key = btn.dataset.seoFilter;
      btn.classList.toggle("is-active", key === active);
      btn.setAttribute("aria-selected", String(key === active));
      const n = btn.querySelector("em");
      if (n) n.textContent = String(counts[key] ?? 0);
    });
  }

  #seoChip({ host, label, clientId, alias, rankRentId }) {
    const data = SeoStore.get(host);
    const critical = this.visibleSignals(host).filter((s) => s.severity >= 3).length;
    const notIndexed = Number(data?.inventory?.notIndexed || 0);

    const orphan = !clientId && !rankRentId;
    const health = this.seoHealthFor(host);
    const wrap = document.createElement("div");
    wrap.className = `site-chip-wrap${orphan ? " is-orphan" : ""}`;

    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = `site-chip${host === this.seoHost ? " is-active" : ""}${notIndexed ? " is-critical" : ""}${orphan ? " is-orphan" : ""}${health.doNotTouch ? " is-keep" : ""}`;
    btn.dataset.host = host;
    btn.setAttribute("role", "tab");
    btn.setAttribute("aria-selected", String(host === this.seoHost));

    const name = document.createElement("strong");
    name.textContent = label;
    const domain = document.createElement("small");
    domain.textContent = host;
    const starsRow = document.createElement("span");
    starsRow.className = "site-chip__stars";
    starsRow.innerHTML = SeoStars.html(health) + (health.stars ? `<b>${health.advice}</b>` : "");
    btn.append(name, domain, starsRow);

    if (orphan) {
      const tag = document.createElement("em");
      tag.className = "site-chip__tag";
      tag.textContent = "Sin cliente";
      btn.appendChild(tag);
    } else if (rankRentId) {
      const tag = document.createElement("em");
      tag.className = "site-chip__tag";
      tag.textContent = "R&R";
      btn.appendChild(tag);
    } else if (alias) {
      const tag = document.createElement("em");
      tag.className = "site-chip__tag";
      tag.textContent = "Alias";
      btn.appendChild(tag);
    }

    if (data?.error) {
      const badge = document.createElement("span");
      badge.className = "site-chip__badge site-chip__badge--issue";
      badge.textContent = "!";
      btn.appendChild(badge);
    } else if (!data) {
      const badge = document.createElement("span");
      badge.className = "site-chip__badge site-chip__badge--idle";
      badge.textContent = "…";
      btn.appendChild(badge);
    }

    wrap.appendChild(btn);
    if (orphan) {
      const create = document.createElement("button");
      create.type = "button";
      create.className = "site-chip__create";
      create.dataset.createHost = host;
      create.textContent = "Crear";
      wrap.appendChild(create);
    }
    return wrap;
  }

  renderSeoMetrics(data) {
    const periods = GscModule.periodsOf(data);
    if (!periods.some((p) => p.id === this.seoPeriod)) {
      this.seoPeriod = periods[0]?.id || "28d";
    }
    this.renderSeoPeriodToggle(periods);

    const period = GscModule.periodOf(data, this.seoPeriod);
    const totals = period?.totals || data.totals || {};
    const delta = period?.delta || data.totalsDelta || {};
    const range = period?.range || data.range;

    if (range?.start) {
      const label = period?.label || "28 días";
      const fullAt = Number(data.fullFetchedAt || data.fetchedAt || 0);
      const radarAt = Number(data.radarRefreshedAt || 0);
      const partial = Boolean(data.isPartialRadar || data.radarRefresh);
      let cacheLabel = "";
      if (partial && radarAt > 0 && fullAt > 0) {
        cacheLabel = ` · parcial radar ${SeoAuditModule.fmtStampShort(radarAt)} · completo ${SeoAuditModule.fmtStampShort(fullAt)}`;
      } else if (fullAt > 0) {
        cacheLabel = ` · actualizado ${SeoAuditModule.fmtStamp(fullAt)}`;
      } else if (data.cached) {
        cacheLabel = " · caché";
      }
      this.dom.seoRange.textContent = `${label} · ${range.start} → ${range.end}${cacheLabel}`;
      if (fullAt > 0) {
        this.dom.seoRange.title = partial
          ? `Radar: ${SeoAuditModule.fmtStamp(radarAt)}\nBarrido completo: ${SeoAuditModule.fmtStamp(fullAt)}`
          : `Barrido completo: ${SeoAuditModule.fmtStamp(fullAt)}`;
      }
    }

    this.animateValue(this.dom.seoClicks, Number(totals.clicks || 0), (v) => GscModule.fmt(v));
    this.animateValue(this.dom.seoImpressions, Number(totals.impressions || 0), (v) => GscModule.fmt(v));
    this.animateValue(this.dom.seoCtr, Number(totals.ctr || 0), (v) => GscModule.pct(v));
    this.animateValue(this.dom.seoPosition, Number(totals.position || 0), (v) => GscModule.pos(v));

    const pairs = [
      [this.dom.seoClicksDelta, delta.clicks, {}],
      [this.dom.seoImpressionsDelta, delta.impressions, {}],
      [this.dom.seoCtrDelta, delta.ctr, { percent: true }],
      [this.dom.seoPositionDelta, delta.position, { position: true }],
    ];
    pairs.forEach(([el, value, opts]) => {
      const { text, cls } = GscModule.delta(value, opts);
      el.textContent = text;
      el.className = cls;
    });

    this.renderSpark(data.daily || [], period?.days || 28);
  }

  renderSeoPeriodToggle(periods) {
    const available = new Set(periods.map((p) => p.id));
    this.dom.seoPeriodToggle.querySelectorAll("[data-period]").forEach((btn) => {
      const id = btn.dataset.period;
      btn.classList.toggle("is-active", id === this.seoPeriod);
      btn.disabled = !available.has(id);
      btn.title = available.has(id) ? "" : "Pulsa Actualizar para cargar este rango";
    });
  }

  renderSpark(daily, days = 28, target = null) {
    const el = target || this.dom.seoSpark;
    if (!el) return;
    el.innerHTML = "";
    el.classList.remove("spark--svg");
    if (!daily.length) return;
    const rows = this.#sparkRows(daily, days);
    if (!rows.length) return;

    const compact = el.classList.contains("spark--drawer");
    const W = compact ? 360 : 840;
    const H = compact ? 84 : 132;
    const padL = compact ? 8 : 14;
    const padR = compact ? 8 : 14;
    const padT = compact ? 14 : 20;
    const padB = compact ? 18 : 24;
    const innerW = W - padL - padR;
    const innerH = H - padT - padB;
    const max = Math.max(...rows.map((d) => Number(d.clicks) || 0), 1);
    const totalClicks = rows.reduce((s, d) => s + (Number(d.clicks) || 0), 0);
    const gradId = `sparkGrad-${compact ? "d" : "m"}-${Math.random().toString(36).slice(2, 7)}`;

    const pts = rows.map((d, i) => {
      const x = rows.length === 1 ? padL + innerW / 2 : padL + (i / (rows.length - 1)) * innerW;
      const clicks = Number(d.clicks) || 0;
      const y = padT + innerH - (clicks / max) * innerH;
      return { x, y, clicks, impressions: Number(d.impressions || 0), date: d.date || "" };
    });

    // Curva Catmull-Rom suavizada con clamp vertical para nunca caer bajo el eje X.
    const smoothPath = (points) => {
      if (points.length === 1) return `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;
      let d = `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;
      const floorY = padT + innerH;
      const clampY = (y) => Math.max(padT, Math.min(floorY, y));
      for (let i = 0; i < points.length - 1; i++) {
        const p0 = points[Math.max(0, i - 1)];
        const p1 = points[i];
        const p2 = points[i + 1];
        const p3 = points[Math.min(points.length - 1, i + 2)];
        const cp1x = p1.x + (p2.x - p0.x) / 6;
        const cp1y = clampY(p1.y + (p2.y - p0.y) / 6);
        const cp2x = p2.x - (p3.x - p1.x) / 6;
        const cp2y = clampY(p2.y - (p3.y - p1.y) / 6);
        d += ` C ${cp1x.toFixed(1)} ${cp1y.toFixed(1)}, ${cp2x.toFixed(1)} ${cp2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
      }
      return d;
    };

    const lineD = smoothPath(pts);
    const baseY = (padT + innerH).toFixed(1);
    const areaD = `${lineD} L ${pts[pts.length - 1].x.toFixed(1)} ${baseY} L ${pts[0].x.toFixed(1)} ${baseY} Z`;
    const midY = (padT + innerH / 2).toFixed(1);
    const fmtDate = (iso) => {
      if (!iso) return "";
      const [y, m, d] = iso.split("-");
      return d && m ? `${d}/${m}` : iso;
    };
    const firstLabel = fmtDate(pts[0].date);
    const midLabel = fmtDate(pts[Math.floor(pts.length / 2)].date);
    const lastLabel = fmtDate(pts[pts.length - 1].date);

    el.classList.add("spark--svg");
    el.innerHTML = `
      <div class="spark-svg__head">
        <span class="spark-svg__title">${compact ? "Tendencia 28d" : "Clics diarios"}</span>
        <span class="spark-svg__meta">Máx ${GscModule.fmt(max)} · Total ${GscModule.fmt(totalClicks)}</span>
      </div>
      <div class="spark-svg__stage">
        <svg class="spark-svg__canvas" viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" role="img" aria-label="Tendencia de clics">
          <defs>
            <linearGradient id="${gradId}" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#15803D" stop-opacity="0.24" />
              <stop offset="100%" stop-color="#15803D" stop-opacity="0.01" />
            </linearGradient>
          </defs>
          <line class="spark-svg__grid" x1="${padL}" y1="${padT}" x2="${W - padR}" y2="${padT}" />
          <line class="spark-svg__grid" x1="${padL}" y1="${midY}" x2="${W - padR}" y2="${midY}" />
          <line class="spark-svg__grid spark-svg__grid--base" x1="${padL}" y1="${baseY}" x2="${W - padR}" y2="${baseY}" />
          <path class="spark-svg__area" d="${areaD}" fill="url(#${gradId})" />
          <path class="spark-svg__line" d="${lineD}" pathLength="1" />
          <line class="spark-svg__cross" x1="0" y1="${padT}" x2="0" y2="${baseY}" hidden />
          <circle class="spark-svg__halo" cx="0" cy="0" r="7" hidden />
          <circle class="spark-svg__dot" cx="0" cy="0" r="3.5" hidden />
        </svg>
        <div class="spark-svg__tip" hidden></div>
      </div>
      <div class="spark-svg__axis">
        <span>${this.#esc(firstLabel)}</span>
        <span>${this.#esc(midLabel)}</span>
        <span>${this.#esc(lastLabel)}</span>
      </div>
    `;

    const stage = el.querySelector(".spark-svg__stage");
    const svg = el.querySelector(".spark-svg__canvas");
    const cross = el.querySelector(".spark-svg__cross");
    const halo = el.querySelector(".spark-svg__halo");
    const dot = el.querySelector(".spark-svg__dot");
    const tip = el.querySelector(".spark-svg__tip");
    if (!stage || !svg || !cross || !halo || !dot || !tip) return;

    const showPoint = (clientX) => {
      const rect = svg.getBoundingClientRect();
      if (!rect.width) return;
      const ratio = Math.max(0, Math.min(1, (clientX - rect.left) / rect.width));
      const idx = Math.round(ratio * (pts.length - 1));
      const p = pts[idx];
      if (!p) return;
      cross.setAttribute("x1", p.x.toFixed(1));
      cross.setAttribute("x2", p.x.toFixed(1));
      cross.hidden = false;
      halo.setAttribute("cx", p.x.toFixed(1));
      halo.setAttribute("cy", p.y.toFixed(1));
      halo.hidden = false;
      dot.setAttribute("cx", p.x.toFixed(1));
      dot.setAttribute("cy", p.y.toFixed(1));
      dot.hidden = false;

      const impLine = p.impressions > 0 ? ` · ${GscModule.fmt(p.impressions)} imp.` : "";
      tip.innerHTML = `<em>${this.#esc(p.date)}</em><strong>${GscModule.fmt(p.clicks)} clics</strong><span>${impLine}</span>`;
      tip.hidden = false;
      const pctX = (p.x / W) * 100;
      tip.style.left = `${Math.max(12, Math.min(88, pctX))}%`;
    };

    stage.addEventListener("pointermove", (ev) => showPoint(ev.clientX));
    stage.addEventListener("pointerdown", (ev) => showPoint(ev.clientX));
    stage.addEventListener("pointerleave", () => {
      cross.hidden = true;
      halo.hidden = true;
      dot.hidden = true;
      tip.hidden = true;
    });
  }

  #sparkRows(daily, days) {
    const sliced = daily.slice(-Math.max(days, 1));
    if (sliced.length <= 64) return sliced;
    const weeks = new Map();
    sliced.forEach((day) => {
      const dt = new Date(`${day.date}T00:00:00Z`);
      if (Number.isNaN(dt.getTime())) return;
      dt.setUTCDate(dt.getUTCDate() - dt.getUTCDay());
      const key = dt.toISOString().slice(0, 10);
      const prev = weeks.get(key) || { date: key, clicks: 0, impressions: 0 };
      prev.clicks += Number(day.clicks) || 0;
      prev.impressions += Number(day.impressions) || 0;
      weeks.set(key, prev);
    });
    return [...weeks.values()];
  }

  renderSeoInventory(data) {
    const inv = data?.inventory;
    if (!inv?.total) {
      this.dom.seoInventory.hidden = true;
      return;
    }

    const cells = [
      { label: "Páginas", value: inv.total },
      { label: "Con tráfico", value: inv.withData, tone: "ok" },
      { label: "Sin impresiones", value: inv.noData, tone: inv.noData ? "warn" : "" },
      { label: "Indexadas", value: `${inv.indexed}/${inv.checked || 0}`, tone: "ok" },
      {
        label: "Fuera del índice",
        value: inv.notIndexed,
        tone: inv.notIndexed ? "bad" : "",
        critical: inv.notIndexed > 0,
      },
    ];
    if (inv.unchecked > 0) {
      cells.push({ label: "Sin inspeccionar", value: inv.unchecked, tone: "warn" });
    }

    this.dom.seoInventory.hidden = false;
    this.dom.seoInventory.innerHTML = "";
    const fragment = document.createDocumentFragment();
    cells.forEach((cell) => {
      const box = document.createElement("div");
      box.className = `inventory__cell${cell.tone ? ` is-${cell.tone}` : ""}${cell.critical ? " is-critical" : ""}`;
      const value = document.createElement("strong");
      value.textContent = String(cell.value);
      const label = document.createElement("span");
      label.textContent = cell.label;
      box.append(value, label);
      fragment.appendChild(box);
    });
    this.dom.seoInventory.appendChild(fragment);
  }

  renderSeoSignals(data) {
    const signals = this.visibleSignals(this.seoHost, data?.signals || []);
    this.dom.seoSignals.innerHTML = "";
    if (this.dom.seoSitewide) this.dom.seoSitewide.innerHTML = "";
    const hasSite = Boolean(data?.totals);
    this.dom.seoSignalsEmpty.hidden = signals.length > 0 || !hasSite;
    if (this.dom.pageBoard) this.dom.pageBoard.hidden = !hasSite && signals.length === 0;

    const sitewide = [];
    const groups = new Map();
    signals.forEach((signal) => {
      if (!signal.url) {
        sitewide.push(signal);
        return;
      }
      if (!groups.has(signal.url)) groups.set(signal.url, []);
      groups.get(signal.url).push(signal);
    });

    const ranked = [...groups.entries()].sort((a, b) => {
      const score = (list) => list.reduce((sum, signal) => sum + (Number(signal.severity) || 1), 0);
      return score(b[1]) - score(a[1]);
    });

    if (this.dom.seoSitewide) {
      this.dom.seoSitewide.hidden = sitewide.length === 0;
      sitewide.forEach((signal) => {
        this.dom.seoSitewide.appendChild(this.#signalRow(signal));
      });
    }

    const fragment = document.createDocumentFragment();
    ranked.forEach(([url, list]) => {
      const li = document.createElement("li");
      li.className = "page-attn";
      const head = document.createElement("header");
      const link = document.createElement("a");
      link.href = url;
      link.target = "_blank";
      link.rel = "noopener";
      link.textContent = GscModule.pagePath(url);
      const score = document.createElement("strong");
      score.textContent = `${list.length} señal${list.length === 1 ? "" : "es"}`;
      head.append(link, score);
      const body = document.createElement("ul");
      list.forEach((signal) => body.appendChild(this.#signalRow(signal)));
      li.append(head, body);
      fragment.appendChild(li);
    });
    this.dom.seoSignals.appendChild(fragment);
  }

  #signalRow(signal) {
    const li = document.createElement("li");
    li.className = "page-attn__signal";
    const title = document.createElement("strong");
    title.textContent = signal.title || "";
    const detail = document.createElement("p");
    detail.textContent = [signal.detail, signal.metric].filter(Boolean).join(" · ");
    const actions = document.createElement("div");
    actions.className = "page-attn__actions";
    const page = (SeoStore.get(this.seoHost)?.pages || []).find((row) => row.url === signal.url);
    if (signal.url && page && GscModule.pageCanResubmit(page)) {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "chip-btn";
      btn.dataset.act = "index-url";
      btn.dataset.value = `${this.seoHost}|${signal.url}`;
      btn.textContent = "Reenviar sitemap";
      actions.appendChild(btn);
    }
    if (signal.url) {
      const open = document.createElement("a");
      open.className = "chip-btn";
      open.href = signal.url;
      open.target = "_blank";
      open.rel = "noopener";
      open.textContent = "Abrir";
      actions.appendChild(open);
    }
    const dismiss = document.createElement("button");
    dismiss.type = "button";
    dismiss.className = "chip-btn chip-btn--subtle";
    dismiss.dataset.act = "dismiss";
    dismiss.dataset.value = Agenda.seoKey(this.seoHost, signal.id);
    dismiss.textContent = "Descartar";
    actions.appendChild(dismiss);
    li.append(title, detail, actions);
    return li;
  }

  switchSeoTab(name) {
    const root = this.dom.seoEvidence;
    if (!root) return;
    root.querySelectorAll("[data-seo-tab]").forEach((btn) => {
      const on = btn.dataset.seoTab === name;
      btn.classList.toggle("is-active", on);
      btn.setAttribute("aria-selected", on ? "true" : "false");
    });
    root.querySelectorAll("[data-seo-pane]").forEach((pane) => {
      const on = pane.dataset.seoPane === name;
      pane.hidden = !on;
      pane.classList.toggle("is-active", on);
    });
  }

  renderEvidence() {
    const status = this.seoHost ? this.auditData.get(this.seoHost) : null;
    const board = status?.board || {};
    const insights = status?.audit?.insights || {};
    this.syncSerpMonitorForm(status);
    this.renderSerpBoard(board.serp || []);
    this.renderDecant(insights.decant || []);
    this.renderFindingFilters();
    this.renderFindingCatalog(board.findings || []);
    this.renderPageCards(board.cards || []);
    this.renderHostTools(board);
  }

  syncSerpMonitorForm(status) {
    if (!this.dom.serpMonitorForm) return;
    const data = this.seoHost ? SeoStore.get(this.seoHost) : null;
    const boardHost = status?.board?.host || {};
    const loc = status?.serpLocation || {};
    const firstPack = status?.board?.serp?.[0] || null;
    if (this.dom.serpMonitorKeyword && document.activeElement !== this.dom.serpMonitorKeyword) {
      this.dom.serpMonitorKeyword.value = data?.seoKeyword || boardHost.seoKeyword || firstPack?.keyword || "";
    }
    if (this.dom.serpMonitorLocation && document.activeElement !== this.dom.serpMonitorLocation) {
      const name = data?.locationName || boardHost.locationName || loc.configuredName || loc.effectiveName || loc.effectiveLabel || "Chile";
      this.dom.serpMonitorLocation.value = name;
    }
    if (this.dom.serpMonitorLocationCode && document.activeElement !== this.dom.serpMonitorLocation) {
      const code = Number(data?.locationCode || boardHost.locationCode || loc.configuredCode || loc.effectiveCode || 0);
      this.dom.serpMonitorLocationCode.value = code > 0 ? String(code) : "";
    }
    if (this.dom.btnSerpMonitorSave) {
      this.dom.btnSerpMonitorSave.disabled = this.serpMonitorBusy || !this.seoHost;
      this.dom.btnSerpMonitorSave.textContent = this.serpMonitorBusy ? "Midiendo…" : "Medir keyword";
    }
  }

  queueSerpMonitorCity() {
    const input = this.dom.serpMonitorLocation;
    if (!input) return;
    const query = input.value.trim();
    clearTimeout(this.serpCityTimer);
    if (query.length < 2) {
      if (this.dom.serpMonitorLocationList) this.dom.serpMonitorLocationList.hidden = true;
      input.setAttribute("aria-expanded", "false");
      return;
    }
    this.serpCityTimer = setTimeout(() => this.searchSerpMonitorCities(query), 220);
  }

  async searchSerpMonitorCities(query) {
    const client = this.clientForHost(this.seoHost);
    const list = this.dom.serpMonitorLocationList;
    const seq = ++this.serpCitySeq;
    const paint = (matches) => {
      if (!list || seq !== this.serpCitySeq) return;
      list.replaceChildren();
      const rows = matches.length
        ? matches
        : (/chile/i.test(query) ? [{ location_code: 2152, location_name: "Chile", label: "Chile" }] : []);
      if (!rows.length) {
        list.hidden = true;
        this.dom.serpMonitorLocation?.setAttribute("aria-expanded", "false");
        return;
      }
      rows.forEach((match) => {
        const item = document.createElement("li");
        const btn = document.createElement("button");
        btn.type = "button";
        const canonical = match.location_name || match.label || String(match.location_code);
        btn.textContent = canonical;
        btn.addEventListener("mousedown", (e) => {
          e.preventDefault();
          if (this.dom.serpMonitorLocationCode) {
            this.dom.serpMonitorLocationCode.value = String(match.location_code || "");
          }
          if (this.dom.serpMonitorLocation) {
            this.dom.serpMonitorLocation.value = canonical;
            this.dom.serpMonitorLocation.setAttribute("aria-expanded", "false");
          }
          list.hidden = true;
        });
        item.appendChild(btn);
        list.appendChild(item);
      });
      list.hidden = false;
      this.dom.serpMonitorLocation?.setAttribute("aria-expanded", "true");
    };
    if (!client?.id && !this.seoHost) {
      paint([]);
      return;
    }
    try {
      const qs = new URLSearchParams({
        action: "locations",
        proyecto_id: client?.id || "",
        host: this.seoHost || "",
        q: query,
      });
      const data = await this.motorRequest(`./api/compile_growth_plan.php?${qs}`, {
        headers: { Accept: "application/json" },
      });
      paint(data.matches || []);
    } catch {
      paint([]);
    }
  }

  async handleSerpMonitorSubmit(e) {
    e.preventDefault();
    const host = this.seoHost;
    if (!host || this.serpMonitorBusy) return;
    const keyword = (this.dom.serpMonitorKeyword?.value || "").trim().replace(/\s+/g, " ");
    if (keyword.length < 2) {
      this.showToast("Ingresa una keyword de al menos 2 caracteres.");
      this.dom.serpMonitorKeyword?.focus();
      return;
    }
    const rawLoc = (this.dom.serpMonitorLocation?.value || "").trim();
    const locationName = rawLoc.replace(/\s*,\s*/g, ",");
    let locationCode = Number(this.dom.serpMonitorLocationCode?.value || 0);
    if (!locationName) {
      locationCode = 0;
    } else if (/^chile$/i.test(locationName)) {
      locationCode = 2152;
    }
    this.serpMonitorBusy = true;
    this.syncSerpMonitorForm(this.auditData.get(host));
    try {
      const storeData = SeoStore.get(host) || {};
      const sitemapUrl = this.dom.gscSitemapUrl?.value.trim() || storeData?.diagnostics?.sitemapUrl || "";
      const pages = this.dom.gscPages?.value
        ? GscModule.parsePages(this.dom.gscPages.value)
        : (storeData?.pages || []).filter((p) => p.label && p.label !== p.url).map((p) => ({ url: p.url, label: p.label }));
      const ga4Property = this.dom.gscGa4Property?.value.trim() || storeData?.ga4Property || "";
      await GscModule.saveConfig({
        host,
        sitemapUrl,
        pages,
        ga4Property,
        seoKeyword: keyword,
        locationCode,
        locationName: /^chile$/i.test(locationName) ? "Chile" : locationName,
      });
      if (storeData && typeof storeData === "object") {
        storeData.seoKeyword = keyword;
        storeData.locationCode = locationCode;
        storeData.locationName = /^chile$/i.test(locationName) ? "Chile" : locationName;
        SeoStore.set(host, storeData);
      }
      if (this.dom.gscSeoKeyword) this.dom.gscSeoKeyword.value = keyword;
      if (this.dom.gscLocationCode) this.dom.gscLocationCode.value = locationCode ? String(locationCode) : "";
      if (this.dom.gscLocationName) this.dom.gscLocationName.value = /^chile$/i.test(locationName) ? "Chile" : locationName;
      if (this.dom.gscLocationQuery) this.dom.gscLocationQuery.value = /^chile$/i.test(locationName) ? "Chile" : locationName;

      const nextStatus = await SeoAuditModule.serpSync(host, this.githubRepoForHost(host), this.auditFocus);
      if (host === this.seoHost && nextStatus?.ok) {
        this.auditData.set(host, nextStatus);
        this.renderEvidence();
        this.renderAutoHealth();
        this.paintSourceBar();
        if (this.apiInspectorOpen && this.apiInspectorSource === "serp") {
          this.paintApiInspector("serp");
        }
      }
      if (nextStatus?.serpError) {
        this.showToast(nextStatus.serpError, 4500);
      } else {
        this.showToast(`SERP medido para «${keyword}»`);
      }
    } catch (err) {
      this.showToast(err.message || "No se pudo medir la keyword", 4200);
    } finally {
      this.serpMonitorBusy = false;
      this.syncSerpMonitorForm(this.auditData.get(host));
    }
  }

  renderSerpBoard(packs) {
    const root = this.dom.serpBoard;
    if (!root) return;
    root.replaceChildren();
    if (!packs.length) {
      const empty = document.createElement("p");
      empty.className = "signal-empty";
      empty.textContent = "Define una keyword y ubicación arriba o sincroniza el sitio para medir el Top 5 orgánico, AI Overview y People Also Ask.";
      root.appendChild(empty);
      return;
    }
    packs.forEach((pack) => {
      const card = document.createElement("article");
      card.className = "serp-card";
      const title = document.createElement("h3");
      const locDisplay = pack.locationName || pack.locationLabel || "";
      title.textContent = `${pack.keyword || "Keyword"}${locDisplay ? ` · ${locDisplay}` : ""}`;
      const meta = document.createElement("p");
      meta.className = "kw__meta";
      const pos = pack.position ? `#${pack.position}` : ">10 (fuera del top 10)";
      const cited = pack.aiOverview?.cited ? "citado en AI Overview" : pack.aiOverview?.present ? "AI Overview sin cita" : "sin AI Overview";
      meta.textContent = `${pos} · ${pack.localPack ? "Local Pack" : "sin Local Pack"} · ${cited}`;
      card.append(title, meta);
      const cleanQuote = AppController.cleanAiExcerpt(pack.aiOverview?.excerpt || "", 360);
      if (cleanQuote) {
        const quote = document.createElement("p");
        quote.className = "serp-card__quote";
        quote.textContent = cleanQuote;
        card.appendChild(quote);
      }
      const rows = Array.isArray(pack.rows) ? pack.rows : [];
      const oursRow = rows.find((r) => r?.role === "ours");
      if (oursRow && (oursRow.h1 || oursRow.words != null)) {
        const ownMeta = document.createElement("p");
        ownMeta.className = "serp-card__ours-meta";
        const parts = [];
        if (oursRow.h1) parts.push(`Tu H1: ${oursRow.h1}`);
        if (oursRow.words != null) parts.push(`Palabras en tu página: ${GscModule.fmt(oursRow.words)}`);
        ownMeta.textContent = parts.join(" · ");
        card.appendChild(ownMeta);
      }
      if (pack.peopleAlsoAsk?.length) {
        const list = document.createElement("ul");
        list.className = "serp-card__paa";
        pack.peopleAlsoAsk.forEach((question) => {
          const li = document.createElement("li");
          li.textContent = question;
          list.appendChild(li);
        });
        card.appendChild(list);
      }
      if (rows.length) {
        const wrap = document.createElement("div");
        wrap.className = "seo-table-wrap";
        const table = document.createElement("table");
        table.className = "seo-table";
        table.innerHTML = "<thead><tr><th>Pos.</th><th>Dominio</th><th>Title</th><th>Descripción (Snippet)</th></tr></thead>";
        const body = document.createElement("tbody");
        rows.forEach((row) => {
          const tr = document.createElement("tr");
          const isOurs = row.role === "ours";
          if (isOurs) tr.className = "is-ours";

          const posTd = document.createElement("td");
          posTd.textContent = row.rankLabel || (row.rank != null ? `#${row.rank}` : (isOurs ? ">10" : "—"));

          const domTd = document.createElement("td");
          const domLabel = row.domain || this.seoHost || "—";
          if (row.url) {
            const link = document.createElement("a");
            link.href = row.url;
            link.target = "_blank";
            link.rel = "noopener";
            link.className = "serp-domain-link";
            link.textContent = domLabel;
            domTd.appendChild(link);
          } else {
            domTd.textContent = domLabel;
          }
          if (isOurs) {
            const badge = document.createElement("span");
            badge.className = "seo-tag is-good";
            badge.textContent = "Tú";
            domTd.append(" ", badge);
          }

          const titleTd = document.createElement("td");
          titleTd.textContent = row.title || "—";

          const snipTd = document.createElement("td");
          snipTd.className = "serp-snippet";
          snipTd.textContent = AppController.clipSnippet(row.description || "", 120) || "—";

          tr.append(posTd, domTd, titleTd, snipTd);
          body.appendChild(tr);
        });
        table.appendChild(body);
        wrap.appendChild(table);
        card.appendChild(wrap);
      }
      root.appendChild(card);
    });
  }

  renderDecant(rows) {
    const root = this.dom.decantList;
    if (!root) return;
    root.replaceChildren();
    if (!rows.length) return;
    const heading = document.createElement("h3");
    heading.textContent = "Sprint decantado";
    root.appendChild(heading);
    const list = document.createElement("ul");
    list.className = "decant-list";
    rows.forEach((row) => {
      const li = document.createElement("li");
      const title = document.createElement("strong");
      title.textContent = row.kind || row.id || "";
      const count = Number(row.urlCount || 1);
      const meta = document.createElement("span");
      meta.textContent = count > 1 ? `${count} URLs` : (row.path || "");
      li.append(title, meta);
      (row.sampleUrls || []).slice(0, 5).forEach((url) => {
        const sample = document.createElement("small");
        sample.textContent = url;
        li.appendChild(sample);
      });
      list.appendChild(li);
    });
    root.appendChild(list);
  }

  renderFindingFilters() {
    const root = this.dom.findingFilters;
    if (!root || root.childElementCount) {
      root?.querySelectorAll("[data-finding-cat], [data-finding-state]").forEach((btn) => {
        const on = btn.dataset.findingCat
          ? btn.dataset.findingCat === this.findingCat
          : btn.dataset.findingState === this.findingState;
        btn.classList.toggle("is-active", on);
      });
      return;
    }
    const cats = ["all", "index", "demand", "onpage", "conversion", "speed", "local", "geo", "code"];
    const states = [["pending", "Pendiente"], ["done", "Hecho"], ["all", "Todos"]];
    cats.forEach((cat) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "period-toggle__btn";
      btn.dataset.findingCat = cat;
      btn.textContent = cat === "all" ? "Todas" : cat;
      btn.classList.toggle("is-active", cat === this.findingCat);
      root.appendChild(btn);
    });
    states.forEach(([value, label]) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "period-toggle__btn";
      btn.dataset.findingState = value;
      btn.textContent = label;
      btn.classList.toggle("is-active", value === this.findingState);
      root.appendChild(btn);
    });
  }

  renderFindingCatalog(findings) {
    const root = this.dom.findingCatalog;
    if (!root) return;
    root.replaceChildren();
    const rows = findings.filter((item) => {
      if (this.findingCat !== "all" && item.category !== this.findingCat) return false;
      const done = item.status === "applied" || item.status === "verified";
      if (this.findingState === "pending") return !done;
      if (this.findingState === "done") return done;
      return true;
    });
    if (!rows.length) {
      const empty = document.createElement("li");
      empty.className = "signal-empty";
      empty.textContent = findings.length ? "Ningún hallazgo con ese filtro." : "El catálogo aparece con el dossier del sitio.";
      root.appendChild(empty);
      return;
    }
    rows.forEach((item) => {
      const li = document.createElement("li");
      li.className = item.status === "pending" ? "" : "is-done";
      const title = document.createElement("strong");
      title.textContent = item.title || item.kind || item.id;
      const tags = document.createElement("span");
      tags.className = "seo-tag";
      tags.textContent = `${item.category || "—"} · ${item.status === "pending" ? "pendiente" : "hecho"}`;
      li.append(title, tags);
      if (item.line) {
        const line = document.createElement("p");
        line.textContent = item.line;
        li.appendChild(line);
      }
      root.appendChild(li);
    });
  }

  renderPageCards(cards) {
    const root = this.dom.pageCards;
    if (!root) return;
    root.replaceChildren();
    cards.slice(0, 12).forEach((card) => {
      const details = document.createElement("details");
      details.className = "page-card";
      const summary = document.createElement("summary");
      summary.textContent = `${card.path || "/"} · pos ${card.position || "—"} · PSI ${card.psiScore ?? "—"}`;
      const body = document.createElement("p");
      body.textContent = [card.title, card.h1, card.targetFile].filter(Boolean).join(" · ");
      details.append(summary, body);
      root.appendChild(details);
    });
  }

  renderHostTools(board) {
    const geo = board.geo || {};
    const repo = board.repo || {};
    if (this.dom.geoStatus) {
      const robots = geo.fetchedAt ? (geo.robotsOk ? "robots.txt ok" : `robots.txt ${geo.robotsStatus || "sin respuesta"}`) : "robots.txt sin leer";
      const blocked = (geo.blocked || []).length ? ` · bloquea ${(geo.blocked || []).join(", ")}` : "";
      const llms = geo.fetchedAt ? (geo.llmsOk ? "llms.txt ok" : `llms.txt ${geo.llmsStatus || "ausente"}`) : "llms.txt sin leer";
      this.dom.geoStatus.textContent = `${robots}${blocked} · ${llms}`;
    }
    if (this.dom.repoStatus) {
      const sha = repo.commitSha ? String(repo.commitSha).slice(0, 7) : "";
      const files = (repo.changedFiles || []).slice(0, 8).join(", ");
      this.dom.repoStatus.textContent = sha
        ? `Commit ${sha}${files ? ` · ${files}` : ""}`
        : "Sin commit leído";
    }
  }

  queueHostCity() {
    const input = this.dom.gscLocationQuery;
    if (!input) return;
    const query = input.value.trim();
    if (/^\d{3,}$/.test(query)) this.dom.gscLocationCode.value = query;
    clearTimeout(this.hostCityTimer);
    if (query.length < 2 || /^\d+$/.test(query)) {
      if (this.dom.gscLocationList) this.dom.gscLocationList.hidden = true;
      input.setAttribute("aria-expanded", "false");
      return;
    }
    this.hostCityTimer = setTimeout(() => this.searchHostCities(query), 220);
  }

  async searchHostCities(query) {
    const client = this.clientForHost(this.seoHost);
    const list = this.dom.gscLocationList;
    const seq = ++this.hostCitySeq;
    const paint = (matches) => {
      if (!list || seq !== this.hostCitySeq) return;
      list.replaceChildren();
      const rows = matches.length
        ? matches
        : (/chile/i.test(query) ? [{ location_code: 2152, location_name: "Chile", label: "Chile" }] : []);
      if (!rows.length) {
        list.hidden = true;
        this.dom.gscLocationQuery?.setAttribute("aria-expanded", "false");
        return;
      }
      rows.forEach((match) => {
        const item = document.createElement("li");
        const btn = document.createElement("button");
        btn.type = "button";
        const canonical = match.location_name || match.label || String(match.location_code);
        btn.textContent = canonical;
        btn.addEventListener("mousedown", (e) => {
          e.preventDefault();
          this.dom.gscLocationCode.value = String(match.location_code || "");
          if (this.dom.gscLocationName) this.dom.gscLocationName.value = canonical;
          this.dom.gscLocationQuery.value = canonical;
          this.dom.gscLocationQuery.setAttribute("aria-expanded", "false");
          list.hidden = true;
        });
        item.appendChild(btn);
        list.appendChild(item);
      });
      list.hidden = false;
      this.dom.gscLocationQuery?.setAttribute("aria-expanded", "true");
    };
    if (!client?.id && !this.seoHost) {
      paint([]);
      return;
    }
    try {
      const qs = new URLSearchParams({
        action: "locations",
        proyecto_id: client?.id || "",
        host: this.seoHost || "",
        q: query,
      });
      const data = await this.motorRequest(`./api/compile_growth_plan.php?${qs}`, {
        headers: { Accept: "application/json" },
      });
      paint(data.matches || []);
    } catch {
      paint([]);
    }
  }

  renderSeoPages(data) {
    const boardPages = this.auditData.get(this.seoHost)?.board?.pages;
    if (Array.isArray(boardPages) && boardPages.length) {
      this.renderUnifiedPages(boardPages, data);
      return;
    }
    this.setSeoTableHead(["Página", "Clics", "Imp.", "CTR", "Pos.", "Índice"]);
    const pages = data?.pages || [];
    const indexed = Number(data?.inventory?.indexed || 0);
    const checked = Number(data?.inventory?.checked || data?.inventory?.total || pages.length || 0);
    this.dom.seoPagesCount.textContent = checked
      ? `${indexed} de ${checked} indexadas`
      : "";
    this.dom.seoTableBody.innerHTML = "";
    if (!pages.length) return;

    const fragment = document.createDocumentFragment();
    pages.forEach((row) => {
      const tr = document.createElement("tr");
      if (row.error) tr.classList.add("is-blocked");

      const name = document.createElement("td");
      const link = document.createElement("a");
      link.href = row.url;
      link.target = "_blank";
      link.rel = "noopener";
      link.className = "seo-page-link";
      link.textContent = String(row.url || "").replace(/^https?:\/\/[^/]+/, "") || "/";
      name.appendChild(link);

      if (row.thermometer?.label) {
        const tag = document.createElement("span");
        tag.className = `seo-tag is-${row.thermometer.tone || "neutral"}`;
        tag.textContent = row.thermometer.label;
        name.appendChild(tag);
      }
      if (Array.isArray(row.queries) && row.queries.length) {
        const queries = document.createElement("div");
        queries.className = "seo-query-list";
        row.queries.slice(0, 3).forEach((item) => {
          const chip = document.createElement("span");
          chip.className = "seo-query";
          chip.textContent = `${item.query} · ${GscModule.fmt(item.clicks)}c`;
          queries.appendChild(chip);
        });
        name.appendChild(queries);
      }

      const current = row.current || {};
      const cell = (raw, formatter, deltaValue, opts) => {
        const td = document.createElement("td");
        if (row.error) {
          td.textContent = "—";
          return td;
        }
        td.textContent = formatter(raw);
        const { text, cls } = GscModule.delta(deltaValue, opts);
        if (text !== "sin cambio") {
          const span = document.createElement("span");
          span.className = `seo-delta ${cls}`;
          span.textContent = text;
          td.appendChild(span);
        }
        return td;
      };

      const state = document.createElement("td");
      state.className = "seo-index-cell";
      if (row.error) {
        state.textContent = "—";
      } else if (row.indexStatus?.label) {
        const badge = document.createElement("span");
        badge.className = `seo-index is-${row.indexStatus.tone || "neutral"}`;
        badge.textContent = row.indexStatus.label;
        state.appendChild(badge);
        const reason = row.indexStatus.reason || row.indexStatus.coverage;
        if (reason && row.indexStatus.tone !== "indexed") {
          const tip = document.createElement("small");
          tip.className = "seo-index-reason";
          tip.textContent = reason;
          state.appendChild(tip);
        }
        if (GscModule.pageCanResubmit(row)) {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = "chip-btn chip-btn--index";
          btn.dataset.indexUrl = row.url;
          btn.disabled = this.indexing;
          btn.textContent = this.indexing ? "…" : "Reenviar sitemap";
          state.appendChild(btn);
        }
      } else if (!row.indexStatus?.label) {
        const pending = document.createElement("small");
        pending.className = "seo-index-reason";
        pending.textContent = "Sin inspección todavía. Actualizá el sitio.";
        state.appendChild(pending);
      }

      tr.append(
        name,
        cell(current.clicks, GscModule.fmt, row.delta?.clicks, {}),
        cell(current.impressions, GscModule.fmt, row.delta?.impressions, {}),
        cell(current.ctr, GscModule.pct, row.delta?.ctr, { percent: true }),
        cell(current.position, GscModule.pos, row.delta?.position, { position: true }),
        state
      );
      fragment.appendChild(tr);
    });
    this.dom.seoTableBody.appendChild(fragment);
  }

  setSeoTableHead(labels) {
    const row = this.dom.seoTableBody?.closest("table")?.querySelector("thead tr");
    if (!row) return;
    row.replaceChildren();
    labels.forEach((label) => {
      const th = document.createElement("th");
      th.textContent = label;
      row.appendChild(th);
    });
  }

  renderUnifiedPages(pages, data) {
    const indexed = Number(data?.inventory?.indexed || 0);
    const checked = Number(data?.inventory?.checked || data?.inventory?.total || pages.length || 0);
    this.dom.seoPagesCount.textContent = checked ? `${indexed} de ${checked} indexadas` : `${pages.length} URLs`;
    this.dom.seoPagesDrawer.hidden = false;
    this.setSeoTableHead(["Página", "Índice", "Clics", "Imp.", "CTR", "Pos.", "Visitas / Contactos", "PSI móvil"]);
    this.dom.seoTableBody.innerHTML = "";
    const gscByPath = new Map();
    (data?.pages || []).forEach((gp) => {
      const p = GscModule.pagePath(gp.url || "/");
      if (!gscByPath.has(p)) gscByPath.set(p, gp);
    });
    const fragment = document.createDocumentFragment();
    pages.forEach((row) => {
      const path = row.path || "/";
      const gscRow = gscByPath.get(path) || null;
      const tr = document.createElement("tr");
      const leak = Number(row.sessions || 0) >= 8 && Number(row.contacts || 0) === 0;
      if (row.error || gscRow?.error) tr.classList.add("is-blocked");
      if (leak) tr.classList.add("is-leak");

      const name = document.createElement("td");
      const link = document.createElement("a");
      link.href = row.url || row.path || "#";
      link.target = "_blank";
      link.rel = "noopener";
      link.className = "seo-page-link";
      link.textContent = path;
      name.appendChild(link);
      if (gscRow?.thermometer?.label) {
        const tag = document.createElement("span");
        tag.className = `seo-tag is-${gscRow.thermometer.tone || "neutral"}`;
        tag.textContent = gscRow.thermometer.label;
        name.appendChild(tag);
      }
      if (leak) {
        const lTag = document.createElement("span");
        lTag.className = "seo-tag is-warn";
        lTag.textContent = "Fuga CRO";
        lTag.title = "Recibe visitas pero no registra contactos en GA4";
        name.appendChild(lTag);
      }
      const queries = Array.isArray(gscRow?.queries) && gscRow.queries.length
        ? gscRow.queries
        : (Array.isArray(row.topQueries) ? row.topQueries.map((q) => ({ query: q.q || q.query || q, clicks: q.clicks || 0 })) : []);
      if (queries.length) {
        const qBox = document.createElement("div");
        qBox.className = "seo-query-list";
        queries.slice(0, 2).forEach((item) => {
          const qText = typeof item === "string" ? item : (item.query || item.q || "");
          if (!qText) return;
          const chip = document.createElement("span");
          chip.className = "seo-query";
          chip.textContent = item.clicks ? `${qText} · ${GscModule.fmt(item.clicks)}c` : qText;
          qBox.appendChild(chip);
        });
        if (qBox.childNodes.length) name.appendChild(qBox);
      }

      const idxTd = document.createElement("td");
      idxTd.className = "seo-index-cell";
      const idxLabel = gscRow?.indexStatus?.label || row.indexLabel || "";
      const idxTone = gscRow?.indexStatus?.tone || row.indexTone || "neutral";
      const idxReason = gscRow?.indexStatus?.reason || gscRow?.indexStatus?.coverage || row.indexReason || "";
      if (row.error || gscRow?.error) {
        idxTd.textContent = "—";
      } else if (idxLabel) {
        const badge = document.createElement("span");
        badge.className = `seo-index is-${idxTone}`;
        badge.textContent = idxLabel;
        idxTd.appendChild(badge);
        if (idxReason && idxTone !== "indexed") {
          const tip = document.createElement("small");
          tip.className = "seo-index-reason";
          tip.textContent = idxReason;
          idxTd.appendChild(tip);
        }
        if (gscRow && GscModule.pageCanResubmit(gscRow)) {
          const btn = document.createElement("button");
          btn.type = "button";
          btn.className = "chip-btn chip-btn--index";
          btn.dataset.indexUrl = gscRow.url || row.url;
          btn.disabled = this.indexing;
          btn.textContent = this.indexing ? "…" : "Reenviar";
          idxTd.appendChild(btn);
        }
      } else {
        const pending = document.createElement("small");
        pending.className = "seo-index-reason";
        pending.textContent = "Sin inspección";
        idxTd.appendChild(pending);
      }

      const cell = (text, deltaValue = null, opts = null) => {
        const td = document.createElement("td");
        td.textContent = text;
        if (deltaValue != null && opts) {
          const d = GscModule.delta(deltaValue, opts);
          if (d.text !== "sin cambio") {
            const span = document.createElement("span");
            span.className = `seo-delta ${d.cls}`;
            span.textContent = d.text;
            td.appendChild(span);
          }
        }
        return td;
      };

      const gaTd = document.createElement("td");
      gaTd.textContent = `${GscModule.fmt(row.sessions)} ses. · ${GscModule.fmt(row.contacts)} cont.`;
      if (leak) gaTd.className = "is-leak-cell";

      const psiTd = document.createElement("td");
      if (row.psiScore == null || row.psiScore === "") {
        psiTd.textContent = "—";
      } else {
        const sc = Math.round(Number(row.psiScore));
        const badge = document.createElement("span");
        badge.className = `seo-index is-${sc >= 90 ? "indexed" : sc >= 50 ? "neutral" : "issue"}`;
        badge.textContent = String(sc);
        psiTd.appendChild(badge);
      }

      tr.append(
        name,
        idxTd,
        cell(GscModule.fmt(row.clicks), gscRow?.delta?.clicks ?? row.deltaClicks, {}),
        cell(GscModule.fmt(row.impressions), gscRow?.delta?.impressions, {}),
        cell(GscModule.pct(row.ctr), gscRow?.delta?.ctr, { percent: true }),
        cell(row.position ? GscModule.pos(row.position) : "—", gscRow?.delta?.position, { position: true }),
        gaTd,
        psiTd
      );
      fragment.appendChild(tr);
    });
    this.dom.seoTableBody.appendChild(fragment);
  }

  renderSeoDiagnostics(data) {
    const diag = data?.diagnostics || {};
    const rows = [
      ["Cuenta de servicio", this.seoConnection?.serviceEmail || "no detectada"],
      ["Propiedad usada", diag.property || "sin resolver"],
      ["Sitemap leído", diag.sitemapSource || diag.sitemapUrl || "no detectado"],
      [
        "Origen de las URLs",
        `${diag.fromSitemap || 0} del sitemap · ${diag.fromManual || 0} manuales`,
      ],
      [
        "Propiedades visibles",
        (this.seoProperties.map((p) => p.property).join(", ") ||
          this.seoConnection?.error ||
          "ninguna"),
      ],
      ["Versión API", data?.version || this.seoConnection?.version || "—"],
      [
        "Indexar",
        "Reenvía el sitemap (camino oficial). La cuota de «solicitar indexación» de Search Console es solo de la interfaz (~10/día) y no tiene API pública.",
      ],
    ];
    if (diag.sitemapError) rows.push(["Error de sitemap", diag.sitemapError]);
    if (diag.sitemapApiError) rows.push(["Error de la API de sitemaps", diag.sitemapApiError]);
    if (diag.lastSitemapSubmitAt) {
      const when = new Date(Number(diag.lastSitemapSubmitAt) * 1000);
      rows.push(["Último sitemap enviado", Number.isNaN(when.getTime()) ? "—" : when.toLocaleString("es-CL")]);
    }

    this.dom.seoDiag.innerHTML = "";
    const fragment = document.createDocumentFragment();
    rows.forEach(([label, value]) => {
      const row = document.createElement("div");
      row.className = "diag__row";
      const key = document.createElement("span");
      key.textContent = label;
      const val = document.createElement("strong");
      val.textContent = value;
      row.append(key, val);
      fragment.appendChild(row);
    });
    this.dom.seoDiag.appendChild(fragment);
  }

  syncSeoForm(data) {
    if (
      document.activeElement === this.dom.gscSitemapUrl
      || document.activeElement === this.dom.gscPages
      || document.activeElement === this.dom.gscGa4Property
      || document.activeElement === this.dom.gscSeoKeyword
      || document.activeElement === this.dom.gscLocationQuery
    ) {
      return;
    }
    this.dom.gscSitemapUrl.value = data?.diagnostics?.sitemapUrl || "";
    if (this.dom.gscGa4Property) this.dom.gscGa4Property.value = data?.ga4Property || "";
    const boardHost = this.auditData.get(this.seoHost)?.board?.host || {};
    const serpLoc = this.auditData.get(this.seoHost)?.serpLocation || {};
    const keyword = data?.seoKeyword ?? boardHost.seoKeyword ?? "";
    const location = data?.locationCode ?? boardHost.locationCode ?? "";
    const locationName = data?.locationName ?? boardHost.locationName ?? serpLoc.configuredName ?? "";
    if (this.dom.gscSeoKeyword) this.dom.gscSeoKeyword.value = keyword;
    if (this.dom.gscLocationCode && document.activeElement !== this.dom.gscLocationQuery) {
      this.dom.gscLocationCode.value = location ? String(location) : "";
      if (this.dom.gscLocationName) this.dom.gscLocationName.value = locationName || "";
      if (this.dom.gscLocationQuery && !this.dom.gscLocationQuery.value) {
        this.dom.gscLocationQuery.value = locationName || (Number(location) === 2152 ? "Chile" : (location ? String(location) : ""));
      }
    }
    const manual = (data?.pages || []).filter((p) => p.label && p.label !== p.url);
    this.dom.gscPages.value = GscModule.serializePages(manual);
  }

  #mergeIndexResult(host, data) {
    const current = SeoStore.get(host);
    if (!current) {
      if (data.pages) SeoStore.set(host, data);
      return;
    }
    if (Array.isArray(data.pages) && data.pages.length) {
      current.pages = data.pages;
    } else if (Array.isArray(data.results)) {
      const byUrl = new Map(data.results.map((item) => [item.url, item]));
      current.pages = (current.pages || []).map((row) => {
        const hit = byUrl.get(row.url);
        return hit ? { ...row, indexStatus: hit.indexStatus, indexRequest: hit.indexRequest } : row;
      });
    }
    if (data.inventory) current.inventory = data.inventory;
    if (data.signals) current.signals = data.signals;
    if (current.diagnostics && data.sitemapUrl) {
      current.diagnostics.sitemapUrl = data.sitemapUrl;
      if (data.sitemapSubmitted) {
        current.diagnostics.lastSitemapSubmitAt = Math.floor(Date.now() / 1000);
        current.diagnostics.lastSitemapSubmitted = data.sitemapUrl;
      }
    }
    SeoStore.set(host, current);
  }

  async requestIndex(host, url = "") {
    if (!host || this.indexing) return;
    this.indexing = true;
    this.renderSeo();
    this.showToast("Pidiendo rastreo a Google…");
    try {
      const payload = url ? { host, urls: [url] } : { host };
      const data = await GscModule.indexUrls(payload);
      this.#mergeIndexResult(host, data);
      this.showToast(data.message || "Pedido enviado", 4200);
    } catch (err) {
      this.showToast(err.message || "No se pudo pedir el rastreo", 4200);
    } finally {
      this.indexing = false;
      this.renderSeo();
      this.renderAgenda();
      this.renderStats();
    }
  }

  async loadGaCatalog() {
    try {
      this.gaCatalog = await ReportModule.properties();
    } catch (err) {
      this.gaCatalog = { error: err.message, properties: [], email: "" };
    }
    if (this.module === "seo") this.renderGaHint();
  }

  renderGaHint() {
    if (!this.dom.ga4Hint) return;
    const catalog = this.gaCatalog;
    const props = catalog?.properties || [];
    if (this.dom.ga4Properties) {
      this.dom.ga4Properties.innerHTML = "";
      props.forEach((p) => {
        const opt = document.createElement("option");
        opt.value = p.id;
        opt.textContent = [p.id, p.name, p.host].filter(Boolean).join(" · ");
        this.dom.ga4Properties.appendChild(opt);
      });
    }
    const email = catalog?.email || this.seoConnection?.serviceEmail || "";
    const match = props.filter((p) => p.host === this.seoHost);
    if (!catalog) {
      this.dom.ga4Hint.textContent = "Buscando propiedades de Analytics…";
    } else if (catalog.error) {
      this.dom.ga4Hint.textContent = catalog.error;
    } else if (match.length === 1) {
      this.dom.ga4Hint.textContent = `Detectada ${match[0].id} · ${match[0].name}. Si el campo queda vacío, el informe usa esa.`;
    } else if (match.length > 1) {
      this.dom.ga4Hint.textContent = "Hay más de una propiedad para este dominio. Elegí el ID.";
    } else if (email) {
      this.dom.ga4Hint.textContent = `Ninguna propiedad tiene este dominio. Pegá el ID y agregá ${email} como Lector en Analytics.`;
    } else {
      this.dom.ga4Hint.textContent = "Pegá el ID numérico de GA4 (Admin → Detalles de la propiedad).";
    }
    this.renderGaPanel();
  }

  renderGrowth() {
    const data = this.seoHost ? SeoStore.get(this.seoHost) : null;
    const pages = (data?.pages || []).filter((p) => !p.error && (p.current?.impressions || p.current?.clicks));
    if (!pages.length) {
      this.dom.growthPanel.hidden = true;
      this.growthItems = [];
      return;
    }

    // Misma prioridad que reportPageAction (report.php), sin speed (PSI no vive en SeoStore).
    const weight = { index: 0, falling: 1, push: 3, title: 4, growing: 5, hold: 6 };
    const copy = {
      index: ["Indexar", "Google no la tiene en el índice. Sin eso no hay nada que subir."],
      falling: ["Recuperar", "Perdió clics contra el mes anterior. Revisar si sigue respondiendo la búsqueda."],
      push: ["Empujar", "Está entre el puesto 4 y el 20. Reforzar contenido y title para entrar al top."],
      title: ["Reescribir el title", "Se muestra mucho y se clickea poco."],
      growing: ["Ampliar", "Está ganando clics. Conviene extenderla antes de que se estanque."],
      hold: ["Mantener", "No es la prioridad de este mes."],
    };
    const items = pages.map((page) => {
      const impr = Number(page.current?.impressions || 0);
      const clicks = Number(page.current?.clicks || 0);
      const pos = Number(page.current?.position || 0);
      const ctr = Number(page.current?.ctr || 0);
      const dClicks = Number(page.delta?.clicks || 0);
      let action = "hold";
      if (page.indexStatus?.tone === "issue") action = "index";
      else if (dClicks <= -5) action = "falling";
      else if (pos >= 4 && pos <= 20 && impr >= 30) action = "push";
      else if (pos > 0 && pos <= 8 && impr >= 80 && ctr < GscModule.expectedCtr(pos) * 0.6) action = "title";
      else if (dClicks >= 5 && clicks > 0) action = "growing";
      return {
        path: GscModule.pagePath(page.url),
        url: page.url,
        clicks,
        impr,
        pos,
        action,
        title: copy[action][0],
        detail: copy[action][1],
        query: page.queries?.[0]?.query || "",
        weight: weight[action],
      };
    });
    items.sort((a, b) => a.weight - b.weight || b.impr - a.impr);
    const active = items.filter((item) => item.action !== "hold");
    const shown = (active.length >= 3 ? active : items).slice(0, 6);
    this.growthItems = shown;
    this.dom.growthPanel.hidden = false;
    const n = shown.filter((item) => item.action !== "hold").length;
    this.dom.growthMeta.textContent = n
      ? `${n} página${n === 1 ? "" : "s"} con un paso concreto. El informe al cliente sale en español.`
      : "Ninguna página pide un cambio urgente. El informe igual resume el mes.";

    this.dom.growthList.innerHTML = "";
    shown.forEach((item, index) => {
      const li = document.createElement("li");
      li.className = `growth__item is-${item.action}`;
      const main = document.createElement("div");
      const path = document.createElement("strong");
      path.textContent = item.path;
      const line = document.createElement("p");
      line.textContent = item.query ? `${item.detail} Búsqueda: ${item.query}.` : item.detail;
      main.append(path, line);
      const metric = document.createElement("span");
      metric.className = "growth__metric";
      metric.textContent = `${GscModule.fmt(item.clicks)} clics · pos ${item.pos ? GscModule.pos(item.pos) : "—"}`;
      const actions = document.createElement("div");
      actions.className = "growth__actions";
      const tag = document.createElement("span");
      tag.className = "growth__tag";
      tag.textContent = item.title;
      actions.appendChild(tag);
      li.append(main, metric, actions);
      this.dom.growthList.appendChild(li);
    });
  }

  async taskFromGrowth(index) {
    const item = this.growthItems[index];
    if (!item) return;
    const title = `${item.title}: ${item.path}`;
    if (this.tasks.some((task) => !task.doneAt && task.title === title)) {
      this.showToast("Ya está en tu lista");
      return;
    }
    const client = this.clientForHost(this.seoHost);
    await this.addTask({
      title,
      clientId: client?.id || "",
      kind: "seo-page",
      ref: item.url || "",
      priority: item.action === "index" || item.action === "falling" ? 3 : 2,
      notes: item.detail.slice(0, 1000),
    });
  }

  async openClientReport({ fresh = false, variant = "client" } = {}) {
    if (!this.seoHost || this.reportBusy) return;
    this.reportVariant = variant === "studio" ? "studio" : "client";
    const data = SeoStore.get(this.seoHost);
    if (!data?.totals && !GscModule.periodsOf(data).length) {
      this.showToast("Primero actualizá los datos de este sitio");
      return;
    }
    this.reportBusy = true;
    this.setBriefMode("client");
    this.dom.seoBrief.hidden = false;
    this.dom.seoBrief.setAttribute("aria-hidden", "false");
    this.dom.btnReportPdf.disabled = true;
    if (this.dom.btnReportFresh) this.dom.btnReportFresh.disabled = true;
    this.dom.reportFrame.srcdoc = "<!DOCTYPE html><html><body style=\"font-family:sans-serif;padding:28px;color:#1c1915\"><p>Armando el informe…</p></body></html>";
    try {
      const report = await ReportModule.build(this.seoHost, this.reportLang(), fresh, this.reportVariant);
      if (!report.html) throw new Error(report.error || "El informe vino vacío");
      this.dom.reportFrame.srcdoc = report.html;
      if (this.reportVariant === "client") {
        this.showToast("Informe cliente listo");
      } else if (report.contactsMeasured === false) {
        this.showToast("Sin contactos medidos: el informe muestra las personas que llegaron desde Google", 5600);
      } else if (report.ga && !report.ga.ok && report.ga.message) this.showToast(report.ga.message, 5600);
      else if (report.narrative === "template" && report.narrativeError) this.showToast(report.narrativeError, 4200);
      else this.showToast(report.narrative === "gemini" ? "Informe listo" : "Informe listo, con el texto base");
    } catch (err) {
      const message = err.message || "No se pudo armar el informe";
      this.dom.reportFrame.srcdoc = `<!DOCTYPE html><html><body style="font-family:sans-serif;padding:28px;color:#1c1915"><p>${message.replace(/[&<>]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;" }[c]))}</p></body></html>`;
      this.showToast(message, 5200);
    } finally {
      this.reportBusy = false;
      this.dom.btnReportPdf.disabled = false;
      if (this.dom.btnReportFresh) this.dom.btnReportFresh.disabled = false;
    }
  }

  async downloadClientReport() {
    if (!this.seoHost) return;
    this.dom.btnReportPdf.disabled = true;
    this.showToast("Generando el PDF…");
    try {
      const data = await ReportModule.pdf(this.seoHost, this.reportLang(), false, this.reportVariant || "client");
      if (!data.url) throw new Error(data.error || "api2pdf no devolvió el archivo");
      window.open(data.url, "_blank", "noopener");
      this.showToast("PDF listo. El enlace dura 24 horas.");
    } catch (err) {
      this.showToast(err.message || "No se pudo generar el PDF", 5200);
    } finally {
      this.dom.btnReportPdf.disabled = false;
    }
  }

  closeSeoReport() {
    if (!this.dom.seoBrief || this.dom.seoBrief.hidden) return;
    document.body.classList.remove("is-printing-brief");
    this.dom.seoBrief.hidden = true;
    this.dom.seoBrief.setAttribute("aria-hidden", "true");
  }

  printSeoReport() {
    if (this.dom.seoBrief.hidden) return;
    document.body.classList.add("is-printing-brief");
    const cleanup = () => {
      document.body.classList.remove("is-printing-brief");
      window.removeEventListener("afterprint", cleanup);
    };
    window.addEventListener("afterprint", cleanup);
    window.print();
    setTimeout(cleanup, 1500);
  }

  async handleGscConfig(e) {
    e.preventDefault();
    if (!this.seoHost) return;
    const rawQuery = (this.dom.gscLocationQuery?.value || "").trim();
    const typedName = /^\d+$/.test(rawQuery) ? "" : rawQuery.replace(/\s*,\s*/g, ",");
    const locationName = rawQuery === "" ? "" : (this.dom.gscLocationName?.value.trim() || typedName);
    let locationCode = rawQuery === "" ? 0 : Number(this.dom.gscLocationCode?.value || 0);
    if (/^chile$/i.test(locationName)) locationCode = 2152;
    try {
      await GscModule.saveConfig({
        host: this.seoHost,
        sitemapUrl: this.dom.gscSitemapUrl.value.trim(),
        pages: GscModule.parsePages(this.dom.gscPages.value),
        ga4Property: this.dom.gscGa4Property.value.trim(),
        locationCode,
        locationName: /^chile$/i.test(locationName) ? "Chile" : locationName,
      });
      this.showToast("Configuración guardada");
      await this.loadSeoHost(this.seoHost, true);
    } catch (err) {
      this.showToast(err.message);
    }
  }

  /* ---------- Clientes ---------- */
  activeClients() {
    return this.clients.filter((c) => !c.inDevelopment);
  }

  populateSelect(select, { includeEmpty = "" } = {}) {
    select.innerHTML = includeEmpty ? `<option value="">${includeEmpty}</option>` : "";
    if (!includeEmpty) {
      select.innerHTML = '<option value="" disabled selected>Selecciona un cliente…</option>';
    }
    this.clients.forEach((c) => {
      const opt = document.createElement("option");
      opt.value = c.id;
      opt.textContent = c.name;
      select.appendChild(opt);
    });
  }

  setDefaultBillingDate() {
    const d = new Date();
    d.setDate(d.getDate() + 7);
    this.dom.clientBillingDate.value = BillingModule.toISODate(d);
  }

  updateValueFieldHint() {
    if (this.dom.planAnual.checked) {
      this.dom.clientValueLabel.textContent = "Valor anual (CLP)";
      this.dom.clientValueHint.textContent = "Se divide entre 12 para el MRR.";
      this.dom.clientValue.placeholder = "Ej: 1200000";
    } else if (this.dom.planMensual.checked) {
      this.dom.clientValueLabel.textContent = "Valor mensual (CLP)";
      this.dom.clientValueHint.textContent = "Suma directo al MRR.";
      this.dom.clientValue.placeholder = "Ej: 250000";
    } else {
      this.dom.clientValueLabel.textContent = "Valor del plan (CLP)";
      this.dom.clientValueHint.textContent = "Elige el tipo de plan.";
    }
  }

  openCreateClient({ siteUrl = "" } = {}) {
    this.editingClientId = null;
    this.dom.clientForm.reset();
    this.dom.clientIdField.value = "";
    this.dom.clientModalTitle.textContent = "Nuevo cliente";
    this.dom.btnDeleteClient.hidden = true;
    this.updateValueFieldHint();
    this.setDefaultBillingDate();
    if (siteUrl) this.dom.clientSiteUrl.value = siteUrl;
    this.openModal("clientModal");
  }

  openEditClient(id) {
    const client = this.clients.find((c) => c.id === id);
    if (!client) return;

    this.editingClientId = id;
    this.dom.clientIdField.value = id;
    this.dom.clientName.value = client.name;
    this.dom.clientValue.value = client.valueCLP;
    this.dom.clientBillingDate.value = client.nextBillingDate;
    this.dom.clientPhone.value = client.phone ?? "";
    this.dom.clientSiteUrl.value = client.siteUrl ?? "";
    this.dom.clientGithubRepo.value = client.githubRepo ?? "";
    this.dom.clientDev.checked = Boolean(client.inDevelopment);
    (client.planType === "anual" ? this.dom.planAnual : this.dom.planMensual).checked = true;

    this.dom.clientModalTitle.textContent = client.name;
    this.dom.btnDeleteClient.hidden = false;
    this.updateValueFieldHint();
    this.refreshContactLinks();
    this.openModal("clientModal");
  }

  refreshContactLinks() {
    const wa = ContactModule.waLink(this.dom.clientPhone.value, this.dom.clientName.value.trim() || "!");
    this.dom.contactActions.hidden = !wa;
    if (wa) {
      this.dom.linkWhatsApp.href = wa;
      this.dom.linkCall.href = ContactModule.telLink(this.dom.clientPhone.value);
    }
  }

  async handleClientSubmit(e) {
    e.preventDefault();
    const data = new FormData(this.dom.clientForm);

    const payload = {
      name: String(data.get("name") || "").trim(),
      planType: data.get("planType"),
      valueCLP: Number(data.get("valueCLP")),
      nextBillingDate: data.get("nextBillingDate"),
      phone: String(data.get("phone") || "").trim(),
      siteUrl: String(data.get("siteUrl") || "").trim(),
      githubRepo: String(data.get("githubRepo") || "").trim(),
      inDevelopment: data.get("inDevelopment") === "on",
    };

    if (!payload.name || !payload.planType || payload.valueCLP <= 0 || !payload.nextBillingDate) return;

    if (this.editingClientId) {
      const idx = this.clients.findIndex((c) => c.id === this.editingClientId);
      if (idx === -1) return;
      const prevHost = GscModule.hostOf(this.clients[idx].siteUrl);
      this.clients[idx] = { ...this.clients[idx], ...payload };
      const nextHost = GscModule.hostOf(payload.siteUrl);
      this.clients[idx].siteAliases = (this.clients[idx].siteAliases || []).filter((alias) => {
        const raw = String(alias);
        return GscModule.hostOf(raw.includes("://") ? raw : `https://${raw}`) !== nextHost;
      });
      if (prevHost) this.auditData.delete(prevHost);
      if (nextHost && nextHost !== prevHost) this.auditData.delete(nextHost);
    } else {
      this.clients.push({ id: crypto.randomUUID(), notes: [], watches: [], siteAliases: [], ...payload });
    }

    const savedHost = GscModule.hostOf(payload.siteUrl);
    if (savedHost) {
      this.ignoredHosts = (this.ignoredHosts || []).filter((item) => item.host !== savedHost);
    }

    try {
      await this.persistState();
      this.showToast(`${payload.name} guardado`);
      this.dom.clientForm.reset();
      this.editingClientId = null;
      this.closeModal("clientModal");
      this.renderAll();
      this.warmSeo();
    } catch {
      /* el toast de error ya se mostró */
    }
  }

  async markClientPaid(id) {
    const client = this.clients.find((c) => c.id === id);
    if (!client) return;
    const prev = client.nextBillingDate;
    client.nextBillingDate = BillingModule.advanceBillingDate(client);
    try {
      await this.persistState();
      this.renderAll();
      this.showToast(`Cobrado · próximo ${BillingModule.formatShort(client.nextBillingDate)}`);
    } catch {
      client.nextBillingDate = prev;
    }
  }

  async markClientLive(id) {
    const client = this.clients.find((c) => c.id === id);
    if (!client) return;
    client.inDevelopment = false;
    try {
      await this.persistState();
      this.renderAll();
      this.showToast(`${client.name} activado`);
    } catch {
      client.inDevelopment = true;
    }
  }

  async deleteClient(id) {
    if (!id) return;
    const client = this.clients.find((c) => c.id === id);
    if (!client) return;
    if (!confirm(`¿Eliminar a "${client.name}"? Se borran sus solicitudes y tareas.`)) return;

    this.clients = this.clients.filter((c) => c.id !== id);
    this.requests = this.requests.filter((r) => r.clientId !== id);
    this.tasks = this.tasks.filter((t) => t.clientId !== id);

    try {
      await this.persistState();
      this.editingClientId = null;
      this.closeModal("clientModal");
      this.renderAll();
      this.showToast(`${client.name} eliminado`);
    } catch {
      /* ya notificado */
    }
  }

  /* ---------- Solicitudes ---------- */
  openRequestModal() {
    if (this.clients.length === 0) {
      this.openCreateClient();
      return;
    }
    this.populateSelect(this.dom.requestClientSelect);
    this.openModal("requestModal");
  }

  async handleAddRequest(e) {
    e.preventDefault();
    const data = new FormData(this.dom.requestForm);
    const request = {
      id: crypto.randomUUID(),
      clientId: data.get("clientId"),
      description: String(data.get("description") || "").trim(),
      createdAt: Date.now(),
      status: "activa",
    };
    if (!request.clientId || !request.description) return;

    this.requests.push(request);
    try {
      await this.persistState();
      this.dom.requestForm.reset();
      this.closeModal("requestModal");
      this.renderRequests();
      this.renderAgenda();
    } catch {
      this.requests.pop();
    }
  }

  async completeRequest(id) {
    const prev = this.requests;
    this.requests = this.requests.filter((r) => r.id !== id);
    try {
      await this.persistState();
      this.renderAll();
    } catch {
      this.requests = prev;
    }
  }

  renderRequests() {
    const list = this.dom.requestList;
    list.innerHTML = "";
    const active = this.requests.filter((r) => r.status === "activa");
    this.dom.requestsEmpty.hidden = active.length > 0;

    const fragment = document.createDocumentFragment();
    [...active]
      .sort((a, b) => b.createdAt - a.createdAt)
      .forEach((req) => {
        const client = this.clients.find((c) => c.id === req.clientId);
        const hours = Math.floor((Date.now() - Number(req.createdAt)) / 3600000);

        const li = document.createElement("li");
        li.className = "request-card";

        const top = document.createElement("div");
        top.className = "request-card__top";
        const name = document.createElement("span");
        name.className = "request-card__client";
        name.textContent = client?.name ?? "Cliente eliminado";
        top.appendChild(name);

        const desc = document.createElement("p");
        desc.className = "request-card__desc";
        desc.textContent = req.description;

        const bottom = document.createElement("div");
        bottom.className = "request-card__bottom";
        const timer = document.createElement("span");
        timer.className = `timer${hours >= OVERDUE_HOURS ? " is-overdue" : ""}`;
        timer.textContent = hours >= 24 ? `${Math.floor(hours / 24)}d` : `${hours}h`;
        const done = document.createElement("button");
        done.type = "button";
        done.className = "btn-done";
        done.dataset.complete = req.id;
        done.textContent = "Completar";
        bottom.append(timer, done);

        li.append(top, desc, bottom);
        fragment.appendChild(li);
      });
    list.appendChild(fragment);
  }


  async completeWatch(clientId, watchId) {
    const client = this.clients.find((c) => c.id === clientId);
    if (!client) return;
    const watch = (client.watches || []).find((w) => w.id === watchId);
    if (!watch) return;
    const prevStatus = watch.status;
    const prevDone = watch.doneAt;
    watch.status = "done";
    watch.doneAt = Date.now();
    (this.tasks || []).forEach((t) => {
      if ((t.ref === `watch:${watchId}` || t.ref === `watch-alarm:${watchId}`) && !t.doneAt) {
        t.doneAt = Date.now();
      }
    });
    try {
      await this.persistState();
      this.renderAll();
      this.showToast("Watch cerrado");
    } catch {
      watch.status = prevStatus;
      watch.doneAt = prevDone;
    }
  }

  /* ---------- Sin vincular ---------- */
  clientSeoSnapshot(clientOrHost) {
    const host =
      typeof clientOrHost === "string"
        ? clientOrHost
        : GscModule.hostOf(clientOrHost?.siteUrl || "");
    if (!host) return { host: "", tone: "none", label: "Sin sitio", clicks: null, delta: null, critical: 0, notIndexed: 0 };
    const data = SeoStore.get(host);
    const critical = this.visibleSignals(host).filter((s) => s.severity >= 3).length;
    const notIndexed = Number(data?.inventory?.notIndexed || 0);
    const period = GscModule.periodOf(data, "28d");
    const clicks = period?.totals?.clicks;
    const delta = period?.delta?.clicks;
    let tone = "ok";
    let label = "OK";
    if (!data) {
      tone = "idle";
      label = "Sin datos";
    } else if (data.error) {
      tone = "issue";
      label = "Error";
    } else if (notIndexed > 0 || critical > 0) {
      tone = "critical";
      label = notIndexed ? `${notIndexed} fuera` : `${critical} alerta${critical === 1 ? "" : "s"}`;
    } else if (this.visibleSignals(host).some((s) => s.severity >= 2)) {
      tone = "warn";
      label = "Atención";
    }
    return { host, tone, label, clicks, delta, critical, notIndexed, data };
  }

  renderUnlinked() {
    if (!this.dom.unlinkedPanel) return;
    const orphans = this.unlinkedHosts();
    const ignoredCount = (this.ignoredHosts || []).length;
    const show = orphans.length > 0 || ignoredCount > 0;
    this.dom.unlinkedPanel.hidden = !show;
    if (!show) return;

    this.dom.unlinkedCount.textContent = String(orphans.length);
    this.dom.unlinkedList.innerHTML = "";
    const fragment = document.createDocumentFragment();

    orphans.forEach(({ host }) => {
      const snap = this.clientSeoSnapshot(host);
      const li = document.createElement("li");
      li.className = "unlinked__item";
      li.dataset.host = host;

      const main = document.createElement("div");
      main.className = "unlinked__main";
      const name = document.createElement("strong");
      name.textContent = host;
      const origin = document.createElement("span");
      origin.className = "unlinked__stats";
      origin.textContent = this.hostOrigin(host);
      const meta = document.createElement("span");
      meta.className = "unlinked__stats";
      if (snap.clicks != null) {
        const d = GscModule.delta(snap.delta);
        meta.textContent = `${GscModule.fmt(snap.clicks)} clics · ${d.text}`;
      } else {
        meta.textContent = snap.label;
      }
      main.append(name, origin, meta);

      const actions = document.createElement("div");
      actions.className = "unlinked__actions";

      const create = document.createElement("button");
      create.type = "button";
      create.className = "btn btn--neon btn--sm";
      create.dataset.createHost = host;
      create.textContent = "Crear cliente";

      if (this.clients.length) {
        const select = document.createElement("select");
        select.className = "unlinked__link";
        select.dataset.linkHost = host;
        const blank = document.createElement("option");
        blank.value = "";
        blank.textContent = "Es el mismo cliente que…";
        select.appendChild(blank);
        this.clients.forEach((c) => {
          const opt = document.createElement("option");
          opt.value = c.id;
          const primary = GscModule.hostOf(c.siteUrl);
          opt.textContent = primary ? `${c.name} · alias` : c.name;
          select.appendChild(opt);
        });
        actions.appendChild(select);
      }

      const ignore = document.createElement("button");
      ignore.type = "button";
      ignore.className = "btn btn--ghost btn--sm";
      ignore.dataset.ignoreHost = host;
      ignore.textContent = "Ignorar";

      actions.prepend(create);
      actions.appendChild(ignore);
      li.append(main, actions);
      fragment.appendChild(li);
    });

    this.dom.unlinkedList.appendChild(fragment);

    if (this.dom.ignoredHostsBar) {
      this.dom.ignoredHostsBar.hidden = ignoredCount === 0;
      this.dom.ignoredHostsCount.textContent =
        `${ignoredCount} sitio${ignoredCount === 1 ? "" : "s"} ignorado${ignoredCount === 1 ? "" : "s"}`;
    }
  }

  handleUnlinkedClick(e) {
    const create = e.target.closest("[data-create-host]");
    if (create) {
      this.openCreateClient({ siteUrl: `https://${create.dataset.createHost}` });
      return;
    }
    const ignore = e.target.closest("[data-ignore-host]");
    if (ignore) this.ignoreHost(ignore.dataset.ignoreHost);
  }

  async handleUnlinkedChange(e) {
    const select = e.target.closest("select[data-link-host]");
    if (!select || !select.value) return;
    await this.linkHostToClient(select.dataset.linkHost, select.value);
  }

  async ignoreHost(host) {
    if (!host || this.ignoredHostSet().has(host)) return;
    const prev = this.ignoredHosts;
    this.ignoredHosts = [...this.ignoredHosts, { host, at: Date.now() }];
    try {
      await this.persistState();
      if (this.seoHost === host) this.seoHost = "";
      this.renderAll();
      if (this.module === "seo") this.renderSeo();
      this.showToast(`${host} ignorado`);
    } catch {
      this.ignoredHosts = prev;
    }
  }

  async restoreIgnoredHosts() {
    if (!(this.ignoredHosts || []).length) return;
    const prev = this.ignoredHosts;
    this.ignoredHosts = [];
    try {
      await this.persistState();
      this.renderAll();
      if (this.module === "seo") this.renderSeo();
      this.warmSeo();
      this.showToast("Sitios restaurados");
    } catch {
      this.ignoredHosts = prev;
    }
  }

  hostOrigin(host) {
    let via = "";
    SeoStore.data.forEach((cached, other) => {
      if (via || other === host) return;
      const pages = cached?.pages || [];
      if (pages.some((page) => GscModule.hostOf(page.url) === host)) {
        via = this.clientForHost(other)?.name || other;
      }
    });
    if (via) return `URL encontrada en el sitemap de ${via}`;
    if ((this.seoProperties || []).some((property) => property.host === host)) {
      return "Search Console lista esta propiedad";
    }
    return "Quedó en la configuración y no está en ningún cliente";
  }

  async linkHostToClient(host, clientId) {
    const client = this.clients.find((c) => c.id === clientId);
    if (!client || !host) return;
    const prevUrl = client.siteUrl;
    const prevAliases = [...(client.siteAliases || [])];
    const primary = GscModule.hostOf(client.siteUrl);
    let asAlias = false;
    if (!primary) {
      client.siteUrl = `https://${host}`;
    } else if (primary !== host && !GscModule.hostsOf(client).includes(host)) {
      client.siteAliases = [...prevAliases, host];
      asAlias = true;
    }
    this.ignoredHosts = (this.ignoredHosts || []).filter((item) => item.host !== host);
    try {
      await this.persistState();
      this.renderAll();
      if (this.module === "seo") this.renderSeo();
      this.showToast(asAlias ? `${host} es alias de ${client.name}` : `${host} → ${client.name}`);
      this.loadSeoHost(host);
    } catch {
      client.siteUrl = prevUrl;
      client.siteAliases = prevAliases;
    }
  }

  /* ---------- Puente Clientes <-> Rank & Rent (espejo) ---------- */
  /** Activo R&R vinculado a un cliente: por clientId o, si no hay, por mismo dominio. */
  rankRentForClient(client) {
    if (!client) return null;
    const hosts = GscModule.hostsOf(client);
    return (this.rankRent || []).find((item) => item.clientId === client.id
      || (hosts.length && hosts.includes(RankRentModule.hostOf(item)))) || null;
  }

  /** Crea el activo espejo. El cliente sigue en Clientes: los cobros globales no se tocan. */
  #rankRentFromClient(client) {
    const day = Number(String(client.nextBillingDate || "").slice(8, 10)) || 0;
    return RankRentModule.migrate({
      id: `rr-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 5)}`,
      code: RankRentModule.nextCode(this.rankRent),
      title: client.name,
      siteUrl: client.siteUrl || "",
      clientId: client.id,
      githubRepo: client.githubRepo || "",
      stage: client.inDevelopment ? "incubating" : "rented",
      flowOk: false,
      monthlyCLP: client.inDevelopment ? 0 : Number(client.valueCLP) || 0,
      billingDay: day,
      contacts: client.phone ? [{ id: `c-${Date.now().toString(36)}`, name: client.name, phone: client.phone, role: "tenant", note: "" }] : [],
      createdAt: Date.now(),
    });
  }

  async toggleClientRankRent(clientId) {
    const client = this.clients.find((c) => c.id === clientId);
    if (!client) return;
    const existing = this.rankRentForClient(client);
    if (existing) {
      this.closeClientProfile();
      this.setModule("rankrent");
      this.openRrDrawer(existing.id);
      return;
    }
    const prev = this.rankRent;
    this.rankRent = [this.#rankRentFromClient(client), ...this.rankRent];
    try {
      await this.persistState();
      this.renderAll();
      this.renderClientProfile();
      this.showToast(`${client.name} ahora también está en Rank & Rent`);
    } catch {
      this.rankRent = prev;
    }
  }

  openRrImport() {
    const box = this.dom.rrImport;
    const list = this.dom.rrImportList;
    if (!box || !list) return;
    const candidates = this.clients.filter((c) => GscModule.hostOf(c.siteUrl) && !this.rankRentForClient(c));
    list.innerHTML = "";
    if (!candidates.length) {
      const li = document.createElement("li");
      li.className = "notebook__empty";
      li.textContent = "Todos tus clientes con sitio ya están en Rank & Rent.";
      list.appendChild(li);
    }
    candidates.forEach((client) => {
      const li = document.createElement("li");
      const label = document.createElement("label");
      const input = document.createElement("input");
      input.type = "checkbox";
      input.value = client.id;
      const name = document.createElement("span");
      name.textContent = client.name;
      const host = document.createElement("small");
      host.textContent = GscModule.hostOf(client.siteUrl);
      label.append(input, name, host);
      li.appendChild(label);
      list.appendChild(li);
    });
    if (this.dom.btnRrImportConfirm) this.dom.btnRrImportConfirm.disabled = !candidates.length;
    box.hidden = false;
  }

  async confirmRrImport() {
    const ids = [...(this.dom.rrImportList?.querySelectorAll("input:checked") || [])].map((el) => el.value);
    if (!ids.length) {
      this.showToast("Elegí al menos un cliente");
      return;
    }
    const prev = this.rankRent;
    let next = [...this.rankRent];
    ids.forEach((id) => {
      const client = this.clients.find((c) => c.id === id);
      if (!client) return;
      // nextCode lee la lista vigente: calculamos sobre `next` para no repetir códigos en el lote.
      this.rankRent = next;
      next = [this.#rankRentFromClient(client), ...next];
    });
    this.rankRent = next;
    try {
      await this.persistState();
      if (this.dom.rrImport) this.dom.rrImport.hidden = true;
      this.renderAll();
      this.showToast(`${ids.length} ${ids.length === 1 ? "cliente sumado" : "clientes sumados"} a Rank & Rent`);
    } catch {
      this.rankRent = prev;
    }
  }

  /* ---------- Perfil de cliente ---------- */
  openClientProfile(id) {
    const client = this.clients.find((c) => c.id === id);
    if (!client || !this.dom.clientDrawer) {
      this.openNotebook(id);
      return;
    }
    this.profileClientId = id;
    this.notebookClientId = id;
    this.renderClientProfile();
    this.openDrawer(this.dom.clientDrawer, this.dom.clientDrawerBackdrop);
    this.dom.btnClientDrawerClose?.focus();

    const host = GscModule.hostOf(client.siteUrl);
    if (host && !SeoStore.get(host)) this.loadSeoHost(host).then(() => {
      if (this.profileClientId === id) this.renderClientProfile();
    });
  }

  closeClientProfile() {
    if (!this.dom.clientDrawer || (this.dom.clientDrawer.hidden && !this.profileClientId)) return;
    this.closeDrawer(this.dom.clientDrawer, this.dom.clientDrawerBackdrop);
    this.profileClientId = null;
  }

  renderClientProfile() {
    const client = this.clients.find((c) => c.id === this.profileClientId);
    if (!client || !this.dom.clientDrawer) return;

    this.dom.clientDrawerTitle.textContent = client.name;
    const planBits = [
      client.inDevelopment ? "En desarrollo" : "Activo",
      `Plan ${client.planType}`,
      FinanceModule.formatCLP(client.valueCLP),
    ];
    this.dom.clientDrawerMeta.textContent = planBits.join(" · ");

    const wa = ContactModule.waLink(client.phone, client.name);
    const showContact = Boolean(wa);
    this.dom.clientDrawerContact.hidden = !showContact;
    if (wa) {
      this.dom.clientDrawerWa.href = wa;
      this.dom.clientDrawerCall.href = ContactModule.telLink(client.phone);
    }

    const days = BillingModule.daysUntil(client.nextBillingDate);
    this.dom.clientDrawerBilling.textContent = client.inDevelopment
      ? `Fecha de referencia ${BillingModule.formatLong(client.nextBillingDate)}`
      : `${BillingModule.formatLong(client.nextBillingDate)} · ${BillingModule.relativeLabel(days)}`;
    if (this.dom.btnClientDrawerPaid) {
      this.dom.btnClientDrawerPaid.hidden = Boolean(client.inDevelopment);
    }
    if (this.dom.btnClientDrawerSeo) {
      this.dom.btnClientDrawerSeo.hidden = !GscModule.hostOf(client.siteUrl);
    }
    if (this.dom.btnClientDrawerRr) {
      const linkedRr = this.rankRentForClient(client);
      this.dom.btnClientDrawerRr.hidden = !GscModule.hostOf(client.siteUrl);
      this.dom.btnClientDrawerRr.textContent = linkedRr ? "Ver en Rank & Rent" : "Pasar a Rank & Rent";
    }

    this.#renderProfileSeo(client);
    this.#renderProfileWork(client);
    this.#renderNotebookInto({
      client,
      watchesEl: this.dom.clientDrawerWatches,
      listEl: this.dom.clientDrawerNotes,
      emptyEl: this.dom.clientDrawerEmpty,
    });
  }

  #renderProfileSeo(client) {
    const box = this.dom.clientDrawerSeo;
    const spark = this.dom.clientDrawerSpark;
    if (!box) return;
    box.innerHTML = "";
    const snap = this.clientSeoSnapshot(client);
    if (!snap.host) {
      box.innerHTML = "<p class=\"client-drawer__muted\">Sin sitio web asociado.</p>";
      if (spark) spark.innerHTML = "";
      return;
    }

    const period = GscModule.periodOf(snap.data, "28d");
    const totals = period?.totals || {};
    const delta = period?.delta || {};
    const grid = document.createElement("div");
    grid.className = "client-drawer__kpis";
    const cells = [
      ["Clics", GscModule.fmt(totals.clicks), GscModule.delta(delta.clicks)],
      ["Impresiones", GscModule.fmt(totals.impressions), GscModule.delta(delta.impressions)],
      ["CTR", GscModule.pct(totals.ctr), GscModule.delta(delta.ctr, { percent: true })],
      ["Posición", GscModule.pos(totals.position), GscModule.delta(delta.position, { invert: true, position: true })],
    ];
    cells.forEach(([label, value, d]) => {
      const article = document.createElement("article");
      const span = document.createElement("span");
      span.textContent = label;
      const strong = document.createElement("strong");
      strong.textContent = snap.data?.totals ? value : "—";
      const em = document.createElement("em");
      em.className = d.cls || "";
      em.textContent = snap.data?.totals ? d.text : snap.label;
      article.append(span, strong, em);
      grid.appendChild(article);
    });

    const health = document.createElement("p");
    health.className = `client-drawer__health is-${snap.tone}`;
    health.textContent = snap.notIndexed
      ? `${snap.notIndexed} página${snap.notIndexed === 1 ? "" : "s"} fuera del índice`
      : snap.critical
        ? `${snap.critical} alerta${snap.critical === 1 ? "" : "s"} crítica${snap.critical === 1 ? "" : "s"}`
        : snap.label;
    box.append(grid, health);
    this.renderSpark(snap.data?.daily || [], 28, spark);
  }

  #renderProfileWork(client) {
    const list = this.dom.clientDrawerWork;
    if (!list) return;
    list.innerHTML = "";
    const requests = (this.requests || []).filter((r) => r.clientId === client.id && r.status === "activa");
    if (!requests.length) {
      const empty = document.createElement("li");
      empty.className = "client-drawer__muted";
      empty.textContent = "Sin solicitudes abiertas.";
      list.appendChild(empty);
      return;
    }
    requests.forEach((r) => {
      const li = document.createElement("li");
      const strong = document.createElement("strong");
      strong.textContent = r.description || r.title || "Solicitud";
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "chip-btn chip-btn--subtle";
      btn.dataset.act = "request-done";
      btn.dataset.value = r.id;
      btn.textContent = "Hecha";
      li.append(strong, btn);
      list.appendChild(li);
    });
  }

  async handleProfileNote(e) {
    e.preventDefault();
    const client = this.clients.find((c) => c.id === this.profileClientId);
    const body = this.dom.clientDrawerNoteBody?.value.trim();
    if (!client || !body) return;
    client.notes = Array.isArray(client.notes) ? client.notes : [];
    client.notes.push({ id: crypto.randomUUID(), body, createdAt: Date.now() });
    try {
      await this.persistState();
      this.dom.clientDrawerNoteForm.reset();
      this.renderClientProfile();
      this.renderSwarm();
    } catch {
      client.notes.pop();
    }
  }

  /* ---------- Cuaderno ---------- */
  openNotebook(id) {
    const client = this.clients.find((c) => c.id === id);
    if (!client) return;
    this.notebookClientId = id;
    this.dom.notebookTitle.textContent = client.name;
    const site = (client.siteUrl || "").trim();
    this.dom.notebookSite.hidden = !site;
    this.dom.notebookSite.textContent = site;
    this.renderNotebook();
    this.dom.notebookForm.reset();
    this.openModal("notebookModal");
  }

  #renderNotebookInto({ client, watchesEl, listEl, emptyEl }) {
    const notes = [...(client?.notes || [])].sort((a, b) => b.createdAt - a.createdAt);
    const watches = (client?.watches || []).filter((w) => (w.status || "open") === "open");
    if (emptyEl) emptyEl.hidden = notes.length > 0 || watches.length > 0;
    if (listEl) listEl.innerHTML = "";

    const stamp = new Intl.DateTimeFormat("es-CL", {
      day: "numeric",
      month: "short",
      hour: "2-digit",
      minute: "2-digit",
    });

    if (watchesEl) {
      if (watches.length) {
        watchesEl.hidden = false;
        watchesEl.innerHTML = "";
        watches.forEach((watch) => {
          const li = document.createElement("li");
          li.className = "notebook__watch";
          const main = document.createElement("div");
          const title = document.createElement("strong");
          title.textContent = watch.title;
          const meta = document.createElement("span");
          meta.className = "notebook__watch-meta";
          const bits = [watch.type || "custom"];
          if (watch.dueDate) bits.push(BillingModule.formatShort(watch.dueDate));
          meta.textContent = bits.join(" · ");
          main.append(title, meta);
          if (watch.detail) {
            const d = document.createElement("p");
            d.textContent = watch.detail;
            main.appendChild(d);
          }
          const done = document.createElement("button");
          done.type = "button";
          done.className = "btn btn--ghost btn--sm";
          done.dataset.watchDone = watch.id;
          done.textContent = "Hecho";
          li.append(main, done);
          watchesEl.appendChild(li);
        });
      } else {
        watchesEl.hidden = true;
        watchesEl.innerHTML = "";
      }
    }

    if (!listEl) return;
    const fragment = document.createDocumentFragment();
    notes.forEach((note) => {
      const li = document.createElement("li");
      li.className = "notebook__item";
      const head = document.createElement("div");
      head.className = "notebook__item-head";
      const time = document.createElement("time");
      time.dateTime = new Date(note.createdAt).toISOString();
      time.textContent = stamp.format(note.createdAt);
      const del = document.createElement("button");
      del.type = "button";
      del.className = "notebook__delete";
      del.dataset.deleteNote = note.id;
      del.setAttribute("aria-label", "Eliminar nota");
      del.textContent = "✕";
      head.append(time, del);
      const body = document.createElement("p");
      body.textContent = note.body;
      li.append(head, body);
      fragment.appendChild(li);
    });
    listEl.appendChild(fragment);
  }

  renderNotebook() {
    const client = this.clients.find((c) => c.id === this.notebookClientId);
    this.#renderNotebookInto({
      client,
      watchesEl: this.dom.notebookWatches,
      listEl: this.dom.notebookList,
      emptyEl: this.dom.notebookEmpty,
    });
  }

  async handleAddNote(e) {
    e.preventDefault();
    const client = this.clients.find((c) => c.id === this.notebookClientId);
    const body = this.dom.notebookBody.value.trim();
    if (!client || !body) return;

    client.notes = Array.isArray(client.notes) ? client.notes : [];
    client.notes.push({ id: crypto.randomUUID(), body, createdAt: Date.now() });
    try {
      await this.persistState();
      this.dom.notebookForm.reset();
      this.renderNotebook();
      if (this.profileClientId === client.id) this.renderClientProfile();
      this.renderSwarm();
    } catch {
      client.notes.pop();
    }
  }

  async deleteNote(noteId) {
    const clientId = this.profileClientId || this.notebookClientId;
    const client = this.clients.find((c) => c.id === clientId);
    if (!client) return;
    const prev = client.notes;
    client.notes = (client.notes || []).filter((n) => n.id !== noteId);
    try {
      await this.persistState();
      this.renderNotebook();
      if (this.profileClientId === client.id) this.renderClientProfile();
      this.renderSwarm();
    } catch {
      client.notes = prev;
    }
  }

  /* ---------- Tooltip ---------- */
  handleNodeHover(e) {
    const el = e.target.closest(".node, .timeline-row, .orbit-node");
    if (!el) return;
    const client = this.clients.find((c) => c.id === el.dataset.id);
    if (!client) return;

    const days = BillingModule.daysUntil(client.nextBillingDate);
    const tip = this.dom.tooltip;
    tip.querySelector(".node-tooltip__name").textContent = client.name;
    const snap = this.clientSeoSnapshot(client);
    const seoLine =
      snap.host && snap.clicks != null
        ? `SEO ${snap.label} · ${GscModule.fmt(snap.clicks)} clics`
        : snap.host
          ? `SEO · ${snap.label}`
          : "Sin sitio SEO";
    tip.querySelector(".node-tooltip__plan").textContent = client.inDevelopment
      ? `Plan ${client.planType} · En desarrollo · ${seoLine}`
      : `Plan ${client.planType} · ${seoLine}`;
    tip.querySelector(".node-tooltip__date").textContent = client.inDevelopment
      ? BillingModule.formatLong(client.nextBillingDate)
      : `${BillingModule.formatLong(client.nextBillingDate)} · ${BillingModule.relativeLabel(days)}`;
    tip.querySelector(".node-tooltip__value").textContent = FinanceModule.formatCLP(client.valueCLP);
    tip.hidden = false;
    this.moveTooltip(e);
    if (!client.inDevelopment) this.setChartHighlight(client.nextBillingDate);
  }

  moveTooltip(e) {
    if (this.dom.tooltip.hidden) return;
    this.dom.tooltip.style.left = `${e.clientX}px`;
    this.dom.tooltip.style.top = `${e.clientY}px`;
  }

  hideTooltip() {
    this.dom.tooltip.hidden = true;
  }

  setChartHighlight(date) {
    this.highlightDate = date;
    this.dom.chartBars.querySelectorAll(".chart-bar").forEach((bar) => {
      bar.classList.toggle("is-active", bar.dataset.date === date);
    });
    this.dom.swarmGrid.querySelectorAll(".timeline-row").forEach((row) => {
      row.classList.toggle("is-highlighted", row.dataset.date === date);
    });
  }

  /* ---------- Cartera ---------- */
  renderChart() {
    const series = BillingModule.buildCashFlowSeries(this.activeClients(), this.chartDays);
    const hasBilling = this.activeClients().length > 0;
    this.dom.cashChartWrap.hidden = !hasBilling;
    if (!hasBilling) return;

    const maxTotal = Math.max(...series.map((b) => b.total), 1);
    const periodTotal = series.reduce((sum, b) => sum + b.total, 0);
    const nonZero = series.filter((b) => b.total > 0);
    const avgVal = nonZero.length ? nonZero.reduce((s, b) => s + b.total, 0) / nonZero.length : 0;

    this.dom.chartRangeLabel.textContent = `Próximos ${this.chartDays} días`;
    this.animateValue(this.dom.chartPeriodTotal, periodTotal, (v) => FinanceModule.formatCLP(Math.round(v)));
    this.dom.chartBars.innerHTML = "";

    const fragment = document.createDocumentFragment();
    if (avgVal > 0 && nonZero.length >= 2) {
      const avgLine = document.createElement("div");
      avgLine.className = "cash-chart__avg";
      avgLine.style.setProperty("--avg-pct", `${Math.min(96, Math.max(6, (avgVal / maxTotal) * 100))}%`);
      avgLine.innerHTML = `<span>Prom. ${FinanceModule.formatCLP(Math.round(avgVal))}</span>`;
      fragment.appendChild(avgLine);
    }
    series.forEach((bucket, idx) => {
      const bar = document.createElement("div");
      bar.className = "chart-bar";
      if (bucket.isToday) bar.classList.add("is-today");
      if (bucket.total > 0) {
        bar.classList.add("has-val");
        bar.style.setProperty("--bar-h", `${Math.max(6, (bucket.total / maxTotal) * 100)}%`);
      }
      bar.style.setProperty("--bar-i", String(Math.min(idx, 24)));
      bar.dataset.date = bucket.date;
      bar.title = bucket.total
        ? `${BillingModule.formatShort(bucket.date)}: ${FinanceModule.formatCLP(bucket.total)}`
        : BillingModule.formatShort(bucket.date);

      const tip = document.createElement("span");
      tip.className = "chart-bar__tip";
      tip.textContent = bucket.total
        ? `${BillingModule.formatShort(bucket.date)} · ${FinanceModule.formatCLP(bucket.total)}`
        : BillingModule.formatShort(bucket.date);
      bar.appendChild(tip);
      fragment.appendChild(bar);
    });
    this.dom.chartBars.appendChild(fragment);

    const first = series[0];
    const mid = series[Math.floor(series.length / 2)];
    const last = series[series.length - 1];
    this.dom.chartAxis.innerHTML = `
      <span>${BillingModule.formatShort(first.date)}</span>
      <span>${BillingModule.formatShort(mid.date)}</span>
      <span>${BillingModule.formatShort(last.date)}</span>
    `;
  }

  visibleClients() {
    const query = String(this.clientQuery || "").trim().toLowerCase();
    if (!query) return this.clients;
    return this.clients.filter((client) => {
      const blob = `${client.name} ${GscModule.hostsOf(client).join(" ")}`.toLowerCase();
      return blob.includes(query);
    });
  }

  renderSwarm() {
    const hasClients = this.clients.length > 0;
    const visible = this.visibleClients();
    const empty = this.dom.swarmEmpty?.querySelector("p");
    if (empty) empty.textContent = hasClients && !visible.length ? "Ningún cliente coincide." : "Sin clientes todavía.";
    this.dom.swarmEmpty.hidden = hasClients && visible.length > 0;
    const showOrbit = this.view === "orbit" && visible.length > 0;
    this.dom.orbitView.hidden = !showOrbit;
    this.dom.swarmGrid.hidden = !(this.view === "list" && visible.length > 0);

    if (!visible.length) return;
    if (showOrbit) this.renderOrbit();
    else this.renderList();
  }

  /**
   * Mapa orbital: radio = días hasta el cobro, tamaño = valor del contrato,
   * ángulo = distribución áurea (137.5°) para evitar solapamientos.
   */
  renderOrbit() {
    const container = this.dom.orbitNodes;
    container.innerHTML = "";
    this.dom.orbitWeb.innerHTML = "";

    this.dom.orbitCoreValue.textContent = FinanceModule.formatCLP(
      FinanceModule.computeMetrics(this.clients).mrr
    );

    const maxValue = Math.max(...this.clients.map((c) => Number(c.valueCLP) || 0), 1);
    const sorted = BillingModule.sortByBilling(this.visibleClients());
    const fragment = document.createDocumentFragment();
    const GOLDEN_ANGLE = 137.5;

    sorted.forEach((client, i) => {
      const isDev = Boolean(client.inDevelopment);
      const days = BillingModule.daysUntil(client.nextBillingDate);
      const urgency = isDev ? "normal" : BillingModule.urgency(days);

      let radiusPct;
      if (isDev) radiusPct = 42 + (i % 3) * 2;
      else if (days < 0) radiusPct = 12;
      else if (days <= 7) radiusPct = 10 + (days / 7) * 7;
      else if (days <= 14) radiusPct = 17 + ((days - 7) / 7) * 10;
      else if (days <= 30) radiusPct = 27 + ((days - 14) / 16) * 11;
      else radiusPct = Math.min(38 + ((days - 30) / 60) * 8, 46);

      const angleRad = ((i * GOLDEN_ANGLE) % 360) * (Math.PI / 180);
      const x = 50 + radiusPct * Math.cos(angleRad);
      const y = 50 + radiusPct * Math.sin(angleRad);
      const size = Math.round(44 + Math.sqrt((Number(client.valueCLP) || 0) / maxValue) * 40);

      const link = document.createElementNS("http://www.w3.org/2000/svg", "line");
      link.setAttribute("x1", "50");
      link.setAttribute("y1", "50");
      link.setAttribute("x2", String(x));
      link.setAttribute("y2", String(y));
      link.classList.add("orbit-link", isDev ? "orbit-link--dev" : `orbit-link--${client.planType}`);
      if (!isDev && urgency !== "normal") link.classList.add(`orbit-link--${urgency}`);
      this.dom.orbitWeb.appendChild(link);

      const node = document.createElement("div");
      node.className = isDev
        ? "orbit-node orbit-node--dev"
        : `orbit-node orbit-node--${client.planType}${urgency !== "normal" ? ` orbit-node--${urgency}` : ""}`;
      node.dataset.id = client.id;
      node.style.setProperty("--x", `${x}%`);
      node.style.setProperty("--y", `${y}%`);
      node.style.setProperty("--size", `${size}px`);
      node.style.setProperty("--float-speed", `${4.6 + (i % 4) * 0.55}s`);
      node.style.setProperty("--float-delay", `${(i % 5) * -1.2}s`);
      node.setAttribute("role", "button");
      node.setAttribute("aria-label", `${client.name} · abrir perfil`);
      node.title = `${client.name} · clic para abrir el perfil`;

      const initials = document.createElement("span");
      initials.className = "orbit-node__initials";
      initials.textContent = AppController.getInitials(client.name);

      const amount = document.createElement("span");
      amount.className = "orbit-node__amount";
      amount.textContent = isDev ? "dev" : days < 0 ? "vencido" : `${days}d`;

      node.append(initials, amount);
      fragment.appendChild(node);
    });

    container.appendChild(fragment);
  }

  portfolioStatus(client) {
    if (client.inDevelopment) return { key: "dev", pill: "En desarrollo", reason: "" };
    const days = BillingModule.daysUntil(client.nextBillingDate);
    const host = GscModule.hostOf(client.siteUrl);
    const data = host ? SeoStore.get(host) : null;
    const period = data ? GscModule.periodOf(data, "28d") : null;
    const clicks = Number(period?.totals?.clicks ?? data?.totals?.clicks ?? 0);
    const delta = Number(period?.delta?.clicks ?? data?.totalsDelta?.clicks ?? 0);
    const prev = Math.max(0, clicks - delta);
    const notIndexed = Number(data?.inventory?.notIndexed || 0);
    const signals = host ? this.visibleSignals(host) : [];
    const critical = signals.filter((signal) => Number(signal.severity) >= 3).length;
    const warning = signals.some((signal) => Number(signal.severity) >= 2);
    const graveDrop = prev >= 8 && delta < 0 && Math.abs(delta) / prev >= 0.3;
    if (days < 0) return { key: "critical", pill: "Incidente", reason: "Pago vencido" };
    if (notIndexed > 0) return { key: "critical", pill: "Incidente", reason: "Fuera de índice" };
    if (graveDrop) return { key: "critical", pill: "Incidente", reason: "Caída clics" };
    if (critical > 0) return { key: "critical", pill: "Incidente", reason: "Alerta crítica" };
    const audit = host ? this.auditData.get(host) : null;
    const gbp = host ? (this.gbpData.get(host)?.gbp || this.gbpData.get(host)) : null;
    const gaMissing = audit?.freshness?.ga4?.state === "missing";
    const mapsMissing = Boolean(audit) && !(gbp?.linked || gbp?.ok || gbp?.placeId || audit.coverage?.gbp);
    if (days <= 7) return { key: "warning", pill: "Atención", reason: days === 0 ? "Cobra hoy" : "Cobro pronto" };
    if (gaMissing) return { key: "warning", pill: "Atención", reason: "Falta Analytics" };
    if (mapsMissing) return { key: "warning", pill: "Atención", reason: "Falta Maps" };
    if (warning || (delta < 0 && prev > 0)) return { key: "warning", pill: "Atención", reason: delta < 0 ? "Bajan clics" : "Alerta media" };
    return { key: "healthy", pill: "Al día", reason: delta > 0 ? "Tráfico alza" : "" };
  }

  renderList() {
    const grid = this.dom.swarmGrid;
    grid.innerHTML = "";
    const fragment = document.createDocumentFragment();

    BillingModule.sortByBilling(this.visibleClients()).forEach((client, i) => {
      const isDev = Boolean(client.inDevelopment);
      const days = BillingModule.daysUntil(client.nextBillingDate);
      const urgency = isDev ? "dev" : BillingModule.urgency(days);

      const row = document.createElement("article");
      row.className = `timeline-row timeline-row--${urgency}`;
      row.dataset.id = client.id;
      row.dataset.date = client.nextBillingDate;
      row.setAttribute("role", "listitem");
      row.style.animationDelay = `${Math.min(i * 35, 500)}ms`;

      const rail = document.createElement("div");
      rail.className = "timeline-row__rail";
      const dot = document.createElement("span");
      dot.className = "timeline-row__dot";
      rail.appendChild(dot);

      const node = document.createElement("div");
      node.className = isDev ? "node node--dev" : `node node--${client.planType} node--${urgency}`;
      node.dataset.id = client.id;
      const dayLabel = document.createElement("span");
      dayLabel.className = "node__day";
      dayLabel.textContent = String(BillingModule.parseDate(client.nextBillingDate).getDate()).padStart(2, "0");
      const initials = document.createElement("span");
      initials.className = "node__initials";
      initials.textContent = AppController.getInitials(client.name);
      const core = document.createElement("span");
      core.className = "node__core";
      node.append(dayLabel, initials, core);

      const meta = document.createElement("div");
      meta.className = "timeline-row__meta";
      const dateEl = document.createElement("span");
      dateEl.className = "timeline-row__date";
      dateEl.textContent = BillingModule.formatShort(client.nextBillingDate);
      const status = this.portfolioStatus(client);
      row.classList.add(`row-status--${status.key}`);
      const nameEl = document.createElement("strong");
      nameEl.className = "timeline-row__name";
      const titleLine = document.createElement("span");
      titleLine.className = "timeline-row__titleline";
      const titleText = document.createElement("span");
      titleText.className = "timeline-row__title";
      titleText.textContent = client.name;
      const pill = document.createElement("span");
      pill.className = `row-pill row-pill--${status.key}`;
      pill.textContent = status.pill;
      titleLine.append(titleText, pill);
      if (status.reason) {
        const reason = document.createElement("span");
        reason.className = "row-reason";
        reason.textContent = status.reason;
        titleLine.appendChild(reason);
      }
      nameEl.appendChild(titleLine);
      const hostName = GscModule.hostOf(client.siteUrl);
      if (hostName) {
        const domain = document.createElement("span");
        domain.className = "timeline-row__domain";
        domain.textContent = hostName;
        nameEl.appendChild(domain);
      }
      const sub = document.createElement("div");
      sub.className = "timeline-row__sub";
      const countdown = document.createElement("span");
      countdown.className = "timeline-row__countdown";
      countdown.textContent = isDev ? "En desarrollo" : BillingModule.relativeLabel(days);
      const value = document.createElement("em");
      value.textContent = FinanceModule.formatCLP(client.valueCLP);
      sub.append(countdown, value);
      meta.append(dateEl, nameEl, sub);

      const snap = this.clientSeoSnapshot(client);
      const health = document.createElement("div");
      health.className = `timeline-row__health is-${snap.tone}`;
      const healthDot = document.createElement("i");
      healthDot.setAttribute("aria-hidden", "true");
      const healthText = document.createElement("span");
      if (snap.host && snap.clicks != null) {
        const d = GscModule.delta(snap.delta);
        healthText.textContent = `${GscModule.fmt(snap.clicks)} clics · ${d.text}`;
      } else {
        healthText.textContent = snap.label;
      }
      health.append(healthDot, healthText);
      meta.appendChild(health);

      const openReqs = (this.requests || []).filter((r) => r.clientId === client.id && r.status === "activa").length;
      if (openReqs) {
        const reqPill = document.createElement("span");
        reqPill.className = "timeline-row__reqs";
        reqPill.textContent = `${openReqs} solicitud${openReqs === 1 ? "" : "es"}`;
        meta.appendChild(reqPill);
      }

      if (client.lastCheckIn?.status) {
        const pill = document.createElement("span");
        pill.className = `checkin-pill is-${client.lastCheckIn.status}`;
        const age = client.lastCheckIn.at
          ? Math.floor((Date.now() - Number(client.lastCheckIn.at)) / 86400000)
          : null;
        pill.textContent =
          AppController.checkInLabel(client.lastCheckIn.status) +
          (age === 0 ? " · hoy" : age != null ? ` · hace ${age}d` : "");
        meta.appendChild(pill);
      }

      const actions = document.createElement("div");
      actions.className = "timeline-row__actions";

      const primary = document.createElement("button");
      primary.type = "button";
      if (isDev) {
        primary.className = "btn-row btn-row--live";
        primary.dataset.markLive = client.id;
        primary.textContent = "Activar";
      } else {
        primary.className = "btn-row btn-row--paid";
        primary.dataset.markPaid = client.id;
        primary.textContent = "Cobrado";
      }
      actions.appendChild(primary);

      const waHref = ContactModule.waLink(client.phone, client.name);
      if (waHref) {
        const wa = document.createElement("a");
        wa.className = "btn-row btn-row--wa";
        wa.href = waHref;
        wa.target = "_blank";
        wa.rel = "noopener";
        wa.textContent = "WhatsApp";
        actions.appendChild(wa);
      }

      const profileBtn = document.createElement("button");
      profileBtn.type = "button";
      profileBtn.className = "btn-row btn-row--edit";
      profileBtn.dataset.openProfile = client.id;
      profileBtn.textContent = "Perfil";

      const editBtn = document.createElement("button");
      editBtn.type = "button";
      editBtn.className = "btn-row btn-row--edit";
      editBtn.dataset.editClient = client.id;
      editBtn.textContent = "Editar";

      actions.append(profileBtn, editBtn);
      row.append(rail, node, meta, actions);
      fragment.appendChild(row);
    });

    grid.appendChild(fragment);
    if (this.highlightDate) this.setChartHighlight(this.highlightDate);
  }

  /* ---------- Rank & Rent ---------- */
  bindRankRentEvents() {
    this.dom.btnRrNew?.addEventListener("click", () => this.openRrDrawer(null));
    this.dom.btnRrImport?.addEventListener("click", () => this.openRrImport());
    this.dom.btnRrImportClose?.addEventListener("click", () => { if (this.dom.rrImport) this.dom.rrImport.hidden = true; });
    this.dom.btnRrImportConfirm?.addEventListener("click", () => this.confirmRrImport());
    this.dom.btnRrDrawerClose?.addEventListener("click", () => this.closeRrDrawer());
    this.dom.rrDrawerBackdrop?.addEventListener("click", () => this.closeRrDrawer());

    this.dom.btnRrDrawerSeo?.addEventListener("click", () => {
      const item = this.rankRent.find((x) => x.id === this.editingRrId);
      const host = RankRentModule.hostOf(item);
      if (!host) return;
      this.closeRrDrawer();
      this.selectSeoHost(host);
      this.setModule("seo");
    });

    this.dom.rrSort?.addEventListener("change", () => {
      this.rrSort = this.dom.rrSort.value || "focus";
      this.renderRankRent();
    });

    this.dom.rrSearch?.addEventListener("input", () => {
      this.rrQuery = this.dom.rrSearch.value.trim().toLowerCase();
      this.renderRankRent();
    });

    this.dom.rrFilters?.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-rr-filter]");
      if (!btn) return;
      this.setRrFilter(btn.dataset.rrFilter);
    });

    this.dom.rrKpis?.addEventListener("click", (e) => {
      const btn = e.target.closest("[data-rr-kpi]");
      if (!btn) return;
      const kpi = btn.dataset.rrKpi;
      if (kpi === "rented") this.setRrFilter("rented");
      else if (kpi === "ready") this.setRrFilter("available");
      else if (kpi === "due") this.setRrFilter("attention");
      else if (kpi === "upcoming") this.setRrFilter("upcoming");
    });

    this.dom.rrBoard?.addEventListener("click", (e) => this.handleRrBoardClick(e));

    this.dom.btnRrQuickFlow?.addEventListener("click", () => {
      if (this.editingRrId) this.toggleRrFlow(this.editingRrId);
    });
    this.dom.btnRrQuickReview?.addEventListener("click", () => {
      if (this.editingRrId) this.markRrReviewed(this.editingRrId);
    });
    this.dom.btnRrQuickGmb?.addEventListener("click", () => {
      if (this.editingRrId) this.cycleRrGmb(this.editingRrId);
    });
    this.dom.btnRrQuickPrio?.addEventListener("click", () => {
      if (this.editingRrId) this.cycleRrPriority(this.editingRrId);
    });

    this.dom.rrTaskForm?.addEventListener("submit", (e) => this.handleRrTaskAdd(e));
    this.dom.rrTaskList?.addEventListener("click", (e) => this.handleRrTaskClick(e));
    this.dom.rrContactForm?.addEventListener("submit", (e) => this.handleRrContactAdd(e));
    this.dom.rrContactList?.addEventListener("click", (e) => this.handleRrContactClick(e));
    this.dom.rrForm?.addEventListener("submit", (e) => this.handleRrFormSubmit(e));
    this.dom.btnRrDelete?.addEventListener("click", () => {
      if (this.editingRrId) this.deleteRrItem(this.editingRrId);
    });

    this.dom.rrSiteUrl?.addEventListener("change", () => {
      if (this.dom.rrTitle && !this.dom.rrTitle.value.trim() && this.dom.rrSiteUrl.value.trim()) {
        const host = GscModule.hostOf(
          this.dom.rrSiteUrl.value.includes("://")
            ? this.dom.rrSiteUrl.value
            : `https://${this.dom.rrSiteUrl.value}`
        );
        if (host) this.dom.rrTitle.value = host;
      }
    });
  }

  setRrFilter(filter) {
    this.rrFilter = filter || "all";
    this.dom.rrFilters?.querySelectorAll("[data-rr-filter]").forEach((btn) => {
      const active = btn.dataset.rrFilter === this.rrFilter;
      btn.classList.toggle("is-active", active);
      btn.setAttribute("aria-selected", String(active));
    });
    this.renderRankRent();
  }

  renderRrGscDatalist() {
    const dl = this.dom.rrGscHosts;
    if (!dl) return;
    const hosts = [...new Set([
      ...(this.seoProperties || []).map((p) => p.host),
      ...(this.seoConnection?.hosts || []),
    ])].filter(Boolean);
    dl.innerHTML = "";
    hosts.forEach((host) => {
      const opt = document.createElement("option");
      opt.value = `https://${host}`;
      dl.appendChild(opt);
    });
  }

  effectiveRrGmb(item) {
    const host = RankRentModule.hostOf(item);
    const pack = host ? this.gbpData.get(host) : null;
    const gbp = pack?.gbp || pack?.raw || null;
    const linked = Boolean(gbp?.linked || gbp?.ok || gbp?.placeId);
    if (linked) {
      return {
        status: "active",
        url: gbp?.googleMapsUri || item.gmbUrl || "",
        auto: true,
        rating: gbp?.rating ?? null,
        reviews: gbp?.userRatingCount ?? null,
        name: gbp?.displayName || "",
      };
    }
    return {
      status: item.gmbStatus || "none",
      url: item.gmbUrl || "",
      auto: false,
      rating: null,
      reviews: null,
      name: "",
    };
  }

  async warmRankRentGbp() {
    const hosts = (this.rankRent || [])
      .map((item) => RankRentModule.hostOf(item))
      .filter((host) => host && !this.gbpData.has(host) && !this.rrGbpQueued.has(host));
    if (!hosts.length) return;
    hosts.forEach((h) => this.rrGbpQueued.add(h));
    let anyLinked = false;
    for (const host of hosts) {
      try {
        const data = await GbpModule.status(host, false);
        this.gbpData.set(host, data);
        if (data?.gbp?.linked || data?.gbp?.ok || data?.gbp?.placeId) {
          anyLinked = true;
        }
      } catch {
        /* sin ficha o API key no configurada */
      }
      await new Promise((r) => setTimeout(r, 80));
    }
    if (anyLinked && this.module === "rankrent") {
      this.renderRankRent();
    }
  }

  renderRankRent() {
    if (!this.dom.panelRankRent) return;
    // Las estrellas de cada fila salen del radar; si SEO aún no lo cargó, lo pedimos acá.
    if (!this.seoRadarLoaded && !this.seoRadarLoading) this.loadSeoRadar();
    const items = (this.rankRent || []).map(RankRentModule.migrate);

    // KPIs globales sobre toda la cartera Rank & Rent
    const rented = items.filter((i) => i.stage === "rented");
    const trial = items.filter((i) => i.stage === "trial");
    const mrr = rented.reduce((sum, i) => sum + (Number(i.monthlyCLP) || 0), 0);
    const trialMrr = trial.reduce((sum, i) => sum + (Number(i.monthlyCLP) || 0), 0);
    const ready = items.filter((i) => i.stage === "available" && i.flowOk);
    const due = items.filter((i) => {
      if (i.stage === "upcoming") return false;
      const rev = RankRentModule.reviewInfo(i);
      return rev.overdue || rev.dueSoon;
    });
    const overdueCount = due.filter((i) => RankRentModule.reviewInfo(i).overdue).length;
    const upcoming = items.filter((i) => i.stage === "upcoming");

    if (this.dom.rrKpiMrr) {
      this.dom.rrKpiMrr.textContent = FinanceModule.formatCLP(mrr);
      this.dom.rrKpiMrrMeta.textContent = trialMrr
        ? `${rented.length} arrendada${rented.length === 1 ? "" : "s"} · +${FinanceModule.formatCLP(trialMrr)} prueba`
        : `${rented.length} arrendada${rented.length === 1 ? "" : "s"}`;
    }
    if (this.dom.rrKpiReady) {
      this.dom.rrKpiReady.textContent = String(ready.length);
      this.dom.rrKpiReadyMeta.textContent = ready.length ? "Con buen flujo, listas" : "Ninguna libre con flujo";
    }
    if (this.dom.rrKpiDue) {
      this.dom.rrKpiDue.textContent = String(due.length);
      this.dom.rrKpiDueMeta.textContent = overdueCount
        ? `${overdueCount} vencida${overdueCount === 1 ? "" : "s"}`
        : due.length
          ? "Vencen en ≤7d"
          : "Todo al día";
    }
    if (this.dom.rrKpiUpcoming) {
      this.dom.rrKpiUpcoming.textContent = String(upcoming.length);
      this.dom.rrKpiUpcomingMeta.textContent = upcoming.length ? "En pipeline" : "Sin ideas cargadas";
    }

    if (this.dom.rrCount) {
      this.dom.rrCount.textContent = `${items.length} activo${items.length === 1 ? "" : "s"}`;
    }

    // Filtrado
    const q = this.rrQuery;
    const filtered = items.filter((item) => {
      if (this.rrFilter === "attention" && !RankRentModule.needsAttention(item)) return false;
      if (["rented", "trial", "available", "upcoming"].includes(this.rrFilter) && item.stage !== this.rrFilter) {
        return false;
      }
      if (!q) return true;
      const contactBlob = (item.contacts || []).map((c) => `${c.name} ${c.phone}`).join(" ");
      const hay = `${item.code} ${item.title} ${item.siteUrl} ${item.niche} ${item.city} ${contactBlob}`.toLowerCase();
      return hay.includes(q);
    });

    // Ordenamiento
    const sorted = [...filtered].sort((a, b) => {
      if (this.rrSort === "mrr") {
        const diff = (b.monthlyCLP || 0) - (a.monthlyCLP || 0);
        if (diff !== 0) return diff;
      } else if (this.rrSort === "review") {
        const ra = RankRentModule.reviewInfo(a);
        const rb = RankRentModule.reviewInfo(b);
        const da = ra.daysLeft === null ? 9999 : ra.daysLeft;
        const db = rb.daysLeft === null ? 9999 : rb.daysLeft;
        if (da !== db) return da - db;
      }
      const sa = RankRentModule.attentionScore(a, this.effectiveRrGmb(a).status);
      const sb = RankRentModule.attentionScore(b, this.effectiveRrGmb(b).status);
      if (sb !== sa) return sb - sa;
      return (b.monthlyCLP || 0) - (a.monthlyCLP || 0);
    });

    const board = this.dom.rrBoard;
    if (!board) return;
    board.innerHTML = "";

    const hasAny = items.length > 0;
    const hasVisible = sorted.length > 0;
    board.hidden = !hasVisible;
    if (this.dom.rrEmpty) {
      this.dom.rrEmpty.hidden = hasVisible;
      if (this.dom.rrEmptyText) {
        this.dom.rrEmptyText.textContent = hasAny
          ? "No hay páginas que coincidan con ese filtro o búsqueda."
          : "Sin activos de Rank & Rent todavía. Agrega tu primera web o un próximo proyecto.";
      }
    }
    if (!hasVisible) return;

    const table = document.createElement("table");
    table.className = "rr-table";
    table.innerHTML = `
      <thead>
        <tr>
          <th>Prio</th>
          <th>Página / Proyecto</th>
          <th>Estado · MRR</th>
          <th>Flujo · 45d</th>
          <th>GMB</th>
          <th>Contacto</th>
          <th>Tareas</th>
        </tr>
      </thead>
    `;
    const tbody = document.createElement("tbody");

    sorted.forEach((item) => {
      tbody.appendChild(this.#buildRrRow(item));
    });

    table.appendChild(tbody);
    board.appendChild(table);
  }

  #buildRrRow(item) {
    const tr = document.createElement("tr");
    const prioInfo = RankRentModule.PRIORITIES[item.priority] || RankRentModule.PRIORITIES[2];
    const stageInfo = RankRentModule.STAGES[item.stage] || RankRentModule.STAGES.available;
    const rev = RankRentModule.reviewInfo(item);
    const trialDays = RankRentModule.trialDaysLeft(item);
    const host = RankRentModule.hostOf(item);
    const seoSnap = host ? SeoStore.get(host) : null;
    const gmb = this.effectiveRrGmb(item);
    const gmbInfo = RankRentModule.GMB_STATES[gmb.status] || RankRentModule.GMB_STATES.none;
    const openTasks = RankRentModule.openTasks(item);
    const contact = RankRentModule.primaryContact(item);
    const extraContacts = Math.max(0, (item.contacts || []).length - (contact ? 1 : 0));

    tr.className = `rr-row rr-row--${stageInfo.tone}`;
    if (rev.overdue && item.stage !== "upcoming") tr.classList.add("is-overdue");
    tr.dataset.rrRow = item.id;

    // 1. Prioridad (1 clic)
    const tdPrio = document.createElement("td");
    tdPrio.dataset.label = "Prioridad";
    const prioBtn = document.createElement("button");
    prioBtn.type = "button";
    prioBtn.className = `rr-prio rr-prio--${prioInfo.tone}`;
    prioBtn.dataset.rrPrio = item.id;
    prioBtn.title = `Prioridad ${prioInfo.label} (clic para cambiar)`;
    prioBtn.textContent = prioInfo.short;
    tdPrio.appendChild(prioBtn);

    // 2. Activo / Dominio + SEO
    const tdAsset = document.createElement("td");
    tdAsset.dataset.label = "Activo";
    const assetWrap = document.createElement("div");
    assetWrap.className = "rr-asset";

    const titleBtn = document.createElement("button");
    titleBtn.type = "button";
    titleBtn.className = "rr-asset__title";
    titleBtn.dataset.rrOpen = item.id;
    titleBtn.textContent = item.title;
    assetWrap.appendChild(titleBtn);

    const sub = document.createElement("div");
    sub.className = "rr-asset__sub";
    if (host) {
      const hostLink = document.createElement("a");
      hostLink.className = "rr-asset__host";
      hostLink.href = item.siteUrl.includes("://") ? item.siteUrl : `https://${host}`;
      hostLink.target = "_blank";
      hostLink.rel = "noopener";
      hostLink.textContent = host;
      sub.appendChild(hostLink);
    }
    const tags = [item.niche, item.city].filter(Boolean).join(" · ");
    if (tags) {
      const tagSpan = document.createElement("span");
      tagSpan.className = "rr-asset__meta";
      tagSpan.textContent = tags;
      sub.appendChild(tagSpan);
    }
    if (seoSnap && !seoSnap.error && seoSnap.summary) {
      const gscSpan = document.createElement("span");
      gscSpan.className = "rr-asset__clicks";
      gscSpan.textContent = `${GscModule.fmt(seoSnap.summary.clicks)} clics`;
      sub.appendChild(gscSpan);
    }
    if (host) {
      const health = this.seoHealthFor(host);
      const starsSpan = document.createElement("span");
      starsSpan.className = "rr-asset__stars";
      starsSpan.innerHTML = SeoStars.html(health);
      sub.appendChild(starsSpan);
    }
    if (item.clientId) {
      const mirror = document.createElement("span");
      mirror.className = "client-badge-rr";
      mirror.title = "Vinculado a un cliente: los cobros siguen en Clientes";
      mirror.textContent = "CLIENTE";
      sub.appendChild(mirror);
    }
    if (host) {
      const seoBtn = document.createElement("button");
      seoBtn.type = "button";
      seoBtn.className = "rr-mini-link";
      seoBtn.dataset.rrSeo = host;
      seoBtn.textContent = "SEO";
      sub.appendChild(seoBtn);
    }
    assetWrap.appendChild(sub);
    tdAsset.appendChild(assetWrap);

    // 3. Estado comercial + MRR
    const tdStage = document.createElement("td");
    tdStage.dataset.label = "Estado";
    const stageWrap = document.createElement("div");
    stageWrap.className = "rr-stage-cell";
    const stagePill = document.createElement("button");
    stagePill.type = "button";
    stagePill.className = `rr-stage rr-stage--${stageInfo.tone}`;
    stagePill.dataset.rrOpen = item.id;
    stagePill.textContent = stageInfo.label;
    stageWrap.appendChild(stagePill);

    const moneyLine = document.createElement("span");
    moneyLine.className = "rr-money";
    if (item.monthlyCLP > 0) {
      moneyLine.textContent = FinanceModule.formatCLP(item.monthlyCLP) + (item.billingDay ? ` · día ${item.billingDay}` : "");
    } else if (trialDays !== null) {
      moneyLine.textContent = trialDays < 0 ? "Prueba vencida" : trialDays === 0 ? "Prueba vence hoy" : `Prueba ${trialDays}d`;
    } else {
      moneyLine.textContent = item.stage === "upcoming" ? "En cola" : "—";
    }
    stageWrap.appendChild(moneyLine);
    tdStage.appendChild(stageWrap);

    // 4. Buen flujo + Reloj 45d (1 clic)
    const tdFlow = document.createElement("td");
    tdFlow.dataset.label = "Flujo · 45d";
    const flowWrap = document.createElement("div");
    flowWrap.className = "rr-flow-cell";

    const flowBtn = document.createElement("button");
    flowBtn.type = "button";
    flowBtn.className = `rr-pill ${item.flowOk ? "is-ok" : "is-muted"}`;
    flowBtn.dataset.rrFlow = item.id;
    flowBtn.title = "Clic para marcar o desmarcar buen flujo";
    flowBtn.textContent = item.flowOk ? "✓ Buen flujo" : "○ Sin flujo";

    const revBtn = document.createElement("button");
    revBtn.type = "button";
    revBtn.className = `rr-rev rr-rev--${rev.state}`;
    revBtn.dataset.rrReview = item.id;
    revBtn.title = `Última revisión: ${item.lastReviewedAt || "Nunca"} · Clic para marcar revisado hoy (reinicia ${item.reviewCycleDays}d)`;
    revBtn.textContent = item.stage === "upcoming" && !item.lastReviewedAt ? "Por lanzar" : `${rev.label} ↻`;

    flowWrap.append(flowBtn, revBtn);
    tdFlow.appendChild(flowWrap);

    // 5. Ficha GMB (1 clic)
    const tdGmb = document.createElement("td");
    tdGmb.dataset.label = "GMB";
    const gmbWrap = document.createElement("div");
    gmbWrap.className = "rr-gmb-cell";
    const gmbBtn = document.createElement("button");
    gmbBtn.type = "button";
    gmbBtn.className = `rr-pill is-gmb-${gmbInfo.tone}`;
    gmbBtn.dataset.rrGmb = item.id;
    gmbBtn.title = gmb.auto ? "Detectada automáticamente desde Google Maps" : "Clic para cambiar estado de GMB";
    gmbBtn.textContent = gmb.status === "active"
      ? (gmb.rating != null ? `✓ GMB ${gmb.rating}★` : "✓ GMB")
      : gmbInfo.label;
    gmbWrap.appendChild(gmbBtn);
    if (gmb.url) {
      const mapsLink = document.createElement("a");
      mapsLink.className = "rr-mini-link";
      mapsLink.href = gmb.url;
      mapsLink.target = "_blank";
      mapsLink.rel = "noopener";
      mapsLink.textContent = "Maps";
      gmbWrap.appendChild(mapsLink);
    }
    tdGmb.appendChild(gmbWrap);

    // 6. Contacto comercial
    const tdContact = document.createElement("td");
    tdContact.dataset.label = "Contacto";
    const cWrap = document.createElement("div");
    cWrap.className = "rr-contact-cell";
    if (contact) {
      const nameBtn = document.createElement("button");
      nameBtn.type = "button";
      nameBtn.className = "rr-contact__name";
      nameBtn.dataset.rrOpen = item.id;
      nameBtn.textContent = contact.name + (extraContacts ? ` +${extraContacts}` : "");
      cWrap.appendChild(nameBtn);

      const wa = ContactModule.waLink(contact.phone, contact.name);
      if (wa) {
        const waLink = document.createElement("a");
        waLink.className = "rr-wa-btn";
        waLink.href = wa;
        waLink.target = "_blank";
        waLink.rel = "noopener";
        waLink.textContent = "WA";
        waLink.title = `Abrir WhatsApp con ${contact.name}`;
        cWrap.appendChild(waLink);
      }
    } else {
      const addContact = document.createElement("button");
      addContact.type = "button";
      addContact.className = "rr-muted-btn";
      addContact.dataset.rrOpen = item.id;
      addContact.textContent = "+ Contacto";
      cWrap.appendChild(addContact);
    }
    tdContact.appendChild(cWrap);

    // 7. Tareas pendientes (1 clic en la principal)
    const tdTasks = document.createElement("td");
    tdTasks.dataset.label = "Tareas";
    const tWrap = document.createElement("div");
    tWrap.className = "rr-task-cell";
    if (openTasks.length) {
      const first = openTasks[0];
      const doneBtn = document.createElement("button");
      doneBtn.type = "button";
      doneBtn.className = "rr-task-quick";
      doneBtn.dataset.rrTaskDone = `${item.id}::${first.id}`;
      doneBtn.title = `Completar: ${first.title}`;
      doneBtn.textContent = `○ ${first.title}`;
      tWrap.appendChild(doneBtn);

      if (openTasks.length > 1) {
        const moreBtn = document.createElement("button");
        moreBtn.type = "button";
        moreBtn.className = "rr-mini-link";
        moreBtn.dataset.rrOpen = item.id;
        moreBtn.textContent = `+${openTasks.length - 1}`;
        tWrap.appendChild(moreBtn);
      }
    } else {
      const addTask = document.createElement("button");
      addTask.type = "button";
      addTask.className = "rr-muted-btn";
      addTask.dataset.rrOpen = item.id;
      addTask.textContent = "+ Tarea";
      tWrap.appendChild(addTask);
    }
    tdTasks.appendChild(tWrap);

    tr.append(tdPrio, tdAsset, tdStage, tdFlow, tdGmb, tdContact, tdTasks);
    return tr;
  }

  handleRrBoardClick(e) {
    const prio = e.target.closest("[data-rr-prio]");
    if (prio) {
      this.cycleRrPriority(prio.dataset.rrPrio);
      return;
    }
    const flow = e.target.closest("[data-rr-flow]");
    if (flow) {
      this.toggleRrFlow(flow.dataset.rrFlow);
      return;
    }
    const rev = e.target.closest("[data-rr-review]");
    if (rev) {
      this.markRrReviewed(rev.dataset.rrReview);
      return;
    }
    const gmb = e.target.closest("[data-rr-gmb]");
    if (gmb) {
      this.cycleRrGmb(gmb.dataset.rrGmb);
      return;
    }
    const taskDone = e.target.closest("[data-rr-task-done]");
    if (taskDone) {
      const [itemId, taskId] = taskDone.dataset.rrTaskDone.split("::");
      this.toggleRrTask(itemId, taskId);
      return;
    }
    const seoBtn = e.target.closest("[data-rr-seo]");
    if (seoBtn) {
      this.selectSeoHost(seoBtn.dataset.rrSeo);
      this.setModule("seo");
      return;
    }
    const open = e.target.closest("[data-rr-open]");
    if (open) {
      this.openRrDrawer(open.dataset.rrOpen);
    }
  }

  async saveRrChange(item, prevSnapshot, toastText) {
    try {
      await this.persistState();
      this.renderRankRent();
      if (this.editingRrId === item.id && this.dom.rrDrawer && !this.dom.rrDrawer.hidden) {
        this.renderRrDrawer();
      }
      if (toastText) this.showToast(toastText);
    } catch {
      Object.assign(item, prevSnapshot);
      this.renderRankRent();
    }
  }

  async cycleRrPriority(id) {
    const item = this.rankRent.find((x) => x.id === id);
    if (!item) return;
    const prev = { ...item };
    item.priority = RankRentModule.cyclePriority(item.priority);
    const label = RankRentModule.PRIORITIES[item.priority]?.label || "Media";
    await this.saveRrChange(item, prev, `Prioridad: ${label}`);
  }

  async toggleRrFlow(id) {
    const item = this.rankRent.find((x) => x.id === id);
    if (!item) return;
    const prev = { ...item };
    item.flowOk = !item.flowOk;
    if (item.flowOk && !item.lastReviewedAt) {
      item.lastReviewedAt = BillingModule.toISODate(new Date());
    }
    await this.saveRrChange(item, prev, item.flowOk ? "Marcada con buen flujo" : "Flujo desmarcado");
  }

  async markRrReviewed(id) {
    const item = this.rankRent.find((x) => x.id === id);
    if (!item) return;
    const prev = { ...item };
    item.lastReviewedAt = BillingModule.toISODate(new Date());
    const cycle = item.reviewCycleDays || 45;
    await this.saveRrChange(item, prev, `Revisada hoy · próximo aviso en ${cycle}d`);
  }

  async cycleRrGmb(id) {
    const item = this.rankRent.find((x) => x.id === id);
    if (!item) return;
    const prev = { ...item };
    item.gmbStatus = RankRentModule.cycleGmb(item.gmbStatus);
    const label = RankRentModule.GMB_STATES[item.gmbStatus]?.label || item.gmbStatus;
    await this.saveRrChange(item, prev, `GMB: ${label}`);
  }

  async toggleRrTask(itemId, taskId) {
    const item = this.rankRent.find((x) => x.id === itemId);
    if (!item) return;
    const task = (item.tasks || []).find((t) => t.id === taskId);
    if (!task) return;
    const prevDone = task.done;
    task.done = !task.done;
    try {
      await this.persistState();
      this.renderRankRent();
      if (this.editingRrId === itemId && this.dom.rrDrawer && !this.dom.rrDrawer.hidden) {
        this.renderRrDrawer();
      }
      if (task.done) this.showToast("Tarea completada");
    } catch {
      task.done = prevDone;
      this.renderRankRent();
    }
  }

  openRrDrawer(id) {
    if (!this.dom.rrDrawer) return;
    this.editingRrId = id || null;
    this.renderRrDrawer();
    this.openDrawer(this.dom.rrDrawer, this.dom.rrDrawerBackdrop);
    (id ? this.dom.rrTaskInput : this.dom.rrTitle)?.focus();
  }

  closeRrDrawer() {
    if (!this.dom.rrDrawer || (this.dom.rrDrawer.hidden && !this.editingRrId)) return;
    this.closeDrawer(this.dom.rrDrawer, this.dom.rrDrawerBackdrop);
    this.editingRrId = null;
  }

  renderRrDrawer() {
    const item = this.editingRrId ? this.rankRent.find((x) => x.id === this.editingRrId) : null;
    const isNew = !item;

    if (this.dom.rrDrawerCode) {
      this.dom.rrDrawerCode.textContent = isNew ? "Nuevo activo" : (item.code || "Rank & Rent");
    }
    if (this.dom.rrDrawerTitle) {
      this.dom.rrDrawerTitle.textContent = isNew ? "Agregar web o próximo proyecto" : item.title;
    }
    if (this.dom.rrDrawerMeta) {
      this.dom.rrDrawerMeta.textContent = isNew
        ? "Completa lo mínimo necesario y guarda."
        : [RankRentModule.hostOf(item), item.niche, item.city].filter(Boolean).join(" · ") || "Sin dominio aún";
    }

    const host = item ? RankRentModule.hostOf(item) : "";
    if (this.dom.btnRrDrawerSeo) {
      this.dom.btnRrDrawerSeo.hidden = !host;
    }
    if (this.dom.rrDrawerQuick) this.dom.rrDrawerQuick.hidden = isNew;
    if (this.dom.rrTasksSection) this.dom.rrTasksSection.hidden = isNew;
    if (this.dom.rrContactsSection) this.dom.rrContactsSection.hidden = isNew;
    if (this.dom.btnRrDelete) this.dom.btnRrDelete.hidden = isNew;
    if (this.dom.btnRrSave) this.dom.btnRrSave.textContent = isNew ? "Crear activo" : "Guardar cambios";

    if (item) {
      const prioInfo = RankRentModule.PRIORITIES[item.priority] || RankRentModule.PRIORITIES[2];
      const gmb = this.effectiveRrGmb(item);
      const gmbInfo = RankRentModule.GMB_STATES[gmb.status] || RankRentModule.GMB_STATES.none;
      const rev = RankRentModule.reviewInfo(item);

      if (this.dom.btnRrQuickFlow) {
        this.dom.btnRrQuickFlow.textContent = item.flowOk ? "✓ Buen flujo" : "○ Sin flujo";
        this.dom.btnRrQuickFlow.classList.toggle("is-on", item.flowOk);
      }
      if (this.dom.btnRrQuickReview) {
        this.dom.btnRrQuickReview.textContent = `Revisado hoy (${rev.short})`;
        this.dom.btnRrQuickReview.classList.toggle("is-warn", rev.overdue);
      }
      if (this.dom.btnRrQuickGmb) {
        this.dom.btnRrQuickGmb.textContent = `GMB: ${gmbInfo.label}`;
        this.dom.btnRrQuickGmb.classList.toggle("is-on", gmb.status === "active");
      }
      if (this.dom.btnRrQuickPrio) {
        this.dom.btnRrQuickPrio.textContent = `Prio ${prioInfo.short} (${prioInfo.label})`;
      }

      this.#renderRrDrawerTasks(item);
      this.#renderRrDrawerContacts(item);
    }

    this.dom.rrIdField.value = item?.id || "";
    this.dom.rrTitle.value = item?.title || "";
    this.dom.rrSiteUrl.value = item?.siteUrl || "";
    this.dom.rrNiche.value = item?.niche || "";
    this.dom.rrCity.value = item?.city || "";
    this.dom.rrStage.value = item?.stage || "available";
    this.dom.rrPriority.value = String(item?.priority || 2);
    this.dom.rrMonthlyCLP.value = item?.monthlyCLP ? String(item.monthlyCLP) : "";
    this.dom.rrBillingDay.value = item?.billingDay ? String(item.billingDay) : "";
    this.dom.rrGmbStatus.value = item?.gmbStatus || "none";
    this.dom.rrCycleDays.value = String(item?.reviewCycleDays || 45);
    this.dom.rrLastReviewedAt.value = item?.lastReviewedAt || "";
    this.dom.rrTrialEndsAt.value = item?.trialEndsAt || "";
    this.dom.rrGmbUrl.value = item?.gmbUrl || "";
    this.dom.rrFlowOk.checked = Boolean(item?.flowOk);
    this.dom.rrNotes.value = item?.notes || "";
  }

  #renderRrDrawerTasks(item) {
    const list = this.dom.rrTaskList;
    if (!list) return;
    const tasks = [...(item.tasks || [])].sort((a, b) => Number(a.done) - Number(b.done));
    const openCount = tasks.filter((t) => !t.done).length;
    if (this.dom.rrTaskCount) {
      this.dom.rrTaskCount.textContent = `${openCount} abierta${openCount === 1 ? "" : "s"}`;
    }
    if (this.dom.rrTaskEmpty) this.dom.rrTaskEmpty.hidden = tasks.length > 0;
    list.innerHTML = "";
    tasks.forEach((task) => {
      const li = document.createElement("li");
      li.className = `rr-task-item${task.done ? " is-done" : ""}`;

      const toggle = document.createElement("button");
      toggle.type = "button";
      toggle.className = "rr-task-item__toggle";
      toggle.dataset.rrDrawerTaskToggle = task.id;
      toggle.textContent = task.done ? "✓" : "";
      toggle.setAttribute("aria-label", task.done ? "Reabrir tarea" : "Completar tarea");

      const title = document.createElement("span");
      title.className = "rr-task-item__title";
      title.textContent = task.title;

      const del = document.createElement("button");
      del.type = "button";
      del.className = "rr-item-del";
      del.dataset.rrDrawerTaskDel = task.id;
      del.setAttribute("aria-label", "Eliminar tarea");
      del.textContent = "✕";

      li.append(toggle, title, del);
      list.appendChild(li);
    });
  }

  #renderRrDrawerContacts(item) {
    const list = this.dom.rrContactList;
    if (!list) return;
    const contacts = item.contacts || [];
    if (this.dom.rrContactCount) {
      this.dom.rrContactCount.textContent = String(contacts.length);
    }
    if (this.dom.rrContactEmpty) this.dom.rrContactEmpty.hidden = contacts.length > 0;
    list.innerHTML = "";
    contacts.forEach((contact) => {
      const li = document.createElement("li");
      li.className = "rr-contact-item";

      const info = document.createElement("div");
      info.className = "rr-contact-item__info";
      const top = document.createElement("div");
      top.className = "rr-contact-item__top";
      const strong = document.createElement("strong");
      strong.textContent = contact.name;
      const role = document.createElement("span");
      role.className = `rr-role rr-role--${contact.role || "lead"}`;
      role.textContent = RankRentModule.CONTACT_ROLES[contact.role] || "Interesado";
      top.append(strong, role);
      info.appendChild(top);

      const metaBits = [contact.phone, contact.note].filter(Boolean).join(" · ");
      if (metaBits) {
        const meta = document.createElement("small");
        meta.textContent = metaBits;
        info.appendChild(meta);
      }

      const actions = document.createElement("div");
      actions.className = "rr-contact-item__actions";
      const wa = ContactModule.waLink(contact.phone, contact.name);
      if (wa) {
        const waBtn = document.createElement("a");
        waBtn.className = "rr-wa-btn";
        waBtn.href = wa;
        waBtn.target = "_blank";
        waBtn.rel = "noopener";
        waBtn.textContent = "WhatsApp";
        actions.appendChild(waBtn);
      }
      const del = document.createElement("button");
      del.type = "button";
      del.className = "rr-item-del";
      del.dataset.rrContactDel = contact.id;
      del.setAttribute("aria-label", "Eliminar contacto");
      del.textContent = "✕";
      actions.appendChild(del);

      li.append(info, actions);
      list.appendChild(li);
    });
  }

  async handleRrTaskAdd(e) {
    e.preventDefault();
    const item = this.rankRent.find((x) => x.id === this.editingRrId);
    if (!item) return;
    const title = this.dom.rrTaskInput.value.trim();
    if (!title) return;
    const prev = [...(item.tasks || [])];
    item.tasks = [
      ...prev,
      { id: `t-${Date.now().toString(36)}`, title, done: false, createdAt: Date.now() },
    ];
    this.dom.rrTaskInput.value = "";
    try {
      await this.persistState();
      this.renderRankRent();
      this.renderRrDrawer();
    } catch {
      item.tasks = prev;
    }
  }

  async handleRrTaskClick(e) {
    const item = this.rankRent.find((x) => x.id === this.editingRrId);
    if (!item) return;
    const toggle = e.target.closest("[data-rr-drawer-task-toggle]");
    if (toggle) {
      await this.toggleRrTask(item.id, toggle.dataset.rrDrawerTaskToggle);
      return;
    }
    const del = e.target.closest("[data-rr-drawer-task-del]");
    if (del) {
      const prev = [...(item.tasks || [])];
      item.tasks = prev.filter((t) => t.id !== del.dataset.rrDrawerTaskDel);
      try {
        await this.persistState();
        this.renderRankRent();
        this.renderRrDrawer();
      } catch {
        item.tasks = prev;
      }
    }
  }

  async handleRrContactAdd(e) {
    e.preventDefault();
    const item = this.rankRent.find((x) => x.id === this.editingRrId);
    if (!item) return;
    const name = this.dom.rrContactName.value.trim();
    const phone = this.dom.rrContactPhone.value.trim();
    if (!name && !phone) return;
    const prev = [...(item.contacts || [])];
    item.contacts = [
      ...prev,
      {
        id: `c-${Date.now().toString(36)}`,
        name: name || phone,
        phone,
        role: this.dom.rrContactRole.value || "lead",
        note: this.dom.rrContactNote.value.trim(),
      },
    ];
    this.dom.rrContactName.value = "";
    this.dom.rrContactPhone.value = "";
    this.dom.rrContactNote.value = "";
    try {
      await this.persistState();
      this.renderRankRent();
      this.renderRrDrawer();
      this.showToast("Contacto agregado");
    } catch {
      item.contacts = prev;
    }
  }

  async handleRrContactClick(e) {
    const item = this.rankRent.find((x) => x.id === this.editingRrId);
    if (!item) return;
    const del = e.target.closest("[data-rr-contact-del]");
    if (!del) return;
    const prev = [...(item.contacts || [])];
    item.contacts = prev.filter((c) => c.id !== del.dataset.rrContactDel);
    try {
      await this.persistState();
      this.renderRankRent();
      this.renderRrDrawer();
    } catch {
      item.contacts = prev;
    }
  }

  async handleRrFormSubmit(e) {
    e.preventDefault();
    const existing = this.editingRrId ? this.rankRent.find((x) => x.id === this.editingRrId) : null;
    const rawUrl = this.dom.rrSiteUrl.value.trim();
    const normalizedUrl = rawUrl && !rawUrl.includes("://") ? `https://${rawUrl}` : rawUrl;
    const title = this.dom.rrTitle.value.trim() || GscModule.hostOf(normalizedUrl) || "Proyecto";
    const flowOk = Boolean(this.dom.rrFlowOk.checked);
    let lastReviewedAt = this.dom.rrLastReviewedAt.value;
    if (flowOk && !lastReviewedAt && (!existing || !existing.flowOk)) {
      lastReviewedAt = BillingModule.toISODate(new Date());
    }

    const payload = {
      id: existing?.id || `rr-${Date.now().toString(36)}`,
      code: existing?.code || RankRentModule.nextCode(this.rankRent),
      title,
      siteUrl: normalizedUrl,
      clientId: existing?.clientId || "",
      githubRepo: existing?.githubRepo || "",
      niche: this.dom.rrNiche.value.trim(),
      city: this.dom.rrCity.value.trim(),
      stage: this.dom.rrStage.value || "available",
      priority: Number(this.dom.rrPriority.value) || 2,
      monthlyCLP: Math.max(0, Number(this.dom.rrMonthlyCLP.value) || 0),
      billingDay: Math.max(0, Math.min(31, Number(this.dom.rrBillingDay.value) || 0)),
      gmbStatus: this.dom.rrGmbStatus.value || "none",
      reviewCycleDays: Math.max(7, Math.min(180, Number(this.dom.rrCycleDays.value) || 45)),
      lastReviewedAt,
      trialEndsAt: this.dom.rrTrialEndsAt.value || "",
      gmbUrl: this.dom.rrGmbUrl.value.trim(),
      flowOk,
      notes: this.dom.rrNotes.value.trim(),
      contacts: existing?.contacts || [],
      tasks: existing?.tasks || [],
      createdAt: existing?.createdAt || Date.now(),
    };

    const prevList = [...this.rankRent];
    if (existing) {
      this.rankRent = this.rankRent.map((x) => (x.id === existing.id ? payload : x));
    } else {
      this.rankRent = [payload, ...this.rankRent];
      this.editingRrId = payload.id;
    }

    try {
      await this.persistState();
      this.renderAll();
      this.warmRankRentGbp();
      if (existing) {
        this.closeRrDrawer();
        this.showToast("Activo actualizado");
      } else {
        this.renderRrDrawer();
        this.showToast("Activo creado · ya puedes agregar tareas o contactos");
      }
    } catch {
      this.rankRent = prevList;
    }
  }

  async deleteRrItem(id) {
    const item = this.rankRent.find((x) => x.id === id);
    if (!item || !window.confirm(`¿Eliminar "${item.title}" de Rank & Rent?`)) return;
    const prev = [...this.rankRent];
    this.rankRent = this.rankRent.filter((x) => x.id !== id);
    try {
      await this.persistState();
      this.closeRrDrawer();
      this.renderAll();
      this.showToast("Activo eliminado");
    } catch {
      this.rankRent = prev;
    }
  }

  static getInitials(name) {
    return String(name)
      .split(/\s+/)
      .slice(0, 2)
      .map((w) => w[0]?.toUpperCase() ?? "")
      .join("");
  }
}

/* ------------------------------------------------------------
   Bootstrap
   ------------------------------------------------------------ */
document.addEventListener("DOMContentLoaded", async () => {
  const boot = document.getElementById("bootScreen");
  const bootError = document.getElementById("bootError");

  try {
    SeoStore.load();
    const data = await Store.init();
    boot.hidden = true;
    await new AppController(data).init();
  } catch (err) {
    boot.hidden = true;
    bootError.hidden = false;
    bootError.querySelector("p").textContent =
      err.message || "No se pudo conectar con el servidor. Verifica PHP y los permisos de /data.";
  }
});
