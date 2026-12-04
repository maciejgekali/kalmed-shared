// Detects a page that answers correctly but is shown without its styling: a stylesheet of the site
// that did not load, a page with no CSS at all, or (when the site file says what to expect) too few
// CSS rules or an element that looks different than it should. Runs after every page the monitor opens.

import { setTimeout as sleep } from 'node:timers/promises';

const OPERATORS = ['equals', 'not', 'contains', 'min', 'max'];

// The optional "style" block of a site file (and of a single page in the "pages" scenario).
export function validateStyle(style, where) {
  if (style === undefined) return;
  if (!style || typeof style !== 'object' || Array.isArray(style)) throw new Error(`${where}: style must be an object`);
  if (style.enabled !== undefined && typeof style.enabled !== 'boolean') throw new Error(`${where}: style.enabled must be true or false`);
  if (style.minRules !== undefined && !(Number.isInteger(style.minRules) && style.minRules >= 0)) throw new Error(`${where}: style.minRules must be a whole number`);
  if (style.ignore !== undefined && !(Array.isArray(style.ignore) && style.ignore.every((s) => typeof s === 'string' && s))) throw new Error(`${where}: style.ignore must be a list of address fragments`);
  if (style.checks !== undefined && !Array.isArray(style.checks)) throw new Error(`${where}: style.checks must be a list`);
  for (const c of style.checks || []) {
    if (!c || typeof c.selector !== 'string' || !c.selector || typeof c.property !== 'string' || !c.property || !OPERATORS.some((op) => c[op] !== undefined)) {
      throw new Error(`${where}: every style check needs selector, property and one of: ${OPERATORS.join(', ')}`);
    }
  }
}

// Page rules are added to the site rules; single values of the page win.
export function mergeStyle(siteStyle = {}, pageStyle = {}) {
  return {
    ...siteStyle,
    ...pageStyle,
    checks: [...(siteStyle.checks || []), ...(pageStyle.checks || [])],
    ignore: [...(siteStyle.ignore || []), ...(pageStyle.ignore || [])],
  };
}

// Runs inside the page.
function probe({ hosts, checks }) {
  const out = { html: document.contentType === 'text/html', rules: 0, unreadable: 0, unloaded: [], foreign: [], values: [] };
  for (const link of document.querySelectorAll('link[rel~="stylesheet" i][href]')) {
    if (link.disabled || /(^|\s)alternate(\s|$)/i.test(link.rel)) continue;
    let u;
    try { u = new URL(link.href, location.href); } catch { continue; }
    if (u.protocol !== 'http:' && u.protocol !== 'https:') continue;
    if (!hosts.includes(u.host)) { if (!out.foreign.includes(u.host)) out.foreign.push(u.host); continue; }
    if (!link.sheet) out.unloaded.push(u.href);
  }
  for (const sheet of document.styleSheets) {
    // A stylesheet from another allowed host cannot be read by the page; it still counts as present.
    try { out.rules += sheet.cssRules.length; } catch { out.unreadable += 1; }
  }
  for (const c of checks) {
    let el = null;
    try { el = document.querySelector(c.selector); } catch { out.values.push({ state: 'bad-selector' }); continue; }
    out.values.push(el ? { state: 'ok', value: getComputedStyle(el).getPropertyValue(c.property).trim() } : { state: 'missing' });
  }
  return out;
}

function path(url) {
  try { return new URL(url).pathname.slice(-70); } catch { return String(url).slice(-70); }
}

function checkFails(c, value) {
  const list = (x) => (Array.isArray(x) ? x : [x]).map(String);
  if (c.equals !== undefined && !list(c.equals).includes(value)) return `oczekiwane: ${list(c.equals).join(' albo ')}`;
  if (c.not !== undefined && list(c.not).includes(value)) return 'to wartość, której miało nie być';
  if (c.contains !== undefined && !value.toLowerCase().includes(String(c.contains).toLowerCase())) return `oczekiwany fragment: ${c.contains}`;
  const n = parseFloat(value);
  if (c.min !== undefined && !(n >= c.min)) return `oczekiwane co najmniej ${c.min}`;
  if (c.max !== undefined && !(n <= c.max)) return `oczekiwane najwyżej ${c.max}`;
  return null;
}

// `failures`: stylesheet requests of the site that the browser saw fail, as [{ url, status | error }].
// Returns { problem: text | null, foreign: [hosts whose stylesheets were blocked and so not checked],
// rules: number of CSS rules the page has (null when it could not be read) }.
export async function inspectStyle({ page, hosts, style = {}, failures, waitMs }) {
  if (style.enabled === false) return { problem: null, foreign: [], rules: null };
  const ignored = (url) => (style.ignore || []).some((s) => url.includes(s));
  const checks = style.checks || [];
  const end = Date.now() + waitMs;
  let snap = null;
  let failed = [];
  for (;;) {
    // The page may still be navigating (a redirect by script): then there is nothing to read yet.
    snap = await page.evaluate(probe, { hosts, checks }).catch(() => null);
    failed = failures.filter((f) => !ignored(f.url));
    if (snap) snap.unloaded = snap.unloaded.filter((u) => !ignored(u));
    // A stylesheet may load late on purpose (deferred CSS), so a missing one gets time to arrive.
    if ((snap && snap.unloaded.length === 0) || failed.length || Date.now() >= end) break;
    await sleep(250);
  }
  if (!snap) return { problem: failed.length ? describeFailed(failed) : null, foreign: [], rules: null };
  if (!snap.html) return { problem: null, foreign: [], rules: null };

  let problem = null;
  if (failed.length) problem = describeFailed(failed);
  else if (snap.unloaded.length) problem = `arkusz stylów nie wczytał się: ${path(snap.unloaded[0])}${more(snap.unloaded.length)}`;
  else if (snap.rules === 0 && snap.unreadable === 0) problem = 'strona nie ma żadnych stylów';
  else if (style.minRules !== undefined && snap.rules < style.minRules) problem = `strona ma za mało stylów (${snap.rules} reguł, oczekiwane co najmniej ${style.minRules})`;
  else {
    for (let i = 0; i < checks.length && !problem; i++) {
      const c = checks[i];
      const v = snap.values[i];
      if (v.state === 'bad-selector') problem = `błąd w pliku strony: niepoprawny selektor „${c.selector}”`;
      else if (v.state === 'missing') problem = `brak elementu „${c.selector}”, którego wygląd miał być sprawdzony`;
      else {
        const why = checkFails(c, v.value);
        if (why) problem = `element „${c.selector}” wygląda inaczej niż powinien: ${c.property} = ${v.value || '(brak)'}, ${why}`;
      }
    }
  }
  return { problem, foreign: snap.foreign, rules: snap.rules };
}

function more(n) {
  return n > 1 ? ` (i jeszcze ${n - 1})` : '';
}

function describeFailed(failed) {
  const f = failed[0];
  return `arkusz stylów nie wczytał się: ${path(f.url)} (${f.status ? `HTTP ${f.status}` : `błąd połączenia${f.error ? ` ${f.error}` : ''}`})${more(failed.length)}`;
}
