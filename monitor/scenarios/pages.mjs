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

// The query parameter that makes the address of a "fresh" page new in every pass.
export const FRESH_PARAM = 'kalmon';

export function validate(sc) {
  if (!Array.isArray(sc.pages) || sc.pages.length === 0 || sc.pages.some((p) => !p.path)) {
    throw new Error('scenario pages needs pages: [{ path, expect: [selectors] }]');
  }
  for (const p of sc.pages) {
    if (p.fresh !== undefined && typeof p.fresh !== 'boolean') throw new Error(`page ${p.path}: fresh must be true or false`);
    validateStyle(p.style, `page ${p.path}`);
  }
}

// A page cache in front of the site (the host's own, a CDN) keeps answering with its stored copy
// while the site behind it is broken. A page marked "fresh": true is therefore asked for under an
// address no cache has seen yet, so the answer is built by the site itself during this pass.
export function freshAddress(url) {
  const stamp = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;
  const [beforeHash, hash = ''] = url.split('#');
  return `${beforeHash}${beforeHash.includes('?') ? '&' : '?'}${FRESH_PARAM}=${stamp}${hash ? `#${hash}` : ''}`;
}

export async function run({ site, sc, h }) {
  for (const p of sc.pages) {
    h.step(`strona ${p.path}${p.fresh ? ' (bez cache)' : ''}`);
    const url = site.baseUrl + p.path;
    const res = await h.open(p.fresh ? freshAddress(url) : url, { style: p.style });
    const wanted = p.status || 200;
    if (res.status() !== wanted) throw new StepFailure('site', `strona zwraca HTTP ${res.status()} zamiast ${wanted}`);
    const missing = await h.missing(p.expect || []);
    if (missing.length) throw new StepFailure('site', `strona niekompletna, brak: ${missing.join(', ')}`);
    h.checkBackground();
  }
}
