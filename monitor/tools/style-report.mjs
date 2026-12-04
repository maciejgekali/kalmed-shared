#!/usr/bin/env node
// Helper for writing the "style" block of a site file: opens the given pages in the same browser the
// monitor uses and prints what the style check would see - the stylesheets, the number of CSS rules
// and the computed style of the elements you ask about. It only reads pages; it clicks nothing.
//
//   node tools/style-report.mjs <url> [<url> ...] [--probe "<selector>|<property>" ...]
//
// Example:
//   node tools/style-report.mjs https://example.test/ --probe "header|display" --probe "body|font-family"

import { chromium } from 'playwright';

const urls = [];
const probes = [];
const argv = process.argv.slice(2);
for (let i = 0; i < argv.length; i++) {
  if (argv[i] === '--probe') {
    const [selector, property] = String(argv[++i] || '').split('|');
    if (!selector || !property) { console.error('użycie: --probe "<selektor>|<właściwość CSS>"'); process.exit(2); }
    probes.push({ selector, property });
  } else urls.push(argv[i]);
}
if (urls.length === 0) { console.error('użycie: node tools/style-report.mjs <adres> [<adres> ...] [--probe "<selektor>|<właściwość>" ...]'); process.exit(2); }

// With Chromium's own sandbox, as the monitor runs it.
const browser = await chromium.launch({ chromiumSandbox: true });
try {
  for (const url of urls) {
    const host = new URL(url).host;
    const context = await browser.newContext({ viewport: { width: 1366, height: 900 }, serviceWorkers: 'block' });
    // Same rule as the monitor: nothing but the site itself is loaded.
    await context.route('**/*', (route) => {
      const u = new URL(route.request().url());
      return u.protocol === 'data:' || u.protocol === 'blob:' || u.host === host ? route.continue() : route.abort('blockedbyclient');
    });
    const page = await context.newPage();
    const res = await page.goto(url, { waitUntil: 'load', timeout: 180000 });
    const report = await page.evaluate((list) => {
      const sheets = [...document.styleSheets].map((s) => {
        let rules = null;
        try { rules = s.cssRules.length; } catch { /* another host */ }
        return { href: s.href, rules };
      });
      return {
        total: sheets.reduce((n, s) => n + (s.rules || 0), 0),
        files: sheets.filter((s) => s.href).map((s) => `${s.rules ?? '?'}\t${s.href}`),
        inline: sheets.filter((s) => !s.href).length,
        notLoaded: [...document.querySelectorAll('link[rel~="stylesheet" i][href]')].filter((l) => !l.sheet && !l.disabled).map((l) => l.href),
        probes: list.map((p) => {
          const el = document.querySelector(p.selector);
          return `${p.selector} | ${p.property} = ${el ? getComputedStyle(el).getPropertyValue(p.property).trim() : '(brak elementu)'}`;
        }),
      };
    }, probes);
    console.log(`\n${url}  (HTTP ${res.status()}, po przekierowaniach: ${page.url()})`);
    console.log(`  reguł CSS razem: ${report.total} (arkusze w plikach: ${report.files.length}, w treści strony: ${report.inline})`);
    for (const f of report.files) console.log(`    ${f}`);
    if (report.notLoaded.length) console.log(`  niewczytane (zablokowane albo z błędem):\n    ${report.notLoaded.join('\n    ')}`);
    for (const p of report.probes) console.log(`  ${p}`);
    await context.close();
  }
} finally {
  await browser.close();
}
