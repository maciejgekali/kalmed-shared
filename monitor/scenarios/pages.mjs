// Scenario "pages": for a site without a shop. Opens each listed page in a real browser and checks
// that it answers, is not an error page and contains the elements that make it usable.
// It clicks nothing and submits nothing.

import { StepFailure } from '../lib/common.mjs';
import { validateStyle } from '../lib/style.mjs';

export const wording = {
  down: 'strona nie działa',
  still: 'awaria strony',
  up: 'strona znów działa',
};

export function validate(sc) {
  if (!Array.isArray(sc.pages) || sc.pages.length === 0 || sc.pages.some((p) => !p.path)) {
    throw new Error('scenario pages needs pages: [{ path, expect: [selectors] }]');
  }
  for (const p of sc.pages) validateStyle(p.style, `page ${p.path}`);
}

export async function run({ site, sc, h }) {
  for (const p of sc.pages) {
    h.step(`strona ${p.path}`);
    const res = await h.open(site.baseUrl + p.path, { style: p.style });
    const wanted = p.status || 200;
    if (res.status() !== wanted) throw new StepFailure('site', `strona zwraca HTTP ${res.status()} zamiast ${wanted}`);
    const missing = await h.missing(p.expect || []);
    if (missing.length) throw new StepFailure('site', `strona niekompletna, brak: ${missing.join(', ')}`);
    h.checkBackground();
  }
}
