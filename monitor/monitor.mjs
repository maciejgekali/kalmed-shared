#!/usr/bin/env node
// KAL-Med shop monitor: walks the purchase path as a guest (product -> add to cart -> mini-cart ->
// cart -> checkout page), never places an order, and reports a broken path to Telegram.
// Plain HTTP requests, no browser and no dependencies (Node.js 20+). See README.md.

import { existsSync, mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';

const DEFAULTS = {
  name: 'Sklep',
  userAgent: 'KalmedMonitor/1.0 (purchase-path self-check)',
  requestTimeoutSeconds: 30,
  retryDelaySeconds: 60,
  reminderMinutes: 30,
  timeZone: 'Europe/Warsaw',
  telegramApiBase: 'https://api.telegram.org',
  controlUrl: 'https://www.gstatic.com/generate_204',
  heartbeatFailWhenDown: true,
  cartMarkers: ['woocommerce-cart-form__cart-item', 'checkout-button'],
  checkoutMarkers: ['woocommerce-process-checkout-nonce', 'id="place_order"'],
};

// Exact phrases only: a loose match such as "krytyczn" also hits ordinary product descriptions.
const FATAL_RE = /There has been a critical error on this website|W witrynie wystąpił błąd krytyczny|class="wp-die-message"|<b>Fatal error<\/b>/i;
const REDIRECTS = new Set([301, 302, 303, 307, 308]);

export function loadConfig(file) {
  const cfg = { ...DEFAULTS, ...JSON.parse(readFileSync(file, 'utf8')) };
  if (!/^https?:\/\/[^/]+$/.test(cfg.baseUrl || '')) throw new Error('config: baseUrl must look like https://host (no trailing slash)');
  if (!Array.isArray(cfg.scenarios) || cfg.scenarios.length === 0) throw new Error('config: scenarios is empty');
  for (const sc of cfg.scenarios) {
    if (!sc.label || !Array.isArray(sc.productIds) || sc.productIds.length === 0 || !sc.cartPath || !sc.checkoutPath) {
      throw new Error('config: every scenario needs label, productIds, cartPath, checkoutPath');
    }
    sc.prefix = sc.prefix || '';
  }
  return cfg;
}

// One guest visit: its own cookie jar, redirects followed by hand so cookies set on the way are kept.
class Session {
  constructor(cfg, secretHeader) {
    this.cfg = cfg;
    this.secretHeader = secretHeader;
    this.origin = new URL(cfg.baseUrl).origin;
    this.cookies = new Map();
  }

  store(setCookies) {
    for (const line of setCookies) {
      const [pair, ...attrs] = line.split(';');
      const eq = pair.indexOf('=');
      if (eq < 1) continue;
      const name = pair.slice(0, eq).trim();
      const value = pair.slice(eq + 1).trim();
      const expired = attrs.some((a) => {
        const [k, v = ''] = a.trim().split('=');
        if (/^max-age$/i.test(k)) return Number(v) <= 0;
        if (/^expires$/i.test(k)) return Date.parse(v) < Date.now();
        return false;
      });
      if (expired || value === '' || value === 'deleted') this.cookies.delete(name);
      else this.cookies.set(name, value);
    }
  }

  async request(method, url, body) {
    let current = url;
    let m = method;
    let b = body;
    for (let hop = 0; hop <= 5; hop++) {
      const headers = {
        'user-agent': this.cfg.userAgent,
        accept: 'text/html,application/json;q=0.9,*/*;q=0.8',
      };
      if (this.cookies.size) headers.cookie = [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ');
      if (this.secretHeader) headers['x-kalmed-monitor'] = this.secretHeader;
      if (b !== undefined) headers['content-type'] = 'application/x-www-form-urlencoded';
      const res = await fetch(current, {
        method: m,
        headers,
        body: b,
        redirect: 'manual',
        signal: AbortSignal.timeout(this.cfg.requestTimeoutSeconds * 1000),
      });
      this.store(res.headers.getSetCookie());
      const location = res.headers.get('location');
      if (REDIRECTS.has(res.status) && location) {
        const next = new URL(location, current);
        await res.arrayBuffer().catch(() => {});
        if (next.origin !== this.origin) return { status: res.status, url: current, text: '', headers: res.headers, offsite: next.origin };
        if (res.status !== 307 && res.status !== 308) { m = 'GET'; b = undefined; }
        current = next.href;
        continue;
      }
      return { status: res.status, url: current, text: await res.text(), headers: res.headers };
    }
    throw new Error('za dużo przekierowań');
  }
}

// null when the response is a normal page; otherwise what is wrong and whose problem it is:
// 'shop' = the shop is broken, 'blocked' = a firewall stopped the monitor, so it sees nothing.
function diagnose(res) {
  const h = res.headers;
  if (h.get('cf-mitigated') || h.get('sg-captcha') || /<title>Just a moment/i.test(res.text) || /\.well-known\/sgcaptcha/i.test(res.text)) {
    return { kind: 'blocked', reason: `zapora (Cloudflare albo SiteGround) pokazała monitorowi test „czy jesteś człowiekiem” (HTTP ${res.status})` };
  }
  if (res.status === 429) return { kind: 'blocked', reason: 'serwer odrzucił monitor: za dużo zapytań (HTTP 429)' };
  if (FATAL_RE.test(res.text)) return { kind: 'shop', reason: `strona błędu krytycznego WordPressa (HTTP ${res.status})` };
  if (res.status >= 500) return { kind: 'shop', reason: `błąd serwera (HTTP ${res.status})` };
  if (res.offsite) return { kind: 'shop', reason: `przekierowanie poza sklep (${res.offsite})` };
  return null;
}

function describeNetworkError(err, cfg) {
  if (err?.name === 'TimeoutError' || err?.name === 'AbortError') return `brak odpowiedzi w ${cfg.requestTimeoutSeconds} s`;
  const code = err?.cause?.code || err?.code;
  return `błąd połączenia${code ? ` (${code})` : ''}`;
}

async function runScenario(cfg, sc, secretHeader) {
  const started = Date.now();
  const s = new Session(cfg, secretHeader);
  const base = cfg.baseUrl + sc.prefix;
  let step = 'strona produktu';
  const fail = (d) => ({ label: sc.label, ok: false, step, kind: d.kind, reason: d.reason, ms: Date.now() - started });
  try {
    // 1. Product page and the "add to cart" form post. Several candidate products, so that one
    //    product going out of stock or being removed does not look like an outage.
    let added = false;
    let soft = 'brak produktów testowych w konfiguracji';
    for (const id of sc.productIds) {
      step = 'strona produktu';
      const page = await s.request('GET', `${base}/?p=${id}`);
      let d = diagnose(page);
      if (d) return fail(d);
      if (page.status !== 200) { soft = `produkt ${id}: strona zwraca HTTP ${page.status}`; continue; }
      step = 'dodanie do koszyka';
      const add = await s.request('POST', page.url, `add-to-cart=${id}&quantity=1`);
      d = diagnose(add);
      if (d) return fail(d);
      if (add.status === 200 && s.cookies.has('woocommerce_items_in_cart')) { added = true; break; }
      soft = `produkt ${id}: sklep nie dodał go do koszyka (HTTP ${add.status}; możliwy brak na stanie)`;
    }
    if (!added) { step = 'dodanie do koszyka'; return fail({ kind: 'shop', reason: `żaden produkt testowy nie trafił do koszyka; ostatni – ${soft}` }); }

    // 2. Mini-cart: the same background request the shop's own script sends after every page load.
    step = 'mini-koszyk';
    const frag = await s.request('POST', `${base}/?wc-ajax=get_refreshed_fragments`, '');
    let d = diagnose(frag);
    if (d) return fail(d);
    let fragments = null;
    try { fragments = JSON.parse(frag.text).fragments; } catch { /* handled below */ }
    if (frag.status !== 200 || !fragments) return fail({ kind: 'shop', reason: `odpowiedź nie jest poprawnym mini-koszykiem (HTTP ${frag.status})` });
    if (!JSON.stringify(fragments).includes('mini_cart_item')) return fail({ kind: 'shop', reason: 'mini-koszyk jest pusty, choć produkt został dodany' });

    // 3. Cart page.
    step = 'koszyk';
    const cart = await s.request('GET', cfg.baseUrl + sc.cartPath);
    d = diagnose(cart);
    if (d) return fail(d);
    const cartMissing = cfg.cartMarkers.filter((m) => !cart.text.includes(m));
    if (cart.status !== 200 || cartMissing.length) return fail({ kind: 'shop', reason: `strona koszyka niekompletna (HTTP ${cart.status}${cartMissing.length ? `, brak: ${cartMissing.join(', ')}` : ''})` });

    // 4. Checkout page: only opened, nothing is submitted.
    step = 'strona zamówienia';
    const checkout = await s.request('GET', cfg.baseUrl + sc.checkoutPath);
    d = diagnose(checkout);
    if (d) return fail(d);
    const checkoutMissing = cfg.checkoutMarkers.filter((m) => !checkout.text.includes(m));
    if (checkout.status !== 200 || checkoutMissing.length) return fail({ kind: 'shop', reason: `strona zamówienia niekompletna (HTTP ${checkout.status}${checkoutMissing.length ? `, brak: ${checkoutMissing.join(', ')}` : ''})` });

    return { label: sc.label, ok: true, ms: Date.now() - started };
  } catch (err) {
    return fail({ kind: 'network', reason: describeNetworkError(err, cfg) });
  }
}

async function runAll(cfg, scenarios, secretHeader) {
  const results = [];
  for (const sc of scenarios) results.push(await runScenario(cfg, sc, secretHeader));
  return results;
}

async function hasInternet(cfg) {
  if (!cfg.controlUrl) return true;
  try {
    const res = await fetch(cfg.controlUrl, { signal: AbortSignal.timeout(10000) });
    await res.arrayBuffer().catch(() => {});
    return res.status < 500;
  } catch {
    return false;
  }
}

function readState(file) {
  try { return JSON.parse(readFileSync(file, 'utf8')); } catch { return { down: false }; }
}

function writeState(file, state) {
  mkdirSync(dirname(file), { recursive: true });
  writeFileSync(`${file}.tmp`, JSON.stringify(state, null, 2));
  renameSync(`${file}.tmp`, file);
}

function clock(cfg, ms) {
  return new Intl.DateTimeFormat('pl-PL', { timeZone: cfg.timeZone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }).format(new Date(ms));
}

function minutes(ms) {
  const m = Math.max(1, Math.round(ms / 60000));
  return m < 120 ? `${m} min` : `${Math.floor(m / 60)} godz. ${m % 60} min`;
}

function lines(results) {
  return results.map((r) => (r.ok ? `${r.label}: działa` : `${r.label}: krok „${r.step}” – ${r.reason}`)).join('\n');
}

async function sendTelegram(cfg, env, text) {
  const token = env.KALMED_MONITOR_TELEGRAM_TOKEN;
  const chat = env.KALMED_MONITOR_TELEGRAM_CHAT_ID;
  if (!token || !chat) return { sent: false, why: 'brak tokenu albo identyfikatora rozmowy Telegram' };
  try {
    const res = await fetch(`${cfg.telegramApiBase}/bot${token}/sendMessage`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ chat_id: chat, text, disable_web_page_preview: true }),
      signal: AbortSignal.timeout(20000),
    });
    await res.arrayBuffer().catch(() => {});
    // The token is part of the address, so only the status is ever reported.
    return res.ok ? { sent: true } : { sent: false, why: `Telegram odpowiedział HTTP ${res.status}` };
  } catch (err) {
    return { sent: false, why: `Telegram niedostępny (${err?.name || 'błąd'})` };
  }
}

