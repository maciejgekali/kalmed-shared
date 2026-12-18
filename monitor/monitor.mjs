#!/usr/bin/env node
// KAL-Med site monitor: walks each configured site in a real browser (headless Chromium driven by
// Playwright) the way an anonymous visitor would, and reports a broken path to Telegram.
// One pass visits the sites one after another and exits. See README.md.

import { existsSync, mkdirSync, readdirSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { describeNavigationError, diagnose, shortUrl, StepFailure } from './lib/common.mjs';
import { judgeMail, mailReportLine, NO_MAIL_STATS, readMailStatus, validateMail } from './lib/mail.mjs';
import { judgeNewsletter, newsletterReportLine, NO_NEWSLETTER_STATS, readNewsletterStatus, validateNewsletter } from './lib/newsletter.mjs';
import { inspectStyle, mergeStyle, validateStyle } from './lib/style.mjs';
import { compareVersions, generatorVersion, judgeWordpress, readLatest, validateWordpress, wordpressReportLine } from './lib/wordpress.mjs';
import * as booking from './scenarios/online-booking.mjs';
import * as pages from './scenarios/pages.mjs';
import * as purchase from './scenarios/woocommerce-purchase.mjs';

// A new kind of check = a new module here. A new site = a new file in <config-dir>/sites/.
const SCENARIOS = { 'woocommerce-purchase': purchase, pages, 'online-booking': booking };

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
  // Chromium's own sandbox. Playwright starts the browser without it by default; here it is on,
  // and a browser that cannot start with it is reported instead of being started without it.
  chromiumSandbox: true,
  // The longest the browser work of one pass may take, retry included (null = no limit). Where a
  // timer kills a pass after a fixed time, set this lower than that time by the seconds the alarm
  // and the heartbeat need, so that a slow site ends in a report and not in a killed program.
  passBudgetSeconds: null,
  // Morning report: { "time": "09:00", "timeZone": "Europe/London" } sends one Telegram message a
  // day, from the first pass at or after that time, saying for every site whether anything went
  // wrong since the previous report. null = no report. No extra pass is run for it.
  dailyReport: null,
  // Reading the mail status address of a site that has a "mail" block (lib/mail.mjs): the longest
  // wait for one answer and the pause before the second try. Two tries fit in 23 seconds and run
  // beside the browser work, not after it. The same waits serve the status address of a site that
  // has a "newsletter" block (lib/newsletter.mjs).
  mailRead: { timeoutMs: 10000, retryDelayMs: 3000 },
  // The newest WordPress version, for sites that have a "wordpress" block (lib/wordpress.mjs):
  // overrides of WORDPRESS_DEFAULTS there, e.g. { "checkMinutes": 60 }.
  wordpress: {},
};

// A check is not started with less than this left of the pass budget.
const MIN_CHECK_MS = 5000;
const OUT_OF_TIME = 'zabrakło czasu w tym przejściu';

// Used instead of the scenario's own wording when the only thing wrong is how the pages look.
const LOOK_WORDING = {
  down: 'strona wyświetla się bez stylu albo ze zepsutym stylem',
  still: 'zepsuty wygląd strony',
  up: 'strona znów wygląda poprawnie',
};

