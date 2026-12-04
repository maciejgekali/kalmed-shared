#!/usr/bin/env node
// KAL-Med site monitor: walks each configured site in a real browser (headless Chromium driven by
// Playwright) the way an anonymous visitor would, and reports a broken path to Telegram.
// One pass visits the sites one after another and exits. See README.md.

import { existsSync, mkdirSync, readdirSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { describeNavigationError, diagnose, shortUrl, StepFailure } from './lib/common.mjs';
import { inspectStyle, mergeStyle, validateStyle } from './lib/style.mjs';
import * as pages from './scenarios/pages.mjs';
import * as purchase from './scenarios/woocommerce-purchase.mjs';

// A new kind of check = a new module here. A new site = a new file in <config-dir>/sites/.
const SCENARIOS = { 'woocommerce-purchase': purchase, pages };

const DEFAULT_SETTINGS = {
  stepTimeoutSeconds: 45,
  retryDelaySeconds: 60,
  reminderMinutes: 30,
  timeZone: 'Europe/Warsaw',
  telegramApiBase: 'https://api.telegram.org',
  controlUrl: 'https://www.gstatic.com/generate_204',
  heartbeatFailWhenDown: true,
  keepFailureScreenshots: 20,
  userAgentSuffix: 'KalmedMonitor/2.0',
};

// Used instead of the scenario's own wording when the only thing wrong is how the pages look.
const LOOK_WORDING = {
  down: 'strona wyświetla się bez stylu albo ze zepsutym stylem',
  still: 'zepsuty wygląd strony',
  up: 'strona znów wygląda poprawnie',
};

export function normalizeSite(id, raw) {
  const site = { allowHosts: [], ...raw, id };
  site.name = site.name || id;
  if (!/^https?:\/\/[^/]+$/.test(site.baseUrl || '')) throw new Error(`site ${id}: baseUrl must look like https://host (no trailing slash)`);
  const mod = SCENARIOS[site.type];
  if (!mod) throw new Error(`site ${id}: unknown type "${site.type}" (known: ${Object.keys(SCENARIOS).join(', ')})`);
  validateStyle(site.style, `site ${id}`);
  if (!Array.isArray(site.scenarios) || site.scenarios.length === 0) throw new Error(`site ${id}: scenarios is empty`);
  for (const sc of site.scenarios) {
    if (!sc.label) throw new Error(`site ${id}: every scenario needs a label`);
    try { mod.validate(sc); } catch (err) { throw new Error(`site ${id}, ${sc.label}: ${err.message}`); }
  }
  return site;
}

// <dir>/settings.json (optional) and <dir>/sites/*.json, one file per monitored site.
export function loadConfigDir(dir) {
  const settingsFile = join(dir, 'settings.json');
  const settings = { ...DEFAULT_SETTINGS, ...(existsSync(settingsFile) ? JSON.parse(readFileSync(settingsFile, 'utf8')) : {}) };
  const sitesDir = join(dir, 'sites');
  const files = existsSync(sitesDir) ? readdirSync(sitesDir).filter((f) => f.endsWith('.json')).sort() : [];
  if (files.length === 0) throw new Error(`no site files in ${sitesDir}`);
  const sites = files.map((f) => normalizeSite(f.replace(/\.json$/, ''), JSON.parse(readFileSync(join(sitesDir, f), 'utf8'))));
  return { settings, sites };
}

async function defaultLaunch({ headed = false } = {}) {
  const { chromium } = await import('playwright');
  return chromium.launch({ headless: !headed });
}

function pruneScreenshots(dir, keep) {
  try {
    const files = readdirSync(dir).filter((f) => f.endsWith('.png')).sort();
    for (const f of files.slice(0, Math.max(0, files.length - keep))) rmSync(join(dir, f), { force: true });
  } catch { /* the folder may not exist yet */ }
}

// One visit of one scenario: a fresh browser context (own cookies), closed afterwards.
async function runScenario({ browser, userAgent, settings, site, sc, secretHeader, artifactsDir }) {
  const started = Date.now();
  const mod = SCENARIOS[site.type];
  const stepTimeoutMs = settings.stepTimeoutSeconds * 1000;
  const siteHost = new URL(site.baseUrl).host;
  const allowed = new Set([siteHost, ...site.allowHosts]);
  let step = 'start przeglądarki';
  let context = null;
  let page = null;
  const background = [];
  const pageErrors = [];
  const styleFailures = [];
  const foreignStyleHosts = new Set();
  let fewestRules = null;
  const noteStyleFailure = (url, what) => { if (!styleFailures.some((f) => f.url === url)) styleFailures.push({ url, ...what }); };

  try {
    context = await browser.newContext({
      userAgent,
      locale: sc.locale,
      viewport: { width: 1366, height: 900 },
      serviceWorkers: 'block',
    });
    context.setDefaultTimeout(stepTimeoutMs);
    context.setDefaultNavigationTimeout(stepTimeoutMs);
    // Only the monitored site itself is loaded: no analytics, ads, fonts or embeds from other hosts.
    // That keeps the monitor out of the site's statistics and third-party scripts off the machine.
    await context.route('**/*', (route) => {
      const req = route.request();
      let u;
      try { u = new URL(req.url()); } catch { return route.abort(); }
      if (u.protocol === 'data:' || u.protocol === 'blob:') return route.continue();
      if (!allowed.has(u.host)) return route.abort('blockedbyclient');
      if (secretHeader && u.host === siteHost) return route.continue({ headers: { ...req.headers(), 'x-kalmed-monitor': secretHeader } });
      return route.continue();
    });
    page = await context.newPage();
    page.on('pageerror', (err) => pageErrors.push(String(err?.message || err).slice(0, 200)));
    page.on('response', (r) => {
      try {
        const host = new URL(r.url()).host;
        const type = r.request().resourceType();
        // A stylesheet of the site that the server refused: the page is shown without (part of) its styling.
        if (type === 'stylesheet' && r.status() >= 400 && allowed.has(host)) noteStyleFailure(r.url(), { status: r.status() });
        if (r.status() < 500 || host !== siteHost) return;
        if (['document', 'xhr', 'fetch'].includes(type)) background.push({ url: r.url(), status: r.status() });
      } catch { /* a response of a closed page */ }
    });
    page.on('requestfailed', (req) => {
      try {
        if (req.resourceType() !== 'stylesheet' || !allowed.has(new URL(req.url()).host)) return;
        const error = /ERR_[A-Z0-9_]+/.exec(req.failure()?.errorText || '')?.[0] || '';
        // ERR_ABORTED: the browser left the page before the file arrived. Not a failure of the site.
        if (error !== 'ERR_ABORTED' && error !== 'ERR_BLOCKED_BY_CLIENT') noteStyleFailure(req.url(), { error });
      } catch { /* a request of a closed page */ }
    });

    const h = {
      stepTimeoutMs,
      step(name) { step = name; },
      // Opens a page and refuses anything that is not a normal page of this site, or a page of the
      // site that is shown without its styling. `style`: extra style rules for this one page.
      async open(url, { style } = {}) {
        let res;
        try { res = await page.goto(url, { waitUntil: 'domcontentloaded' }); }
        catch (err) { throw new StepFailure('network', describeNavigationError(err, settings.stepTimeoutSeconds)); }
        if (!res) throw new StepFailure('network', 'przeglądarka nie dostała odpowiedzi');
        await page.waitForLoadState('load', { timeout: Math.min(stepTimeoutMs, 15000) }).catch(() => {});
        const text = await page.content().catch(() => '');
        const d = diagnose({ status: res.status(), headers: res.headers(), text });
        if (d) throw new StepFailure(d.kind, d.reason);
        const landed = new URL(page.url()).host;
        if (landed !== siteHost) throw new StepFailure('site', `przekierowanie poza stronę (${landed})`);
        const look = await inspectStyle({
          page, hosts: [...allowed], style: mergeStyle(site.style, style), failures: styleFailures, waitMs: Math.min(stepTimeoutMs, 10000),
        });
        for (const host of look.foreign) foreignStyleHosts.add(host);
        if (look.rules !== null) fewestRules = fewestRules === null ? look.rules : Math.min(fewestRules, look.rules);
        if (look.problem) throw new StepFailure('look', look.problem);
        return res;
      },
      // A background request with the browser's cookies, as the site's own scripts send it.
      async post(url) {
        try {
          const r = await context.request.post(url, {
            headers: secretHeader ? { 'x-kalmed-monitor': secretHeader } : {},
            timeout: stepTimeoutMs,
            failOnStatusCode: false,
          });
          return { status: r.status(), headers: r.headers(), text: await r.text() };
        } catch (err) {
          throw new StepFailure('network', describeNavigationError(err, settings.stepTimeoutSeconds));
        }
      },
      async missing(selectors) {
        const out = [];
        for (const sel of selectors) {
          const found = await page.locator(sel).first().waitFor({ state: 'attached', timeout: Math.min(stepTimeoutMs, 10000) }).then(() => true, () => false);
          if (!found) out.push(sel);
        }
        return out;
      },
      async until(fn, ms) {
        const end = Date.now() + ms;
        while (Date.now() < end) {
          if (await fn()) return true;
          await sleep(250);
        }
        return false;
      },
      hasBackgroundProblem: () => background.length > 0,
      // A server error on any page or background request of the site during this visit.
      checkBackground() {
        if (background.length) throw new StepFailure('site', `zapytanie ${shortUrl(background[0].url)} zwróciło błąd serwera (HTTP ${background[0].status})`);
      },
    };

    await mod.run({ page, context, site, sc, settings, h });
    return { label: sc.label, ok: true, ms: Date.now() - started, pageErrors, foreignStyleHosts: [...foreignStyleHosts], fewestRules };
  } catch (err) {
    const failure = err instanceof StepFailure
      ? err
      : new StepFailure('site', err?.name === 'TimeoutError' ? `przeglądarka nie dokończyła kroku w ${settings.stepTimeoutSeconds} s` : `błąd przeglądarki: ${String(err?.message || err).split('\n')[0].slice(0, 160)}`);
    let screenshot = null;
    if (page && artifactsDir && failure.kind !== 'network') {
      mkdirSync(artifactsDir, { recursive: true });
      const file = join(artifactsDir, `${new Date().toISOString().replace(/[:.]/g, '-')}_${site.id}_${sc.label}.png`);
      screenshot = await page.screenshot({ path: file, timeout: 10000 }).then(() => file, () => null);
      pruneScreenshots(artifactsDir, settings.keepFailureScreenshots);
    }
    return { label: sc.label, ok: false, step, kind: failure.kind, reason: failure.reason, ms: Date.now() - started, pageErrors, screenshot, foreignStyleHosts: [...foreignStyleHosts] };
  } finally {
    if (context) await context.close().catch(() => {});
  }
}

// Runs the given [site, scenario] pairs in one browser, one after another.
async function runBatch({ launch, settings, pairs, secretHeader, artifactsDir, headed }) {
  const browser = await launch({ headed });
  try {
    const probe = await browser.newContext();
    const ua = await (await probe.newPage()).evaluate(() => navigator.userAgent);
    await probe.close();
    const userAgent = `${ua} ${settings.userAgentSuffix}`.trim();
    const out = [];
    for (const [site, sc] of pairs) {
      out.push({ siteId: site.id, ...(await runScenario({ browser, userAgent, settings, site, sc, secretHeader, artifactsDir })) });
    }
    return out;
  } finally {
    await browser.close().catch(() => {});
  }
}

async function hasInternet(settings) {
  if (!settings.controlUrl) return true;
  try {
    const res = await fetch(settings.controlUrl, { signal: AbortSignal.timeout(10000) });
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

function clock(settings, ms) {
  return new Intl.DateTimeFormat('pl-PL', { timeZone: settings.timeZone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }).format(new Date(ms));
}

function minutes(ms) {
  const m = Math.max(1, Math.round(ms / 60000));
  return m < 120 ? `${m} min` : `${Math.floor(m / 60)} godz. ${m % 60} min`;
}

function lines(results) {
  return results.map((r) => (r.ok ? `${r.label}: działa` : `${r.label}: krok „${r.step}” – ${r.reason}`)).join('\n');
}

async function sendTelegram(settings, env, text) {
  const token = env.KALMED_MONITOR_TELEGRAM_TOKEN;
  const chat = env.KALMED_MONITOR_TELEGRAM_CHAT_ID;
  if (!token || !chat) return { sent: false, why: 'brak tokenu albo identyfikatora rozmowy Telegram' };
  try {
    const res = await fetch(`${settings.telegramApiBase}/bot${token}/sendMessage`, {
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

// One full pass over all sites. Returns the exit code: 0 = every site works, 1 = a confirmed failure
// and the owner was told, 2 = the monitor could not do its job (no browser, no internet, or an alert
// could not be delivered).
export async function runMonitor({ settings: rawSettings = {}, sites, env = {}, stateDir, artifactsDir, dryRun = false, headed = false, log = console.log, launch = defaultLaunch }) {
  const settings = { ...DEFAULT_SETTINGS, ...rawSettings };
  const now = () => Date.now();
  const stamp = () => new Date().toISOString().replace(/\.\d+Z$/, 'Z');
  const secretHeader = env.KALMED_MONITOR_HEADER_SECRET || '';
  const flat = (rs) => rs.map((r) => `${sites.find((s) => s.id === r.siteId).name} ${r.label}: krok „${r.step}” – ${r.reason}`).join(' | ');
  const batch = (pairs) => runBatch({ launch, settings, pairs, secretHeader, artifactsDir, headed });

  let results;
  try {
    results = await batch(sites.flatMap((site) => site.scenarios.map((sc) => [site, sc])));
    let failed = results.filter((r) => !r.ok);
    if (failed.length) {
      log(`${stamp()} pierwsza próba nieudana: ${flat(failed)}; powtórka za ${settings.retryDelaySeconds} s`);
      await sleep(settings.retryDelaySeconds * 1000);
      const again = await batch(failed.map((f) => {
        const site = sites.find((s) => s.id === f.siteId);
        return [site, site.scenarios.find((sc) => sc.label === f.label)];
      }));
      results = results.map((r) => again.find((a) => a.siteId === r.siteId && a.label === r.label) || r);
    }
  } catch (err) {
    // The browser itself did not start or died: the monitor is blind. The heartbeat carries the news.
    const why = String(err?.message || err).split('\n')[0].slice(0, 200);
    const beat = dryRun ? 'pominięty (tryb próbny)' : await ping(env, true, `monitor nie uruchomił przeglądarki: ${why}`);
    log(`${stamp()} MONITOR NIE URUCHOMIŁ PRZEGLĄDARKI: ${why} | sygnał życia: ${beat}`);
    return 2;
  }

  const allFailed = results.filter((r) => !r.ok);
  if (allFailed.length && allFailed.every((f) => f.kind === 'network') && !(await hasInternet(settings))) {
    // The machine itself is offline: say nothing about the sites and send no heartbeat,
    // so that the dead-man's switch raises the alarm.
    log(`${stamp()} MONITOR BEZ INTERNETU: ${flat(allFailed)}; sygnał życia wstrzymany`);
    return 2;
  }

  let undelivered = false;
  const summaries = [];
  const reports = [];
  for (const site of sites) {
    const w = SCENARIOS[site.type].wording;
    const siteResults = results.filter((r) => r.siteId === site.id);
    const failed = siteResults.filter((r) => !r.ok);
    const stateFile = join(stateDir, `${site.id}.json`);
    const state = readState(stateFile);
    const before = { ...state };
    let message = null;
    if (failed.length) {
      const blockedOnly = failed.every((f) => f.kind === 'blocked');
      // Every failed visit got through its steps' pages but found them without proper styling.
      const lookOnly = failed.every((f) => f.kind === 'look');
      const down = blockedOnly ? 'monitor został zablokowany i nie widzi strony' : lookOnly ? LOOK_WORDING.down : w.down;
      const still = blockedOnly ? 'zablokowany monitor' : lookOnly ? LOOK_WORDING.still : w.still;
      state.lookOnly = lookOnly;
      if (!state.down) {
        state.down = true;
        state.since = now();
        message = `${blockedOnly ? '🟠' : '🔴'} ${site.name}: ${down}\n${lines(siteResults)}\nSprawdzone dwa razy w odstępie ${settings.retryDelaySeconds} s. Godzina: ${clock(settings, now())}.`;
      } else if (now() - (state.lastAlertAt || 0) >= settings.reminderMinutes * 60000) {
        message = `${blockedOnly ? '🟠' : '🔴'} ${site.name}: nadal ${still}, od ${clock(settings, state.since)} (${minutes(now() - state.since)})\n${lines(siteResults)}`;
      }
    } else if (state.down) {
      message = `🟢 ${site.name}: ${state.lookOnly ? LOOK_WORDING.up : w.up}. Przerwa trwała ok. ${minutes(now() - state.since)} (od ${clock(settings, state.since)}).`;
      state.down = false;
      delete state.since;
      delete state.lastAlertAt;
      delete state.lookOnly;
    }

    let delivery = { sent: true };
    if (message) {
      if (dryRun) log(`${stamp()} WIADOMOŚĆ (tryb próbny, nie wysłano):\n${message}`);
      else delivery = await sendTelegram(settings, env, message);
      if (delivery.sent && state.down) state.lastAlertAt = now();
    }
    // An undelivered message is sent again on the next pass: a lost alarm goes out as a reminder
    // (lastAlertAt stays empty), a lost "works again" message because the old state is kept.
    writeState(stateFile, delivery.sent || state.down ? state : before);
    if (!delivery.sent) undelivered = true;

    const summary = `${site.name}: ${siteResults.map((r) => (r.ok ? `${r.label} OK ${(r.ms / 1000).toFixed(1)} s${r.fewestRules === null ? '' : `, najmniej reguł CSS na stronie: ${r.fewestRules}`}` : `${r.label} BŁĄD [${r.step}] ${r.reason}`)).join(' | ')}`;
    summaries.push(summary);
    const scriptErrors = siteResults.reduce((n, r) => n + (r.pageErrors?.length || 0), 0);
    const shots = failed.map((f) => f.screenshot).filter(Boolean);
    // Stylesheets the pages take from hosts outside allowHosts are blocked, so nobody checks them.
    const foreign = [...new Set(siteResults.flatMap((r) => r.foreignStyleHosts || []))];
    reports.push(`${summary}${scriptErrors ? ` | błędy skryptów na stronach: ${scriptErrors}` : ''}${foreign.length ? ` | arkusze stylów z innych adresów, niesprawdzane: ${foreign.join(', ')}` : ''}${shots.length ? ` | zrzut ekranu: ${shots.join(', ')}` : ''}${message && !dryRun ? ` | Telegram: ${delivery.sent ? 'wysłano' : `NIE WYSŁANO – ${delivery.why}`}` : ''}`);
  }

  const anyFailed = allFailed.length > 0;
  const beat = dryRun ? 'pominięty (tryb próbny)' : await ping(env, undelivered || (anyFailed && settings.heartbeatFailWhenDown), summaries.join('\n'));
  log(`${stamp()} ${anyFailed ? 'AWARIA' : 'OK'}: ${reports.join(' || ')} | sygnał życia: ${beat}`);
  if (undelivered) return 2;
  return anyFailed ? 1 : 0;
}

function parseArgs(argv) {
  const out = { dryRun: false, headed: false };
  for (let i = 0; i < argv.length; i++) {
    if (argv[i] === '--dry-run') out.dryRun = true;
    else if (argv[i] === '--headed') out.headed = true;
    else if (argv[i] === '--config-dir') out.configDir = argv[++i];
    else if (argv[i] === '--state-dir') out.stateDir = argv[++i];
    else if (argv[i] === '--only') out.only = argv[++i];
    else throw new Error(`nieznany argument: ${argv[i]}`);
  }
  if (!out.configDir) throw new Error('użycie: node monitor.mjs --config-dir <katalog> [--only <strona>] [--state-dir <katalog>] [--dry-run] [--headed]');
  return out;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  try {
    const args = parseArgs(process.argv.slice(2));
    const configDir = resolve(args.configDir);
    const { settings, sites } = loadConfigDir(configDir);
    const chosen = args.only ? sites.filter((s) => s.id === args.only) : sites;
    if (chosen.length === 0) throw new Error(`nie ma strony „${args.only}” w ${join(configDir, 'sites')}`);
    const stateDir = resolve(args.stateDir || join(configDir, 'var'));
    process.exitCode = await runMonitor({
      settings, sites: chosen, env: process.env, stateDir, artifactsDir: join(stateDir, 'failures'), dryRun: args.dryRun, headed: args.headed,
    });
  } catch (err) {
    console.error(`monitor: ${err.message}`);
    process.exitCode = 2;
  }
}