async function ping(env, failed, body) {
  const url = env.KALMED_MONITOR_HEARTBEAT_URL;
  if (!url) return 'nieustawiony';
  try {
    const res = await fetch(failed ? `${url.replace(/\/$/, '')}/fail` : url, { method: 'POST', body, signal: AbortSignal.timeout(15000) });
    await res.arrayBuffer().catch(() => {});
    return res.ok ? (failed ? 'wysłany (stan: awaria)' : 'wysłany') : `odrzucony (HTTP ${res.status})`;
  } catch {
    return 'nie wysłany (brak połączenia)';
  }
}

// One full pass. Returns the exit code: 0 = shop works, 1 = confirmed failure and the owner was told,
// 2 = the monitor could not do its job (no internet, or the alert could not be delivered).
export async function runMonitor({ cfg, env = {}, stateFile, dryRun = false, log = console.log }) {
  const now = () => Date.now();
  const stamp = () => new Date().toISOString().replace(/\.\d+Z$/, 'Z');
  const secretHeader = env.KALMED_MONITOR_HEADER_SECRET || '';

  let results = await runAll(cfg, cfg.scenarios, secretHeader);
  let failed = results.filter((r) => !r.ok);
  if (failed.length) {
    log(`${stamp()} pierwsza próba nieudana: ${lines(failed).replace(/\n/g, ' | ')}; powtórka za ${cfg.retryDelaySeconds} s`);
    await sleep(cfg.retryDelaySeconds * 1000);
    const again = await runAll(cfg, cfg.scenarios.filter((sc) => failed.some((f) => f.label === sc.label)), secretHeader);
    results = results.map((r) => again.find((a) => a.label === r.label) || r);
    failed = results.filter((r) => !r.ok);
  }

  if (failed.length && failed.every((f) => f.kind === 'network') && !(await hasInternet(cfg))) {
    // The machine itself is offline: say nothing about the shop and send no heartbeat,
    // so that the dead-man's switch raises the alarm.
    log(`${stamp()} MONITOR BEZ INTERNETU: ${lines(failed).replace(/\n/g, ' | ')}; sygnał życia wstrzymany`);
    return 2;
  }

  const state = readState(stateFile);
  const before = { ...state };
  let message = null;
  if (failed.length) {
    const blockedOnly = failed.every((f) => f.kind === 'blocked');
    if (!state.down) {
      state.down = true;
      state.since = now();
      message = `${blockedOnly ? '🟠' : '🔴'} ${cfg.name}: ${blockedOnly ? 'monitor został zablokowany i nie widzi sklepu' : 'ścieżka zakupu nie działa'}\n${lines(results)}\nSprawdzone dwa razy w odstępie ${cfg.retryDelaySeconds} s. Godzina: ${clock(cfg, now())}.`;
    } else if (now() - (state.lastAlertAt || 0) >= cfg.reminderMinutes * 60000) {
      message = `${blockedOnly ? '🟠' : '🔴'} ${cfg.name}: nadal ${blockedOnly ? 'zablokowany monitor' : 'awaria ścieżki zakupu'}, od ${clock(cfg, state.since)} (${minutes(now() - state.since)})\n${lines(results)}`;
    }
  } else if (state.down) {
    message = `🟢 ${cfg.name}: ścieżka zakupu znów działa. Przerwa trwała ok. ${minutes(now() - state.since)} (od ${clock(cfg, state.since)}).`;
    state.down = false;
    delete state.since;
    delete state.lastAlertAt;
  }

  let delivery = { sent: true };
  if (message) {
    if (dryRun) log(`${stamp()} WIADOMOŚĆ (tryb próbny, nie wysłano):\n${message}`);
    else delivery = await sendTelegram(cfg, env, message);
    if (delivery.sent && state.down) state.lastAlertAt = now();
  }
  // An undelivered message is sent again on the next pass: a lost alarm goes out as a reminder
  // (lastAlertAt stays empty), a lost "works again" message because the old state is kept.
  writeState(stateFile, delivery.sent || state.down ? state : before);

  const summary = results.map((r) => (r.ok ? `${r.label} OK ${(r.ms / 1000).toFixed(1)} s` : `${r.label} BŁĄD [${r.step}] ${r.reason}`)).join(' | ');
  const beat = dryRun ? 'pominięty (tryb próbny)' : await ping(env, !delivery.sent || (failed.length > 0 && cfg.heartbeatFailWhenDown), summary);
  log(`${stamp()} ${failed.length ? 'AWARIA' : 'OK'}: ${summary}${message && !dryRun ? ` | Telegram: ${delivery.sent ? 'wysłano' : `NIE WYSŁANO – ${delivery.why}`}` : ''} | sygnał życia: ${beat}`);
  if (!delivery.sent) return 2;
  return failed.length ? 1 : 0;
}

function parseArgs(argv) {
  const out = { dryRun: false };
  for (let i = 0; i < argv.length; i++) {
    if (argv[i] === '--dry-run') out.dryRun = true;
    else if (argv[i] === '--config') out.config = argv[++i];
    else if (argv[i] === '--state') out.state = argv[++i];
    else throw new Error(`nieznany argument: ${argv[i]}`);
  }
  if (!out.config) throw new Error('użycie: node monitor.mjs --config <plik.json> [--state <plik.json>] [--dry-run]');
  return out;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  try {
    const args = parseArgs(process.argv.slice(2));
    const cfg = loadConfig(args.config);
    const stateFile = resolve(args.state || `${dirname(resolve(args.config))}/var/state.json`);
    if (!existsSync(dirname(stateFile))) mkdirSync(dirname(stateFile), { recursive: true });
    process.exitCode = await runMonitor({ cfg, env: process.env, stateFile, dryRun: args.dryRun });
  } catch (err) {
    console.error(`monitor: ${err.message}`);
    process.exitCode = 2;
  }
}