export function normalizeSite(id, raw) {
  const site = { allowHosts: [], ...raw, id };
  site.name = site.name || id;
  if (id.startsWith('_')) throw new Error(`site ${id}: a site file may not start with "_" (kept for the monitor's own state)`);
  if (!/^https?:\/\/[^/]+$/.test(site.baseUrl || '')) throw new Error(`site ${id}: baseUrl must look like https://host (no trailing slash)`);
  const mod = SCENARIOS[site.type];
  if (!mod) throw new Error(`site ${id}: unknown type "${site.type}" (known: ${Object.keys(SCENARIOS).join(', ')})`);
  validateStyle(site.style, `site ${id}`);
  validateMail(site.mail, `site ${id}`);
  validateNewsletter(site.newsletter, `site ${id}`);
  validateWordpress(site.wordpress, `site ${id}`);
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

async function defaultLaunch({ headed = false, sandbox = true } = {}) {
  const { chromium } = await import('playwright');
  return chromium.launch({ headless: !headed, chromiumSandbox: sandbox });
}

function pruneScreenshots(dir, keep) {
  try {
    const files = readdirSync(dir).filter((f) => f.endsWith('.png')).sort();
    for (const f of files.slice(0, Math.max(0, files.length - keep))) rmSync(join(dir, f), { force: true });
  } catch { /* the folder may not exist yet */ }
}

// One visit of one scenario: a fresh browser context (own cookies), closed afterwards.
// `deadline`: the moment the pass budget ends (null = none). A visit that cannot start or finish
// before it comes back with kind 'budget': not checked, which says nothing about the site.
async function runScenario({ browser, userAgent, settings, site, sc, secretHeader, artifactsDir, deadline = null }) {
  const started = Date.now();
  if (deadline !== null && deadline - started < MIN_CHECK_MS) {
    return { label: sc.label, ok: false, step: 'start', kind: 'budget', reason: OUT_OF_TIME, ms: 0, pageErrors: [], foreignStyleHosts: [] };
  }
  const mod = SCENARIOS[site.type];
  const stepTimeoutMs = settings.stepTimeoutSeconds * 1000;
  const siteHost = new URL(site.baseUrl).host;
  const allowed = new Set([siteHost, ...site.allowHosts]);
  let step = 'start przeglądarki';
  let context = null;
  let page = null;
  let budgetTimer = null;
  const background = [];
  const pageErrors = [];
  const styleFailures = [];
  const foreignStyleHosts = new Set();
  let fewestRules = null;
  // The WordPress version the pages state, for a site with a "wordpress" block. A page that comes
  // from a cache can state an older one than a page built just now, so the highest one counts.
  let wordpress = null;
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
        if (site.wordpress) {
          const stated = generatorVersion(text);
          if (stated && (wordpress === null || compareVersions(stated, wordpress) > 0)) wordpress = stated;
        }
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

    const visit = mod.run({ page, context, site, sc, settings, h });
    if (deadline === null) await visit;
    else {
      // The visit loses the race when the budget ends; closing the context below then stops it.
      visit.catch(() => {});
      const outOfTime = new Promise((_, reject) => {
        budgetTimer = setTimeout(() => reject(new StepFailure('budget', `${OUT_OF_TIME} (przerwane po ${Math.round((Date.now() - started) / 1000)} s)`)), Math.max(0, deadline - Date.now()));
      });
      await Promise.race([visit, outOfTime]);
    }
    return { label: sc.label, ok: true, ms: Date.now() - started, pageErrors, foreignStyleHosts: [...foreignStyleHosts], fewestRules, wordpress };
  } catch (err) {
    const failure = err instanceof StepFailure
      ? err
      : new StepFailure('site', err?.name === 'TimeoutError' ? `przeglądarka nie dokończyła kroku w ${settings.stepTimeoutSeconds} s` : `błąd przeglądarki: ${String(err?.message || err).split('\n')[0].slice(0, 160)}`);
    let screenshot = null;
    if (page && artifactsDir && failure.kind !== 'network' && failure.kind !== 'budget') {
      mkdirSync(artifactsDir, { recursive: true });
      const file = join(artifactsDir, `${new Date().toISOString().replace(/[:.]/g, '-')}_${site.id}_${sc.label}.png`);
      screenshot = await page.screenshot({ path: file, timeout: 10000 }).then(() => file, () => null);
      pruneScreenshots(artifactsDir, settings.keepFailureScreenshots);
    }
    return { label: sc.label, ok: false, step, kind: failure.kind, reason: failure.reason, ms: Date.now() - started, pageErrors, screenshot, foreignStyleHosts: [...foreignStyleHosts], wordpress };
  } finally {
    clearTimeout(budgetTimer);
    if (context) await context.close().catch(() => {});
  }
}

// Runs the given [site, scenario] pairs in one browser, one after another.
async function runBatch({ launch, settings, pairs, secretHeader, artifactsDir, headed, deadline }) {
  const browser = await launch({ headed, sandbox: settings.chromiumSandbox !== false });
  try {
    const probe = await browser.newContext();
    const ua = await (await probe.newPage()).evaluate(() => navigator.userAgent);
    await probe.close();
    const userAgent = `${ua} ${settings.userAgentSuffix}`.trim();
    const out = [];
    for (const [site, sc] of pairs) {
      out.push({ siteId: site.id, ...(await runScenario({ browser, userAgent, settings, site, sc, secretHeader, artifactsDir, deadline })) });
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

function readJson(file) {
  try { return JSON.parse(readFileSync(file, 'utf8')); } catch { return {}; }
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

// The calendar day and the time of day in a time zone: { day: '2026-12-05', time: '09:05', label: '05.12, 09:05' }.
function localTime(timeZone, ms) {
  const p = Object.fromEntries(new Intl.DateTimeFormat('en-GB', {
    timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(ms)).map((x) => [x.type, x.value]));
  return { day: `${p.year}-${p.month}-${p.day}`, time: `${p.hour}:${p.minute}`, label: `${p.day}.${p.month}, ${p.hour}:${p.minute}` };
}

const NO_STATS = { passes: 0, failed: 0, incidents: 0, unchecked: 0 };

// The monitor's own state, next to the per-site files: the day of the last morning report and the
// number of passes since then that saw nothing at all (no browser, no internet).
const ownStateFile = (stateDir) => join(stateDir, '_monitor.json');
function readOwnState(stateDir) {
  try { return { blind: 0, ...JSON.parse(readFileSync(ownStateFile(stateDir), 'utf8')) }; } catch { return { blind: 0 }; }
}
function noteBlindPass(stateDir) {
  try { const own = readOwnState(stateDir); writeState(ownStateFile(stateDir), { ...own, blind: own.blind + 1 }); } catch { /* counting must never stop a pass */ }
}

// One line of the morning report for one site.
function reportLine(site, state, timeZone) {
  const s = { ...NO_STATS, ...state.stats };
  const host = new URL(site.baseUrl).host;
  const partial = s.unchecked ? `; niepełnych sprawdzeń: ${s.unchecked}` : '';
  if (state.down) return { level: 2, text: `${host} – AWARIA trwa od ${localTime(timeZone, state.since).label}; nieudanych sprawdzeń: ${s.failed} z ${s.passes}${partial}` };
  if (s.failed || s.incidents) return { level: 1, text: `${host} – teraz działa; od poprzedniego raportu awarii: ${s.incidents}, nieudanych sprawdzeń: ${s.failed} z ${s.passes}${partial}` };
  if (s.unchecked) return { level: 1, text: `${host} – błędów nie było, ale nie wszystko dało się sprawdzić; niepełnych sprawdzeń: ${s.unchecked} z ${s.passes}` };
  return { level: 0, text: `${host} – żadnych błędów (sprawdzeń: ${s.passes})` };
}

function minutes(ms) {
  const m = Math.max(1, Math.round(ms / 60000));
  return m < 120 ? `${m} min` : `${Math.floor(m / 60)} godz. ${m % 60} min`;
}

function lines(results) {
  return results.map((r) => (r.ok ? `${r.label}: działa` : r.kind === 'budget' ? `${r.label}: nie sprawdzono (${OUT_OF_TIME})` : `${r.label}: krok „${r.step}” – ${r.reason}`)).join('\n');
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
// and the owner was told, 2 = the monitor could not do its job (no browser, no internet, an alert
// could not be delivered, or the pass ran out of its time budget before every check was done).
// `clock`: the source of the current time for alarms, reminders and the morning report (tests set it).
export async function runMonitor({ settings: rawSettings = {}, sites, env = {}, stateDir, artifactsDir, dryRun = false, headed = false, log = console.log, launch = defaultLaunch, clock: now = () => Date.now() }) {
  const settings = { ...DEFAULT_SETTINGS, ...rawSettings };
  const daily = settings.dailyReport;
  if (daily && !/^([01]\d|2[0-3]):[0-5]\d$/.test(daily.time || '')) throw new Error('settings: dailyReport.time must look like "09:00"');
  const stamp = () => new Date().toISOString().replace(/\.\d+Z$/, 'Z');
  const secretHeader = env.KALMED_MONITOR_HEADER_SECRET || '';
  const flat = (rs) => rs.map((r) => `${sites.find((s) => s.id === r.siteId).name} ${r.label}: krok „${r.step}” – ${r.reason}`).join(' | ');
  // The budget runs on the real clock, like the browser it limits.
  const deadline = settings.passBudgetSeconds ? Date.now() + settings.passBudgetSeconds * 1000 : null;
  const batch = (pairs) => runBatch({ launch, settings, pairs, secretHeader, artifactsDir, headed, deadline });
  // Not checked for lack of time: neither a working nor a broken site.
  const unchecked = (r) => !r.ok && r.kind === 'budget';
  const broken = (r) => !r.ok && r.kind !== 'budget';

  // The mail status of the sites that have a "mail" block: plain requests, started now and read
  // after the browser work, so they add nothing to the length of the pass.
  const mailReads = new Map(sites.filter((s) => s.mail).map((s) => [s.id, readMailStatus({
    site: s,
    token: env[s.mail.tokenEnv] || '',
    secretHeader,
    userAgent: `Mozilla/5.0 (compatible; ${settings.userAgentSuffix})`,
    ...DEFAULT_SETTINGS.mailRead,
    ...settings.mailRead,
  }).catch(() => ({ ok: false, why: 'błąd monitora przy odczycie' }))]));

  // The newsletter status of the sites that have a "newsletter" block, read the same way.
  const newsletterReads = new Map(sites.filter((s) => s.newsletter).map((s) => [s.id, readNewsletterStatus({
    site: s,
    token: env[s.newsletter.tokenEnv] || '',
    secretHeader,
    userAgent: `Mozilla/5.0 (compatible; ${settings.userAgentSuffix})`,
    ...DEFAULT_SETTINGS.mailRead,
    ...settings.mailRead,
  }).catch(() => ({ ok: false, why: 'błąd monitora przy odczycie' }))]));

  // The newest WordPress version, when a site has a "wordpress" block: asked beside the browser
  // work and at most once per settings.wordpress.checkMinutes; kept in <state-dir>/_wordpress.json.
  const wpFile = join(stateDir, '_wordpress.json');
  const wpCache = sites.some((s) => s.wordpress) ? readJson(wpFile) : null;
  const wpRead = wpCache ? readLatest({ cache: wpCache, options: settings.wordpress, nowMs: now() }).catch(() => wpCache) : null;

  let results;
  try {
    results = await batch(sites.flatMap((site) => site.scenarios.map((sc) => [site, sc])));
    const failed = results.filter(broken);
    const retryMs = settings.retryDelaySeconds * 1000;
    if (failed.length && deadline !== null && deadline - Date.now() < retryMs + MIN_CHECK_MS) {
      // No time for the second look: the failure stands as seen once, and the alarm says so.
      log(`${stamp()} pierwsza próba nieudana: ${flat(failed)}; na powtórkę ${OUT_OF_TIME}`);
    } else if (failed.length) {
      log(`${stamp()} pierwsza próba nieudana: ${flat(failed)}; powtórka za ${settings.retryDelaySeconds} s`);
      await sleep(retryMs);
      const again = await batch(failed.map((f) => {
        const site = sites.find((s) => s.id === f.siteId);
        return [site, site.scenarios.find((sc) => sc.label === f.label)];
      }));
      // A second look that ran out of time changes nothing: the first failure stands, seen once.
      results = results.map((r) => {
        const a = again.find((x) => x.siteId === r.siteId && x.label === r.label);
        return a && !unchecked(a) ? { ...a, checkedTwice: true } : r;
      });
    }
  } catch (err) {
    // The browser itself did not start or died: the monitor is blind. The heartbeat carries the news.
    const why = String(err?.message || err).split('\n')[0].slice(0, 200);
    const beat = dryRun ? 'pominięty (tryb próbny)' : await ping(env, true, `monitor nie uruchomił przeglądarki: ${why}`);
    log(`${stamp()} MONITOR NIE URUCHOMIŁ PRZEGLĄDARKI: ${why} | sygnał życia: ${beat}`);
    noteBlindPass(stateDir);
    return 2;
  }

  const allFailed = results.filter(broken);
  const incomplete = results.some(unchecked);
  if (allFailed.length && allFailed.every((f) => f.kind === 'network') && !(await hasInternet(settings))) {
    // The machine itself is offline: say nothing about the sites and send no heartbeat,
    // so that the dead-man's switch raises the alarm.
    log(`${stamp()} MONITOR BEZ INTERNETU: ${flat(allFailed)}; sygnał życia wstrzymany`);
    noteBlindPass(stateDir);
    return 2;
  }

  let undelivered = false;
  const summaries = [];
  const reports = [];
  const kept = [];
  for (const site of sites) {
    const w = SCENARIOS[site.type].wording;
    const siteResults = results.filter((r) => r.siteId === site.id);
    const failed = siteResults.filter(broken);
    const stateFile = join(stateDir, `${site.id}.json`);
    const state = readState(stateFile);
    // Counted for the morning report, since the previous one.
    state.stats = { ...NO_STATS, ...state.stats };
    state.stats.passes += 1;
    if (failed.length) state.stats.failed += 1;
    else if (siteResults.some(unchecked)) state.stats.unchecked += 1;
    if (failed.length && !state.down) state.stats.incidents += 1;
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
        const checked = failed.every((f) => f.checkedTwice)
          ? `Sprawdzone dwa razy w odstępie ${settings.retryDelaySeconds} s.`
          : `Sprawdzone raz: na powtórkę ${OUT_OF_TIME}.`;
        message = `${blockedOnly ? '🟠' : '🔴'} ${site.name}: ${down}\n${lines(siteResults)}\n${checked} Godzina: ${clock(settings, now())}.`;
      } else if (now() - (state.lastAlertAt || 0) >= settings.reminderMinutes * 60000) {
        message = `${blockedOnly ? '🟠' : '🔴'} ${site.name}: nadal ${still}, od ${clock(settings, state.since)} (${minutes(now() - state.since)})\n${lines(siteResults)}`;
      }
    } else if (state.down && !siteResults.some(unchecked)) {
      // "Works again" only after every check of the site went through.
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
    const written = delivery.sent || state.down ? state : before;
    writeState(stateFile, written);
    kept.push({ site, stateFile, state: written, failed: failed.length > 0 });
    if (!delivery.sent) undelivered = true;

    const summary = `${site.name}: ${siteResults.map((r) => (r.ok ? `${r.label} OK ${(r.ms / 1000).toFixed(1)} s${r.fewestRules === null ? '' : `, najmniej reguł CSS na stronie: ${r.fewestRules}`}` : `${r.label} ${unchecked(r) ? 'NIE SPRAWDZONO' : 'BŁĄD'} [${r.step}] ${r.reason}`)).join(' | ')}`;
    summaries.push(summary);
    const scriptErrors = siteResults.reduce((n, r) => n + (r.pageErrors?.length || 0), 0);
    const shots = failed.map((f) => f.screenshot).filter(Boolean);
    // Stylesheets the pages take from hosts outside allowHosts are blocked, so nobody checks them.
    const foreign = [...new Set(siteResults.flatMap((r) => r.foreignStyleHosts || []))];
    reports.push(`${summary}${scriptErrors ? ` | błędy skryptów na stronach: ${scriptErrors}` : ''}${foreign.length ? ` | arkusze stylów z innych adresów, niesprawdzane: ${foreign.join(', ')}` : ''}${shots.length ? ` | zrzut ekranu: ${shots.join(', ')}` : ''}${message && !dryRun ? ` | Telegram: ${delivery.sent ? 'wysłano' : `NIE WYSŁANO – ${delivery.why}`}` : ''}`);
  }

  // Mail of the sites that have a "mail" block, judged from the reads started at the beginning of
  // the pass. Its state lives in the site's state file, under "mail".
  const mailNotes = [];
  let mailDown = false;
  for (const k of kept) {
    if (!k.site.mail) continue;
    const read = await mailReads.get(k.site.id);
    const verdict = judgeMail({ site: k.site, read, prev: k.state.mail, siteFailed: k.failed, nowMs: now(), label: (ms) => clock(settings, ms) });
    let told = '';
    for (const m of verdict.messages) {
      let delivery = { sent: true };
      if (dryRun) log(`${stamp()} WIADOMOŚĆ (tryb próbny, nie wysłano):\n${m.text}`);
      else delivery = await sendTelegram(settings, env, m.text);
      // What a message changes in the state is noted only once it was sent: a refused one goes out again.
      if (delivery.sent) m.delivered(verdict.state);
      else undelivered = true;
      if (!dryRun) told = ` | Telegram: ${delivery.sent ? 'wysłano' : `NIE WYSŁANO – ${delivery.why}`}`;
    }
    k.state = { ...k.state, mail: verdict.state };
    writeState(k.stateFile, k.state);
    if (verdict.down) mailDown = true;
    mailNotes.push(`poczta ${k.site.name}: ${verdict.summary}${told}`);
  }

  // Newsletter of the sites that have a "newsletter" block: a sending that was paused, stands
  // still, lost messages or ended. News for the owner, not a failure of the site: it never fails
  // the pass or the heartbeat. Its state lives in the site's state file, under "newsletter".
  const newsNotes = [];
  let newsDown = false;
  for (const k of kept) {
    if (!k.site.newsletter) continue;
    const read = await newsletterReads.get(k.site.id);
    const verdict = judgeNewsletter({ site: k.site, read, prev: k.state.newsletter, siteFailed: k.failed, nowMs: now(), label: (ms) => clock(settings, ms) });
    let told = '';
    for (const m of verdict.messages) {
      let delivery = { sent: true };
      if (dryRun) log(`${stamp()} WIADOMOŚĆ (tryb próbny, nie wysłano):\n${m.text}`);
      else delivery = await sendTelegram(settings, env, m.text);
      // As with the mail: the state notes a message only once it was sent.
      if (delivery.sent) m.delivered(verdict.state);
      else undelivered = true;
      if (!dryRun) told = ` | Telegram: ${delivery.sent ? 'wysłano' : `NIE WYSŁANO – ${delivery.why}`}`;
    }
    k.state = { ...k.state, newsletter: verdict.state };
    writeState(k.stateFile, k.state);
    if (verdict.down) newsDown = true;
    newsNotes.push(`newsletter ${k.site.name}: ${verdict.summary}${told}`);
  }

  // WordPress of the sites that have a "wordpress" block: a new release that waits, a version that
  // changed. News, not an alarm: it never fails the pass. Its state lives in the site's state
  // file, under "wordpress".
  const wpNotes = [];
  const wpLatest = wpRead ? await wpRead : null;
  if (wpLatest) {
    try { writeState(wpFile, wpLatest); } catch { /* asked again with the next pass */ }
    for (const k of kept) {
      if (!k.site.wordpress) continue;
      const seen = results.filter((r) => r.siteId === k.site.id).map((r) => r.wordpress).filter(Boolean).sort(compareVersions).at(-1) || null;
      const verdict = judgeWordpress({ site: k.site, seen, cache: wpLatest, prev: k.state.wordpress, nowMs: now(), label: (ms) => clock(settings, ms) });
      let told = '';
      for (const m of verdict.messages) {
        let delivery = { sent: true };
        if (dryRun) log(`${stamp()} WIADOMOŚĆ (tryb próbny, nie wysłano):\n${m.text}`);
        else delivery = await sendTelegram(settings, env, m.text);
        // As with the mail: the state notes a message only once it was sent.
        if (delivery.sent) m.delivered(verdict.state);
        else undelivered = true;
        if (!dryRun) told = ` | Telegram: ${delivery.sent ? 'wysłano' : `NIE WYSŁANO – ${delivery.why}`}`;
      }
      k.state = { ...k.state, wordpress: verdict.state };
      writeState(k.stateFile, k.state);
      wpNotes.push(`WordPress ${k.site.name}: ${verdict.summary}${told}`);
    }
  }

  // Morning report: once a day, from the first pass at or after the set time. Skipped while Telegram
  // refuses messages (it stays due and goes out with a later pass, the counts kept).
  let reportNote = '';
  if (daily && !undelivered) {
    const timeZone = daily.timeZone || settings.timeZone;
    const local = localTime(timeZone, now());
    const own = readOwnState(stateDir);
    if (local.time >= daily.time && own.reportDay !== local.day) {
      const rows = kept.flatMap((k) => [
        reportLine(k.site, k.state, timeZone),
        ...(k.site.mail ? [mailReportLine(k.site, k.state.mail, (ms) => localTime(timeZone, ms).label)] : []),
        ...(k.site.newsletter ? [newsletterReportLine(k.site, k.state.newsletter, (ms) => localTime(timeZone, ms).label)].filter(Boolean) : []),
        ...(k.site.wordpress && wpLatest ? [wordpressReportLine({ site: k.site, state: k.state.wordpress, cache: wpLatest, options: settings.wordpress, nowMs: now(), label: (ms) => localTime(timeZone, ms).label })] : []),
      ]);
      const level = Math.max(own.blind ? 1 : 0, ...rows.map((r) => r.level));
      const text = `${['🟢', '🟡', '🔴'][level]} Raport poranny ${local.label}\n${rows.map((r) => r.text).join('\n')}${own.blind ? `\nMonitor: przejść bez wyniku (brak przeglądarki albo internetu): ${own.blind}` : ''}`;
      let delivery = { sent: true };
      if (dryRun) log(`${stamp()} RAPORT PORANNY (tryb próbny, nie wysłano):\n${text}`);
      else delivery = await sendTelegram(settings, env, text);
      if (delivery.sent) {
        for (const k of kept) writeState(k.stateFile, { ...k.state, stats: { ...NO_STATS }, ...(k.state.mail ? { mail: { ...k.state.mail, stats: { ...NO_MAIL_STATS } } } : {}), ...(k.state.newsletter ? { newsletter: { ...k.state.newsletter, stats: { ...NO_NEWSLETTER_STATS } } } : {}), ...(k.state.wordpress ? { wordpress: { ...k.state.wordpress, events: [] } } : {}) });
        writeState(ownStateFile(stateDir), { reportDay: local.day, blind: 0 });
      } else undelivered = true;
      reportNote = dryRun ? '' : ` | raport poranny: ${delivery.sent ? 'wysłano' : `NIE WYSŁANO – ${delivery.why}`}`;
    }
  }

  const anyFailed = allFailed.length > 0;
  // An incomplete pass goes out as a failed heartbeat: the monitor did not see everything it should.
  // A mail problem counts like a broken site: a failed heartbeat and exit code 1. A newsletter
  // problem does not: the owner is told, the heartbeat stays good and the exit code is unchanged.
  const beat = dryRun ? 'pominięty (tryb próbny)' : await ping(env, undelivered || incomplete || ((anyFailed || mailDown) && settings.heartbeatFailWhenDown), `${incomplete ? `PRZEJŚCIE NIEPEŁNE: ${OUT_OF_TIME} (limit ${settings.passBudgetSeconds} s)\n` : ''}${[...summaries, ...mailNotes, ...newsNotes, ...wpNotes].join('\n')}`);
  log(`${stamp()} ${anyFailed ? 'AWARIA' : incomplete ? 'PRZEJŚCIE NIEPEŁNE' : mailDown ? 'KŁOPOT Z POCZTĄ' : newsDown ? 'KŁOPOT Z NEWSLETTEREM' : 'OK'}: ${[...reports, ...mailNotes, ...newsNotes, ...wpNotes].join(' || ')}${anyFailed && incomplete ? ' | przejście niepełne' : ''}${reportNote} | sygnał życia: ${beat}`);
  if (undelivered || incomplete) return 2;
  return anyFailed || mailDown ? 1 : 0;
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
  // Stopped from outside (the timer's time limit): leave at once. Without this the browser is
  // closed under the running check, which would then be reported as a failure of the site.
  process.on('SIGTERM', () => {
    console.error('monitor: zatrzymany z zewnątrz (SIGTERM) przed końcem przejścia; niczego nie zgłoszono');
    process.exit(2);
  });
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
