// Tests for monitor.mjs: a real headless browser against a fake shop, a fake Telegram and a fake
// heartbeat service. No real addresses and no real secrets.
// Run: npm test (needs the browser: npm run browser:install).
import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readdirSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { compareVersions, generatorVersion } from '../lib/wordpress.mjs';
import { normalizeSite, runMonitor } from '../monitor.mjs';
import { FRESH_PARAM, freshAddress } from '../scenarios/pages.mjs';

const TOKEN = 'TEST-TOKEN-123';
const MAIL_TOKEN = 'MAIL-TOKEN-456';
const NEWS_TOKEN = 'NEWS-TOKEN-789-0123456789-0123456789';
// mail: what the status address of the KAL-Med Mail plugin answers; null = the site has no such address (404).
// news: what the status address of the site's newsletter sending answers; null = no such address (404).
// wp: the WordPress side; null = the pages state no version and the "wordpress.org" of the tests answers 404.
//   { installed, productInstalled (product pages only, as from a cache), latest, released (ISO time), apiStatus, apiText }
const fake = { mode: 'ok', extraCss: false, slowMs: 0, telegramStatus: 200, messages: [], pings: [], pingBodies: [], trackerHits: 0, secretSeen: [], mail: null, mailSeen: [], news: null, newsSeen: [], wp: null, wpSeen: [], contactSeen: [], booking: null, bookingSeen: [], otpSeen: 0 };
let server;
let tracker;
let base;
let trackerBase;
let closedPort;

const FATAL_PAGE = '<html><body><div class="wp-die-message"><p>W witrynie wystąpił błąd krytyczny.</p></div></body></html>';
const CSS = 'header#top{display:flex}body{font-family:Arial}.single_add_to_cart_button{padding:4px}form.wpcf7-form{display:block}';
const html = (body, stated = fake.wp?.installed) => `<!doctype html><html><head><meta charset="utf-8"><title>Sklep testowy</title>${stated ? `<meta name="generator" content="Wtyczka 9.9.9" />\n<meta name="generator" content="WordPress ${stated}" />` : ''}${fake.mode === 'no-css' ? '' : '<link rel="stylesheet" href="/style.css">'}${fake.extraCss ? '<link rel="stylesheet" href="/extra.css">' : ''}</head><body>${body}</body></html>`;

// The online booking of the tests: a small page that behaves like the booking of the EHR app. It
// asks /api/public/schedule for its data, shows clinic -> specialist -> mode -> service -> calendar
// -> time -> the form with the attendee's details, and would ask for the code at /api/public/booking/otp.
// fake.booking: { clinics, practitioners, free: { <specialist id>: [free days in month 1, month 2] },
//   startStatus, calendarStatus, deadScripts, sendEnabled, noDetails, deadContinue }
// A clinic with allowMultipleServices shows its services as check boxes and a "Continue" button
// that is inactive until a service is ticked (deadContinue: it never becomes active).
const BOOKING_PEOPLE = [
  { id: 'a', lastName: 'A', modeInPerson: true, modeOnline: true, services: [{ id: 's1', name: 'Consultation', visitType: 'Both' }] },
  { id: 'b', lastName: 'B', modeInPerson: true, modeOnline: false, services: [{ id: 's2', name: 'Blood test', visitType: 'In-Person' }] },
  { id: 'c', lastName: 'C', modeInPerson: false, modeOnline: true, services: [] },
];
const BOOKING_CLINICS = [{ id: 'k1', name: 'GP', practitionerIds: ['a', 'b'] }, { id: 'k2', name: 'Laboratory', practitionerIds: ['b', 'c'] }];

// Runs inside the page.
function bookingApp(opts) {
  const app = document.getElementById('app');
  if (opts.deadScripts) return;
  let data;
  let clinic;
  let person;
  let month = 0;
  const show = (markup) => { app.innerHTML = markup; };
  const fits = (s, mode) => (mode === 'In-Person' ? ['In-Person', 'Both'].includes(s.visitType) : ['Online', 'Both'].includes(s.visitType));
  const services = (mode) => {
    const list = person.services.filter((s) => !mode || fits(s, mode));
    if (list.length && clinic.allowMultipleServices) {
      return show(`${list.map((s) => `<button data-testid="booking-service" role="checkbox" aria-checked="false">${s.name}</button>`).join('')}<button data-testid="booking-continue" disabled>Continue</button>`);
    }
    show(list.length ? list.map((s) => `<button data-testid="booking-service">${s.name}</button>`).join('') : '<p>No services available for the selected mode.</p>');
  };
  const calendar = async () => {
    show('<p>loading</p>');
    const r = await fetch(`/api/public/schedule?practitionerId=${person.id}&startDate=m${month}&endDate=x`);
    const d = r.ok ? await r.json() : { free: 0 };
    let days = '';
    for (let i = 1; i <= 28; i++) days += `<button data-testid="booking-day"${i <= (d.free || 0) ? '' : ' disabled'}>${i}</button>`;
    show(`<button data-testid="booking-next-month">next</button><div data-testid="booking-calendar">${days}</div><div id="slots"></div>`);
  };
  app.addEventListener('click', (e) => {
    const b = e.target.closest('button');
    if (!b) return;
    const id = b.dataset.testid;
    if (id === 'booking-clinic') {
      clinic = data.clinics[Number(b.dataset.at)];
      show(data.practitioners.filter((p) => clinic.practitionerIds.includes(p.id)).map((p) => `<button data-testid="booking-practitioner" data-id="${p.id}">${p.lastName}</button>`).join(''));
    } else if (id === 'booking-practitioner') {
      person = data.practitioners.find((p) => p.id === b.dataset.id);
      month = 0;
      if (person.modeInPerson && person.modeOnline) show('<button data-testid="booking-mode" data-mode="In-Person">In-Person Clinic</button><button data-testid="booking-mode" data-mode="Remote">Video Consultation</button>');
      else services(person.modeInPerson ? 'In-Person' : person.modeOnline ? 'Remote' : null);
    } else if (id === 'booking-mode') services(b.dataset.mode);
    else if (id === 'booking-service' && b.getAttribute('role') === 'checkbox') {
      b.setAttribute('aria-checked', b.getAttribute('aria-checked') === 'true' ? 'false' : 'true');
      const ticked = app.querySelectorAll('[data-testid="booking-service"][aria-checked="true"]').length;
      if (!opts.deadContinue) app.querySelector('[data-testid="booking-continue"]').disabled = ticked === 0;
    } else if (id === 'booking-service') calendar();
    else if (id === 'booking-continue') calendar();
    else if (id === 'booking-next-month') { month += 1; calendar(); }
    else if (id === 'booking-day') document.getElementById('slots').innerHTML = '<button data-testid="booking-slot">09:00 - 09:30</button>';
    else if (id === 'booking-slot') document.getElementById('slots').insertAdjacentHTML('beforeend', '<button data-testid="booking-next-step">Next Step</button>');
    else if (id === 'booking-next-step') show(opts.noDetails ? '<p>Something went wrong</p>' : `<div data-testid="booking-details"><input type="text"><input type="email"></div><button data-testid="booking-send-code"${opts.sendEnabled ? '' : ' disabled'}>Require Verification To Book</button>`);
    else if (id === 'booking-send-code') fetch('/api/public/booking/otp', { method: 'POST', body: '{}' });
  });
  fetch('/api/public/schedule').then((r) => (r.ok ? r.json() : null)).then((d) => {
    if (!d) return show('<p>Booking is not available</p>');
    data = d;
    return show(data.clinics.map((c, i) => `<button data-testid="booking-clinic" data-at="${i}">${c.name}</button>`).join(''));
  });
}

function listen(handler) {
  return new Promise((done) => {
    const s = createServer(handler);
    s.listen(0, '127.0.0.1', () => done(s));
  });
}

before(async () => {
  // A "third-party" host: the monitor must never reach it.
  tracker = await listen((req, res) => { fake.trackerHits += 1; res.writeHead(200, { 'content-type': 'text/javascript' }); res.end('window.tracked = true;'); });
  trackerBase = `http://127.0.0.1:${tracker.address().port}`;

  const dead = await listen(() => {});
  closedPort = dead.address().port;
  await new Promise((r) => dead.close(r));

  server = await listen((req, res) => {
    let body = '';
    req.on('data', (c) => { body += c; });
    req.on('end', () => {
      const url = new URL(req.url, 'http://x');
      const lang = url.pathname.startsWith('/en/') ? '/en' : '';
      const path = url.pathname.replace(/^\/en(?=\/)/, '');
      const service = path.startsWith('/bot') || path.startsWith('/hc/') || path === '/control' || path.startsWith('/wp-org/');
      const send = (status, text, headers = {}) => {
        const answer = () => { res.writeHead(status, { 'content-type': 'text/html; charset=utf-8', ...headers }); res.end(text); };
        // A slow shop: every answer of the site itself is held back.
        if (fake.slowMs && !service) setTimeout(answer, fake.slowMs); else answer();
      };
      const json = (obj) => send(200, JSON.stringify(obj), { 'content-type': 'application/json' });
      const inCart = /woocommerce_items_in_cart=1/.test(req.headers.cookie || '');
      if (req.headers['x-kalmed-monitor']) fake.secretSeen.push(req.headers['x-kalmed-monitor']);

      if (path === `/bot${TOKEN}/sendMessage`) {
        if (fake.telegramStatus === 200) fake.messages.push(JSON.parse(body).text);
        return send(fake.telegramStatus, '{}');
      }
      if (path.startsWith('/hc/')) { fake.pings.push(path); fake.pingBodies.push(body); return send(200, 'OK'); }
      if (path === '/control') return send(204, '');
      if (path === '/favicon.ico') return send(204, '');
      // "wordpress.org" of the tests: the newest version and the release package (only its headers are asked).
      if (path === '/wp-org/version-check') {
        fake.wpSeen.push({ what: 'api', agent: req.headers['user-agent'] || '', secret: req.headers['x-kalmed-monitor'] || '', query: url.search });
        if (!fake.wp) return send(404, 'brak');
        if (fake.wp.apiStatus) return send(fake.wp.apiStatus, fake.wp.apiText || 'błąd');
        if (fake.wp.apiText) return send(200, fake.wp.apiText, { 'content-type': 'application/json' });
        return json({ offers: [{ response: 'upgrade', current: fake.wp.latest, version: fake.wp.latest }, { response: 'autoupdate', current: fake.wp.latest, version: fake.wp.latest }], translations: [] });
      }
      if (path.startsWith('/wp-org/release/')) {
        fake.wpSeen.push({ what: 'release', method: req.method, path });
        if (!fake.wp?.released || path !== `/wp-org/release/wordpress-${fake.wp.latest}.zip`) return send(404, '');
        return send(200, '', { 'content-type': 'application/zip', 'last-modified': new Date(fake.wp.released).toUTCString() });
      }
      if (path === '/wp-json/kalmed-mail/v1/status') {
        fake.mailSeen.push({ token: req.headers['x-kalmed-mail-token'] || '', query: url.search, agent: req.headers['user-agent'] || '' });
        if (!fake.mail) return send(404, '{"code":"rest_no_route"}', { 'content-type': 'application/json' });
        if (req.headers['x-kalmed-mail-token'] !== MAIL_TOKEN) return send(403, '{"code":"rest_forbidden"}', { 'content-type': 'application/json' });
        if (fake.mail.status) return send(fake.mail.status, fake.mail.text || '{}', { 'content-type': 'application/json' });
        return json(mailData(fake.mail));
      }
      if (path === '/wp-json/kalmed-newsletter/v1/status') {
        fake.newsSeen.push({ token: req.headers['x-kalmed-newsletter-token'] || '', query: url.search, agent: req.headers['user-agent'] || '' });
        if (!fake.news) return send(404, '{"code":"rest_no_route"}', { 'content-type': 'application/json' });
        if (req.headers['x-kalmed-newsletter-token'] !== NEWS_TOKEN) return send(403, '{"code":"kalmed_newsletter_status_forbidden"}', { 'content-type': 'application/json' });
        if (fake.news.status) return send(fake.news.status, fake.news.text || '{}', { 'content-type': 'application/json' });
        return json(newsData(fake.news));
      }
      if (path === '/style.css') {
        if (fake.mode === 'css-404') return send(404, html('<h1>Nie znaleziono</h1>'));
        if (fake.mode === 'css-html') return send(200, html('<h1>Strona zamiast pliku</h1>'));
        if (fake.mode === 'css-empty') return send(200, '', { 'content-type': 'text/css' });
        return send(200, fake.mode === 'css-changed' ? 'body{margin:0}' : CSS, { 'content-type': 'text/css' });
      }
      if (path === '/extra.css') return send(404, 'brak', { 'content-type': 'text/plain' });
      if (fake.mode === 'challenge') return send(403, '<title>Just a moment...</title>', { 'cf-mitigated': 'challenge' });

      if (path === '/' && url.searchParams.has('p')) {
        const id = url.searchParams.get('p');
        if (fake.mode === 'first-product-gone' && id === '1') return send(404, html('<h1>Nie znaleziono</h1>'));
        return send(302, '', { location: `${lang}/produkt/p-${id}/` });
      }
      if (path === '/api/public/schedule') {
        const b = fake.booking || {};
        fake.bookingSeen.push(`${url.searchParams.get('practitionerId') || 'start'}${url.searchParams.has('startDate') ? `:${url.searchParams.get('startDate')}` : ''}`);
        const refuse = (status) => send(status, '{"error":"Internal server error"}', { 'content-type': 'application/json' });
        if (!url.searchParams.has('practitionerId')) {
          if (b.startStatus) return refuse(b.startStatus);
          return json({ clinics: b.clinics ?? BOOKING_CLINICS, practitioners: b.practitioners ?? BOOKING_PEOPLE, settings: {} });
        }
        if (b.calendarStatus) return refuse(b.calendarStatus);
        const month = Number((url.searchParams.get('startDate') || 'm0').slice(1));
        return json({ blocks: [], appointments: [], free: (b.free?.[url.searchParams.get('practitionerId')] ?? [3])[month] ?? 0 });
      }
      if (path === '/api/public/booking/otp') { fake.otpSeen += 1; return json({ success: true }); }
      if (path === '/booking') {
        const b = fake.booking || {};
        return send(200, html(`<header id="top">Rezerwacja</header><div id="app"></div><script src="${trackerBase}/human-check.js"></script><script>(${bookingApp})(${JSON.stringify({ deadScripts: !!b.deadScripts, sendEnabled: !!b.sendEnabled, noDetails: !!b.noDetails, deadContinue: !!b.deadContinue })})</script>`));
      }
      if (path.startsWith('/produkt/')) {
        const id = /p-(\d+)/.exec(path)[1];
        const page = (notice) => html(`${notice}<h1>Produkt ${id}</h1>
          <form class="cart" method="post"${fake.mode === 'dead-button' ? ' onsubmit="return false"' : ''}>
            <button type="submit" name="add-to-cart" value="${id}" class="single_add_to_cart_button">Dodaj do koszyka</button>
          </form><script src="${trackerBase}/track.js"></script>`, fake.wp?.productInstalled ?? fake.wp?.installed);
        if (req.method === 'POST') {
          if (fake.mode === 'post-fatal') return send(500, FATAL_PAGE);
          if (fake.mode === 'first-out-of-stock' && body.includes('add-to-cart=1')) return send(200, page('<ul class="woocommerce-error"><li>Brak na stanie</li></ul>'));
          return send(200, page('<div class="woocommerce-message">Dodano</div>'), { 'set-cookie': 'woocommerce_items_in_cart=1; path=/' });
        }
        return send(200, page(''));
      }
      if (path === '/' && url.searchParams.get('wc-ajax') === 'get_refreshed_fragments') {
        if (fake.mode === 'fatal') return send(500, FATAL_PAGE);
        return json({ fragments: { 'div.widget_shopping_cart_content': inCart ? '<li class="mini_cart_item">x</li>' : '<p>pusty</p>' }, cart_hash: 'h' });
      }
      if (path === '/' && url.searchParams.get('wc-ajax') === 'update_order_review') {
        if (fake.mode === 'review-fatal') return send(500, FATAL_PAGE);
        return json({ result: 'success', fragments: { '.woocommerce-checkout-review-order-table': '<table></table>' } });
      }
      if (path === '/koszyk/') {
        return send(200, html(inCart ? '<form class="woocommerce-cart-form"><table><tr class="woocommerce-cart-form__cart-item"><td>x</td></tr></table></form><a class="checkout-button" href="/checkout/">Dalej</a>' : '<p class="cart-empty">pusty</p>'));
      }
      if (path === '/checkout/') {
        if (!inCart) return send(302, '', { location: `${lang}/koszyk/` });
        const script = fake.mode === 'checkout-scripts-dead' ? '' : `<script>fetch('${lang}/?wc-ajax=update_order_review', { method: 'POST' });</script>`;
        return send(200, html(`<form class="checkout"><input type="hidden" name="woocommerce-process-checkout-nonce" value="n"><button type="button" id="place_order">Kupuję i płacę</button></form>${script}`));
      }
      if (path === '/kontakt/') {
        fake.contactSeen.push(req.url);
        // A site broken behind its page cache: the stored copy still answers, a new address reaches the broken site.
        if (fake.mode === 'broken-behind-cache' && url.searchParams.has(FRESH_PARAM)) return send(500, FATAL_PAGE);
      }
      if (path === '/kontakt/') return send(200, html(fake.mode === 'contact-broken' ? '<header id="top">KAL-Med</header><h1>Kontakt</h1>' : '<header id="top">KAL-Med</header><h1>Kontakt</h1><form class="wpcf7-form"><input name="email"></form>'));
      if (path === '/') return send(200, html(`<link rel="stylesheet" href="${trackerBase}/font.css"><header id="top">KAL-Med</header><main>Witamy</main>`));
      return send(404, html('<h1>Nie znaleziono</h1>'));
    });
  });
  base = `http://127.0.0.1:${server.address().port}`;
});

after(() => { server.close(); tracker.close(); });

beforeEach(() => { Object.assign(fake, { mode: 'ok', extraCss: false, slowMs: 0, telegramStatus: 200, messages: [], pings: [], pingBodies: [], trackerHits: 0, secretSeen: [], mail: null, mailSeen: [], news: null, newsSeen: [], wp: null, wpSeen: [], contactSeen: [], booking: null, bookingSeen: [], otpSeen: 0 }); });

// The answer of the plugin's status address: all is well unless `over` says otherwise. Times in
// `over` are seconds before "now" of the site (ago), turned into Unix times here.
function mailData(over = {}) {
  const t = Math.floor(Date.now() / 1000);
  const ago = (s) => (s === null || s === undefined ? null : t - s);
  return {
    plugin: '0.2.0',
    time: t,
    switched_on: over.switchedOn ?? true,
    sending: over.sending ?? true,
    queue: { enabled: true, waiting: over.waiting ?? 0, oldest: ago(over.oldestAgo), failed_runs: 0, last_run: null, next_run: null },
    lost: { last_24h: over.lost24 ?? 0, last: over.lostAt ?? ago(over.lostAgo), kept: over.lost24 ?? 0 },
    check: { time: 'checkAgo' in over ? ago(over.checkAgo) : t - 600, ok: 'checkOk' in over ? over.checkOk : true, status: over.checkStatus ?? 200, failures: over.checkFailures ?? 0, next: t + 3000 },
    journal: { entries: 5, accepted: 5, lost: 0, last_accepted: 'acceptedAgo' in over ? ago(over.acceptedAgo) : t - 300, last_lost: null },
    secret_days_left: 'secretDays' in over ? over.secretDays : 200,
  };
}

// The answer of the newsletter status address: a sending of 6432 addresses that runs unless `over`
// says otherwise. Times in `over` are seconds before (Ago) or after (In) "now" of the site.
function newsData(over = {}) {
  const now = Date.now();
  const iso = (ms) => new Date(ms).toISOString().replace(/\.\d+Z$/, 'Z');
  const ago = (seconds) => (seconds === null || seconds === undefined ? null : iso(now - seconds * 1000));
  if (over.module === false) return { time: iso(now), module: false, send_hours: null, inside_send_hours: null, daily_cap: null, sent_last_24h: null, cron_next: null, campaign: null };
  const sent = over.sent ?? 500;
  const failed = over.failed ?? 0;
  const unknown = over.unknown ?? 0;
  const skipped = over.skipped ?? 0;
  return {
    time: iso(now),
    module: true,
    send_hours: [8, 20],
    inside_send_hours: over.inside ?? true,
    daily_cap: 2000,
    sent_last_24h: over.day ?? Math.min(sent, 1900),
    cron_next: iso(now + 200000),
    campaign: over.campaign === null ? null : {
      issue: 'swieta-2026',
      lists: ['pl', 'en'],
      test_only: false,
      state: over.state ?? 'running',
      reason: over.reason ?? '',
      note: '',
      started: over.started ?? '2026-12-18T08:43:00Z',
      finished: ago(over.finishedAgo),
      wait_until: over.waitIn ? iso(now + over.waitIn * 1000) : null,
      failures_in_a_row: 0,
      total: 6432,
      sent,
      waiting: over.waiting ?? 6432 - sent - failed - unknown - skipped,
      failed,
      unknown,
      skipped,
      cancelled: over.cancelled ?? 0,
      last_sent: 'lastAgo' in over ? ago(over.lastAgo) : ago(120),
    },
  };
}

const shop = (overrides = {}) => normalizeSite('sklep', {
  name: 'Sklep testowy', baseUrl: base, type: 'woocommerce-purchase',
  scenarios: [
    { label: 'PL', prefix: '', productIds: [1, 2], cartPath: '/koszyk/', checkoutPath: '/checkout/' },
    { label: 'EN', prefix: '/en', productIds: [1, 2], cartPath: '/en/koszyk/', checkoutPath: '/en/checkout/' },
  ],
  ...overrides,
});
const onePL = { scenarios: [{ label: 'PL', prefix: '', productIds: [1], cartPath: '/koszyk/', checkoutPath: '/checkout/' }] };
const clinic = (overrides = {}) => normalizeSite('strona', {
  name: 'Strona testowa', baseUrl: base, type: 'pages',
  scenarios: [{ label: 'PL', pages: [{ path: '/', expect: ['header#top'] }, { path: '/kontakt/', expect: ['form.wpcf7-form'] }] }],
  ...overrides,
});

function setup({ sites, settings = {}, env = {} } = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'kalmed-monitor-'));
  const logLines = [];
  return {
    logLines,
    stateDir: dir,
    artifactsDir: join(dir, 'failures'),
    run(extra = {}, { clock, launch } = {}) {
      return runMonitor({
        clock,
        launch,
        settings: { stepTimeoutSeconds: 4, retryDelaySeconds: 0, reminderMinutes: 30, telegramApiBase: base, controlUrl: `${base}/control`, ...settings, ...extra },
        sites: sites || [shop()],
        env: { KALMED_MONITOR_TELEGRAM_TOKEN: TOKEN, KALMED_MONITOR_TELEGRAM_CHAT_ID: '42', KALMED_MONITOR_HEARTBEAT_URL: `${base}/hc/abc`, ...env },
        stateDir: this.stateDir,
        artifactsDir: this.artifactsDir,
        log: (l) => logLines.push(l),
      });
    },
  };
}

test('healthy shop: no message, one heartbeat, no request to another host', async () => {
  const t = setup();
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.equal(fake.trackerHits, 0, 'third-party script must be blocked');
  assert.match(t.logLines.at(-1), /OK: Sklep testowy: PL OK .* \| EN OK /);
});

test('fatal in the mini-cart: one alarm, silence, reminder, recovery', async () => {
  const t = setup();
  fake.mode = 'fatal';
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /🔴 Sklep testowy: ścieżka zakupu nie działa/);
  assert.match(fake.messages[0], /PL: krok „mini-koszyk” – strona błędu krytycznego WordPressa \(HTTP 500\)/);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);
  assert.ok(readdirSync(t.artifactsDir).some((f) => f.endsWith('_sklep_PL.png')), 'a screenshot of the failure is kept');

  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1, 'no second message before the reminder time');

  assert.equal(await t.run({ reminderMinutes: 0 }), 1);
  assert.equal(fake.messages.length, 2);
  assert.match(fake.messages[1], /nadal awaria ścieżki zakupu/);

  fake.mode = 'ok';
  fake.pings.length = 0;
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 3);
  assert.match(fake.messages[2], /🟢 Sklep testowy: ścieżka zakupu znów działa/);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.equal(JSON.parse(readFileSync(join(t.stateDir, 'sklep.json'), 'utf8')).down, false);

  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 3, 'silence once the shop works');
});

test('server error right after the click on "add to cart" is reported at that step', async () => {
  const t = setup({ sites: [shop(onePL)] });
  fake.mode = 'post-fatal';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /PL: krok „dodanie do koszyka” – .*HTTP 500/);
});

test('button that no longer reacts (broken page scripts): alarm, although every page answers 200', async () => {
  const t = setup({ sites: [shop(onePL)], settings: { stepTimeoutSeconds: 2 } });
  fake.mode = 'dead-button';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /żaden produkt testowy nie trafił do koszyka; ostatni – produkt 1: kliknięcie „Dodaj do koszyka” nic nie dodało/);
});

test('checkout whose scripts did not start: alarm', async () => {
  const t = setup({ sites: [shop(onePL)], settings: { stepTimeoutSeconds: 2 } });
  fake.mode = 'checkout-scripts-dead';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /PL: krok „strona zamówienia” – strona zamówienia nie przeliczyła podsumowania/);
});

test('fatal while the checkout recalculates the order: alarm', async () => {
  const t = setup({ sites: [shop(onePL)] });
  fake.mode = 'review-fatal';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /PL: krok „strona zamówienia” – .*HTTP 500/);
});

test('firewall challenge is reported as a blocked monitor, not as a site failure', async () => {
  const t = setup();
  fake.mode = 'challenge';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /🟠 Sklep testowy: monitor został zablokowany/);
});

test('first test product out of stock or removed: the next one is used', async () => {
  for (const mode of ['first-out-of-stock', 'first-product-gone']) {
    fake.mode = mode;
    const t = setup();
    assert.equal(await t.run(), 0, mode);
    assert.deepEqual(fake.messages, [], mode);
  }
});

test('all test products refused: reported with the reason', async () => {
  const t = setup({ sites: [shop(onePL)] });
  fake.mode = 'first-out-of-stock';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /żaden produkt testowy nie trafił do koszyka; ostatni – produkt 1: sklep odmówił/);
});

test('two sites: only the broken one is reported, each keeps its own state', async () => {
  const t = setup({ sites: [shop(onePL), clinic()] });
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);

  fake.mode = 'contact-broken';
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /🔴 Strona testowa: strona nie działa/);
  assert.match(fake.messages[0], /PL: krok „strona \/kontakt\/” – strona niekompletna, brak: form\.wpcf7-form/);
  assert.equal(JSON.parse(readFileSync(join(t.stateDir, 'strona.json'), 'utf8')).down, true);
  assert.equal(JSON.parse(readFileSync(join(t.stateDir, 'sklep.json'), 'utf8')).down, false);
  assert.match(t.logLines.at(-1), /AWARIA: Sklep testowy: PL OK .* \|\| Strona testowa: PL BŁĄD/);

  fake.mode = 'ok';
  assert.equal(await t.run(), 0);
  assert.match(fake.messages.at(-1), /🟢 Strona testowa: strona znów działa/);
});

test('firewall pass header goes to the monitored site only', async () => {
  const t = setup({ sites: [shop(onePL)], env: { KALMED_MONITOR_HEADER_SECRET: 'pass-123' } });
  assert.equal(await t.run(), 0);
  assert.ok(fake.secretSeen.length > 0 && fake.secretSeen.every((v) => v === 'pass-123'));
  assert.equal(fake.trackerHits, 0);
});

test('alarm that Telegram refused is sent on the next pass; the token never reaches the log', async () => {
  const t = setup({ sites: [shop(onePL)] });
  fake.mode = 'fatal';
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.ok(!t.logLines.join('\n').includes(TOKEN));
});

test('recovery message that Telegram refused is sent on the next pass', async () => {
  const t = setup({ sites: [shop(onePL)] });
  fake.mode = 'fatal';
  await t.run();
  fake.mode = 'ok';
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 0);
  assert.match(fake.messages.at(-1), /znów działa/);
});

test('machine without internet: no alarm about the site and no heartbeat', async () => {
  const off = `http://127.0.0.1:${closedPort}`;
  const t = setup({ sites: [shop({ ...onePL, baseUrl: off })], settings: { controlUrl: `${off}/control` } });
  assert.equal(await t.run(), 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, []);
  assert.match(t.logLines.join('\n'), /MONITOR BEZ INTERNETU/);
});

test('site unreachable while the internet works: alarm', async () => {
  const t = setup({ sites: [shop({ ...onePL, baseUrl: `http://127.0.0.1:${closedPort}` })] });
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /błąd połączenia/);
  assert.ok(!existsSync(t.artifactsDir), 'no screenshot of a page that never loaded');
});

test('browser that does not start: exit code 2 and a failed heartbeat, no message about the sites', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'kalmed-monitor-'));
  const logLines = [];
  let asked = null;
  const code = await runMonitor({
    settings: { telegramApiBase: base, controlUrl: `${base}/control` },
    sites: [shop(onePL)],
    env: { KALMED_MONITOR_TELEGRAM_TOKEN: TOKEN, KALMED_MONITOR_TELEGRAM_CHAT_ID: '42', KALMED_MONITOR_HEARTBEAT_URL: `${base}/hc/abc` },
    stateDir: dir,
    log: (l) => logLines.push(l),
    launch: async (options) => { asked = options; throw new Error('browser executable is missing'); },
  });
  assert.equal(code, 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);
  assert.match(logLines.join('\n'), /MONITOR NIE URUCHOMIŁ PRZEGLĄDARKI/);
  assert.equal(asked.sandbox, true, 'the browser is asked for with its sandbox on');
});

// --- Time budget of a pass: where a timer kills the program after a fixed time, a slow site must
// --- end in a report, not in a killed program.

test('pass that runs out of its time budget: no alarm about the site, a failed heartbeat that says why, exit code 2', async () => {
  const t = setup({ settings: { stepTimeoutSeconds: 20, passBudgetSeconds: 8 } });
  fake.slowMs = 1500;
  assert.equal(await t.run(), 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);
  assert.match(fake.pingBodies[0], /PRZEJŚCIE NIEPEŁNE: zabrakło czasu w tym przejściu \(limit 8 s\)/);
  assert.match(t.logLines.at(-1), /PRZEJŚCIE NIEPEŁNE: Sklep testowy: PL NIE SPRAWDZONO \[[^\]]+\] zabrakło czasu w tym przejściu \(przerwane po \d+ s\) \| EN NIE SPRAWDZONO \[start\]/);
  assert.equal(JSON.parse(readFileSync(join(t.stateDir, 'sklep.json'), 'utf8')).down, false);
  assert.ok(!existsSync(t.artifactsDir), 'no screenshot of a check that was only cut short');
});

test('shop that was down and a pass that runs out of time: no "works again" until every check went through', async () => {
  const t = setup({ sites: [shop(onePL)], settings: { stepTimeoutSeconds: 20 } });
  fake.mode = 'fatal';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /Sprawdzone dwa razy w odstępie 0 s\./);

  fake.mode = 'ok';
  fake.slowMs = 1500;
  assert.equal(await t.run({ passBudgetSeconds: 6 }), 2);
  assert.equal(fake.messages.length, 1);
  assert.equal(JSON.parse(readFileSync(join(t.stateDir, 'sklep.json'), 'utf8')).down, true);

  fake.slowMs = 0;
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[1], /🟢 Sklep testowy: ścieżka zakupu znów działa/);
});

test('failure with no time left for the second look: the alarm says it was seen once', async () => {
  const t = setup({ sites: [shop(onePL)], settings: { retryDelaySeconds: 30, passBudgetSeconds: 20 } });
  fake.mode = 'fatal';
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /PL: krok „mini-koszyk” – strona błędu krytycznego WordPressa \(HTTP 500\)\nSprawdzone raz: na powtórkę zabrakło czasu w tym przejściu\./);
});

// --- Morning report: one message a day that says whether anything went wrong.

const at = (iso) => ({ clock: () => Date.parse(iso) });
const REPORT = { dailyReport: { time: '09:00', timeZone: 'UTC' } };

test('morning report: one message a day, from the first pass at or after the set time', async () => {
  const t = setup({ sites: [shop(onePL)], settings: REPORT });
  assert.equal(await t.run({}, at('2026-12-05T08:55:20Z')), 0);
  assert.deepEqual(fake.messages, [], 'nothing before the set time');

  assert.equal(await t.run({}, at('2026-12-05T09:05:20Z')), 0);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /^🟢 Raport poranny 05\.12, 09:05\n127\.0\.0\.1:\d+ – żadnych błędów \(sprawdzeń: 2\)$/);
  assert.match(t.logLines.at(-1), /raport poranny: wysłano/);

  assert.equal(await t.run({}, at('2026-12-05T09:15:20Z')), 0);
  assert.equal(fake.messages.length, 1, 'one report a day');

  assert.equal(await t.run({}, at('2026-12-06T09:05:20Z')), 0);
  assert.match(fake.messages[1], /^🟢 Raport poranny 06\.12, 09:05\n127\.0\.0\.1:\d+ – żadnych błędów \(sprawdzeń: 2\)$/);
});

test('morning report after a failure that is over, and during a failure that lasts', async () => {
  const t = setup({ sites: [shop(onePL)], settings: REPORT });
  await t.run({}, at('2026-12-05T09:05:20Z'));
  fake.mode = 'fatal';
  assert.equal(await t.run({}, at('2026-12-05T12:05:20Z')), 1);
  fake.mode = 'ok';
  assert.equal(await t.run({}, at('2026-12-05T12:15:20Z')), 0);
  fake.messages.length = 0;

  assert.equal(await t.run({}, at('2026-12-06T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟡 Raport poranny 06\.12, 09:05\n127\.0\.0\.1:\d+ – teraz działa; od poprzedniego raportu awarii: 1, nieudanych sprawdzeń: 1 z 3$/);

  fake.mode = 'fatal';
  assert.equal(await t.run({}, at('2026-12-06T10:05:20Z')), 1);
  assert.equal(await t.run({}, at('2026-12-07T09:05:20Z')), 1);
  assert.match(fake.messages.at(-1), /^🔴 Raport poranny 07\.12, 09:05\n127\.0\.0\.1:\d+ – AWARIA trwa od 06\.12, 10:05; nieudanych sprawdzeń: 2 z 2$/);
});

test('morning report that Telegram refused goes out with the next pass, the counts kept', async () => {
  const t = setup({ sites: [shop(onePL)], settings: REPORT });
  fake.telegramStatus = 500;
  assert.equal(await t.run({}, at('2026-12-05T09:05:20Z')), 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);
  fake.telegramStatus = 200;
  assert.equal(await t.run({}, at('2026-12-05T09:15:20Z')), 0);
  assert.match(fake.messages[0], /Raport poranny 05\.12, 09:15\n127\.0\.0\.1:\d+ – żadnych błędów \(sprawdzeń: 2\)$/);
});

test('morning report names the passes in which the monitor saw nothing', async () => {
  const t = setup({ sites: [shop(onePL)], settings: REPORT });
  assert.equal(await t.run({}, { ...at('2026-12-05T08:45:20Z'), launch: async () => { throw new Error('no browser'); } }), 2);
  assert.equal(await t.run({}, at('2026-12-05T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟡 Raport poranny 05\.12, 09:05\n127\.0\.0\.1:\d+ – żadnych błędów \(sprawdzeń: 1\)\nMonitor: przejść bez wyniku \(brak przeglądarki albo internetu\): 1$/);
  assert.throws(() => normalizeSite('_monitor', { baseUrl: 'https://example.test', type: 'pages', scenarios: [{ label: 'PL', pages: [{ path: '/' }] }] }), /may not start with "_"/);
});

test('site file with a mistake is refused with a clear reason', () => {
  assert.throws(() => normalizeSite('x', { baseUrl: 'https://example.test/', type: 'pages', scenarios: [] }), /baseUrl/);
  assert.throws(() => normalizeSite('x', { baseUrl: 'https://example.test', type: 'nope', scenarios: [] }), /unknown type/);
  assert.throws(() => normalizeSite('x', { baseUrl: 'https://example.test', type: 'woocommerce-purchase', scenarios: [{ label: 'PL' }] }), /productIds/);
  assert.throws(() => normalizeSite('x', { baseUrl: 'https://example.test', type: 'pages', scenarios: [{ label: 'PL', pages: [{ path: '/', fresh: 'yes' }] }] }), /page \/: fresh must be true or false/);
});

// --- A page asked for past the page cache of the site.

test('page marked fresh: asked under a new address in every look, so a site broken behind its page cache is seen', async () => {
  const scenarios = (fresh) => [{ label: 'PL', pages: [{ path: '/', expect: ['header#top'] }, { path: '/kontakt/', expect: ['form.wpcf7-form'], ...(fresh ? { fresh: true } : {}) }] }];
  fake.mode = 'broken-behind-cache';

  // Without the option the stored copy answers and the failure stays hidden.
  const plain = setup({ sites: [clinic({ scenarios: scenarios(false) })] });
  assert.equal(await plain.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.contactSeen, ['/kontakt/']);

  fake.contactSeen = [];
  const t = setup({ sites: [clinic({ scenarios: scenarios(true) })] });
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /🔴 Strona testowa: strona nie działa/);
  assert.match(fake.messages[0], /PL: krok „strona \/kontakt\/ \(bez cache\)” – strona błędu krytycznego WordPressa \(HTTP 500\)/);
  // The first look and the second one: two addresses, both new.
  assert.equal(fake.contactSeen.length, 2);
  for (const seen of fake.contactSeen) assert.match(seen, /^\/kontakt\/\?kalmon=[a-z0-9]+$/);
  assert.notEqual(fake.contactSeen[0], fake.contactSeen[1]);

  fake.mode = 'ok';
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[1], /🟢 Strona testowa: strona znów działa/);
});

test('fresh address keeps the query and the fragment of the page', () => {
  assert.match(freshAddress('https://example.test/kontakt/'), /^https:\/\/example\.test\/kontakt\/\?kalmon=[a-z0-9]+$/);
  assert.match(freshAddress('https://example.test/?lang=en'), /^https:\/\/example\.test\/\?lang=en&kalmon=[a-z0-9]+$/);
  assert.match(freshAddress('https://example.test/cennik/#badania'), /^https:\/\/example\.test\/cennik\/\?kalmon=[a-z0-9]+#badania$/);
  assert.notEqual(freshAddress('https://example.test/'), freshAddress('https://example.test/'));
});

// --- Styling: the page answers, but is shown without (part of) its look.

test('stylesheet of the site answers 404: alarm about the look, reminder, recovery', async () => {
  const t = setup({ sites: [shop(onePL)] });
  fake.mode = 'css-404';
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /🔴 Sklep testowy: strona wyświetla się bez stylu albo ze zepsutym stylem/);
  assert.match(fake.messages[0], /PL: krok „strona produktu” – arkusz stylów nie wczytał się: \/style\.css \(HTTP 404\)/);
  assert.ok(readdirSync(t.artifactsDir).some((f) => f.endsWith('_sklep_PL.png')), 'a screenshot of the unstyled page is kept');

  assert.equal(await t.run({ reminderMinutes: 0 }), 1);
  assert.match(fake.messages[1], /nadal zepsuty wygląd strony/);

  fake.mode = 'ok';
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[2], /🟢 Sklep testowy: strona znów wygląda poprawnie/);
});

test('an HTML page served in place of the stylesheet: alarm', async () => {
  const t = setup({ sites: [shop(onePL)], settings: { stepTimeoutSeconds: 2 } });
  fake.mode = 'css-html';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /PL: krok „strona produktu” – strona nie ma żadnych stylów/);
});

test('page printed without any stylesheet, and a stylesheet that came back empty: alarm', async () => {
  for (const mode of ['no-css', 'css-empty']) {
    fake.mode = mode;
    fake.messages.length = 0;
    const t = setup({ sites: [shop(onePL)] });
    assert.equal(await t.run(), 1, mode);
    assert.match(fake.messages[0], /PL: krok „strona produktu” – strona nie ma żadnych stylów/, mode);
  }
});

test('style check switched off in the site file: an unstyled page is not reported', async () => {
  const t = setup({ sites: [shop({ ...onePL, style: { enabled: false } })] });
  fake.mode = 'no-css';
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
});

test('fewer CSS rules than the site file expects: alarm', async () => {
  const t = setup({ sites: [shop({ ...onePL, style: { minRules: 3 } })] });
  assert.equal(await t.run(), 0);
  fake.mode = 'css-changed';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /strona ma za mało stylów \(1 reguł, oczekiwane co najmniej 3\)/);
});

test('style rules of the site file and of one page: an element that looks different is reported', async () => {
  const sites = [clinic({
    style: { checks: [{ selector: 'header#top', property: 'display', equals: 'flex' }] },
    scenarios: [{ label: 'PL', pages: [
      { path: '/', expect: ['header#top'] },
      { path: '/kontakt/', expect: ['form.wpcf7-form'], style: { checks: [{ selector: 'form.wpcf7-form', property: 'display', not: 'none' }] } },
    ] }],
  })];
  const t = setup({ sites });
  const first = await t.run();
  assert.equal(first, 0, fake.messages.join(' / '));
  assert.deepEqual(fake.messages, []);
  // The home page takes one stylesheet from another host: blocked, never fetched, named in the log.
  assert.equal(fake.trackerHits, 0);
  assert.match(t.logLines.at(-1), /arkusze stylów z innych adresów, niesprawdzane: 127\.0\.0\.1:\d+/);

  fake.mode = 'css-changed';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /🔴 Strona testowa: strona wyświetla się bez stylu albo ze zepsutym stylem/);
  assert.match(fake.messages[0], /PL: krok „strona \/” – element „header#top” wygląda inaczej niż powinien: display = block, oczekiwane: flex/);
});

test('style rule for an element that is not on the page: reported', async () => {
  const t = setup({ sites: [clinic({ style: { checks: [{ selector: 'nav.menu', property: 'display', not: 'none' }] } })] });
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /brak elementu „nav\.menu”, którego wygląd miał być sprawdzony/);
});

test('a second stylesheet that is missing: alarm, unless the site file lists it in style.ignore', async () => {
  fake.extraCss = true;
  const t = setup({ sites: [shop(onePL)] });
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /arkusz stylów nie wczytał się: \/extra\.css \(HTTP 404\)/);

  fake.messages.length = 0;
  const quiet = setup({ sites: [shop({ ...onePL, style: { ignore: ['/extra.css'] } })] });
  assert.equal(await quiet.run(), 0);
  assert.deepEqual(fake.messages, []);
});

test('style block with a mistake is refused with a clear reason', () => {
  const site = (style, page = {}) => ({ baseUrl: 'https://example.test', type: 'pages', style, scenarios: [{ label: 'PL', pages: [{ path: '/', ...page }] }] });
  assert.throws(() => normalizeSite('x', site({ checks: [{ selector: 'a' }] })), /every style check needs selector, property and one of/);
  assert.throws(() => normalizeSite('x', site({ minRules: 'dużo' })), /minRules/);
  assert.throws(() => normalizeSite('x', site(undefined, { style: { ignore: 'x' } })), /page \/: style\.ignore/);
});

// --- Mail: the status address of the KAL-Med Mail plugin, for sites whose file has a "mail" block.

const MAIL = { mail: { tokenEnv: 'KALMED_MONITOR_MAIL_TOKEN_SKLEP' } };
const mailSetup = ({ settings = {}, env = { KALMED_MONITOR_MAIL_TOKEN_SKLEP: MAIL_TOKEN } } = {}) => setup({
  sites: [shop({ ...onePL, ...MAIL })], env, settings: { mailRead: { timeoutMs: 2000, retryDelayMs: 10 }, ...settings },
});
const later = (minutes) => ({ clock: () => Date.now() + minutes * 60000 });

test('mail that works: nothing is sent, the log says so, the token travels in a header and never reaches the log', async () => {
  const t = mailSetup();
  fake.mail = {};
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.match(t.logLines.at(-1), /OK: Sklep testowy: PL OK .* \|\| poczta Sklep testowy: wysyłka włączona, w kolejce 0, utracone w 24 godz\. 0, kontrola OK \| sygnał życia: wysłany$/);
  assert.equal(fake.mailSeen.length, 1);
  assert.equal(fake.mailSeen[0].token, MAIL_TOKEN);
  assert.match(fake.mailSeen[0].query, /^\?nc=\w+$/);
  assert.match(fake.mailSeen[0].agent, /KalmedMonitor/);
  assert.match(fake.pingBodies[0], /poczta Sklep testowy: wysyłka włączona/);

  assert.equal(await t.run(), 0);
  assert.notEqual(fake.mailSeen[1].query, fake.mailSeen[0].query, 'a new address every pass, so no cache can answer');
  assert.ok(!t.logLines.join('\n').includes(MAIL_TOKEN));
});

test('site without a mail block: its status address is never asked', async () => {
  const t = setup({ sites: [shop(onePL)] });
  fake.mail = {};
  assert.equal(await t.run(), 0);
  assert.equal(fake.mailSeen.length, 0);
  assert.doesNotMatch(t.logLines.at(-1), /poczta/);
});

test('messages waiting for over an hour: alarm, silence, reminder after two hours, recovery', async () => {
  const t = mailSetup();
  fake.mail = { waiting: 2, oldestAgo: 600 };
  assert.equal(await t.run(), 0, 'ten minutes in the queue is the plugin retrying, not news');
  assert.deepEqual(fake.messages, []);

  fake.mail = { waiting: 3, oldestAgo: 4000 };
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /^🔴 Sklep testowy: poczta – Microsoft 365 nie przyjmuje wiadomości: czeka 3, najstarsza od \d\d\.\d\d, \d\d:\d\d \(67 min\)\.\nGodzina: /);
  assert.equal(fake.pings.at(-1), '/hc/abc/fail');
  assert.match(t.logLines.at(-1), /KŁOPOT Z POCZTĄ: Sklep testowy: PL OK .* \|\| poczta Sklep testowy: KŁOPOT: Microsoft 365 nie przyjmuje/);

  assert.equal(await t.run({}, later(30)), 1);
  assert.equal(fake.messages.length, 1, 'no reminder after half an hour');
  assert.equal(await t.run({}, later(121)), 1);
  assert.match(fake.messages[1], /^🔴 Sklep testowy: poczta nadal – Microsoft 365 nie przyjmuje wiadomości.*\nOd \d\d\.\d\d, \d\d:\d\d \(2 godz\. 1 min\)\.$/);

  fake.mail = {};
  assert.equal(await t.run({}, later(130)), 0);
  assert.match(fake.messages[2], /^🟢 Sklep testowy: poczta znów działa\. Kłopot trwał ok\. 2 godz\. 10 min/);
  assert.equal(await t.run({}, later(140)), 0);
  assert.equal(fake.messages.length, 3);
});

test('a lost message is told once; the next lost one is told again', async () => {
  const t = mailSetup();
  const lostAt = Math.floor(Date.now() / 1000) - 120;
  fake.mail = { lost24: 1, lostAt };
  assert.equal(await t.run(), 0, 'an event, not a lasting failure');
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /^🔴 Sklep testowy: poczta – wiadomość nie została wysłana i przepadła \(ostatnia \d\d\.\d\d, \d\d:\d\d; w ostatnich 24 godz\.: 1\)/);
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 1);

  fake.mail = { lost24: 2, lostAt: lostAt + 100 };
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[1], /w ostatnich 24 godz\.: 2/);
});

test('alarm about a lost message that Telegram refused is sent with the next pass', async () => {
  const t = mailSetup();
  fake.mail = { lost24: 1, lostAt: Math.floor(Date.now() / 1000) - 60 };
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  assert.deepEqual(fake.messages, []);
  assert.match(t.logLines.at(-1), /poczta Sklep testowy: .* \| Telegram: NIE WYSŁANO/);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 1);
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 1);
});

test('mail problem and recovery that Telegram refused are sent with the next pass', async () => {
  const t = mailSetup();
  fake.mail = { sending: false, switchedOn: false };
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /poczta nadal – wysyłka przez Microsoft 365 jest wyłączona/);

  fake.mail = {};
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[1], /poczta znów działa/);
  assert.equal(fake.messages.length, 2);
});

test('sending through Microsoft 365 switched off or incomplete on the site: alarm at once', async () => {
  let t = mailSetup();
  fake.mail = { sending: false, switchedOn: false };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /poczta – wysyłka przez Microsoft 365 jest wyłączona; poczta idzie zwykłą drogą serwera\./);

  fake.messages.length = 0;
  t = mailSetup();
  fake.mail = { sending: false, switchedOn: true };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /włączona, ale ustawienia są niepełne/);
});

test('hourly self-check of the plugin: a refusal is told at once, no answer after the second failure, a check that stopped too', async () => {
  let t = mailSetup();
  fake.mail = { checkOk: false, checkStatus: 401, checkFailures: 1 };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /poczta – Microsoft nie wydaje stronie tokenu \(HTTP 401; nieudanych kontroli z rzędu: 1\)/);

  fake.messages.length = 0;
  t = mailSetup();
  fake.mail = { checkOk: false, checkStatus: 0, checkFailures: 1 };
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  fake.mail = { checkOk: false, checkStatus: 0, checkFailures: 2 };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /Microsoft nie wydaje stronie tokenu \(brak odpowiedzi; nieudanych kontroli z rzędu: 2\)/);

  fake.messages.length = 0;
  t = mailSetup();
  fake.mail = { checkAgo: 4 * 3600 };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /kontrola połączenia co godzinę nie wykonała się od \d\d\.\d\d, \d\d:\d\d \(WP-Cron strony nie działa\?\)/);

  fake.messages.length = 0;
  t = mailSetup();
  fake.mail = { checkAgo: null, checkOk: null };
  assert.equal(await t.run(), 0, 'a check that has not run yet is given time');
  assert.equal(await t.run({}, later(151)), 1);
  assert.match(fake.messages[0], /nie wykonała się ani razu/);
});

test('status address that cannot be read: told after the third pass in a row, then recovery', async () => {
  const t = mailSetup();
  fake.mail = { status: 503 };
  assert.equal(await t.run(), 0);
  assert.equal(fake.mailSeen.length, 2, 'a server error is asked about twice in one pass');
  assert.match(t.logLines.at(-1), /poczta Sklep testowy: stan nieodczytany \(HTTP 503\), z rzędu: 1/);
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /poczta – monitor nie może odczytać stanu poczty \(HTTP 503\); przejść z rzędu: 3\./);

  fake.mail = {};
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[1], /poczta znów działa/);
});

test('plugin switched off on the site (404), a wrong token (403) and a missing token: reported as unreadable, the token stays out of the log', async () => {
  let t = mailSetup();
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(HTTP 404\)/);
  assert.equal(fake.mailSeen.length, 1, 'a refusal is not asked about twice');

  t = mailSetup({ env: { KALMED_MONITOR_MAIL_TOKEN_SKLEP: 'WRONG-TOKEN-789' } });
  fake.mail = {};
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(HTTP 403\)/);
  assert.ok(!t.logLines.join('\n').includes('WRONG-TOKEN-789'));

  fake.mailSeen.length = 0;
  t = mailSetup({ env: {} });
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(brak tokenu na maszynie monitora \(zmienna KALMED_MONITOR_MAIL_TOKEN_SKLEP\)\)/);
  assert.equal(fake.mailSeen.length, 0);

  t = mailSetup();
  fake.mail = { status: 200, text: '<html>strona logowania</html>' };
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(odpowiedź nie jest w formacie JSON\)/);
  fake.mail = { status: 200, text: '{"plugin":"9.9"}' };
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(odpowiedź w nieznanym układzie\), z rzędu: 2/);
});

test('broken shop: its mail is not judged, only the shop is reported', async () => {
  const t = mailSetup();
  fake.mode = 'fatal';
  for (let i = 0; i < 4; i++) assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.doesNotMatch(fake.messages[0], /poczta/);
  assert.match(t.logLines.at(-1), /poczta Sklep testowy: nie oceniana \(strona nie działa\)/);
});

test('morning report has its own line for the mail', async () => {
  const t = mailSetup({ settings: REPORT });
  fake.mail = {};
  assert.equal(await t.run({}, at('2026-12-05T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟢 Raport poranny 05\.12, 09:05\n127\.0\.0\.1:\d+ – żadnych błędów \(sprawdzeń: 1\)\nPoczta 127\.0\.0\.1:\d+ – działa: ostatnia wiadomość przyjęta 05\.12, 09:00; w kolejce: 0; utraconych w ostatnich 24 godz\.: 0; kontrola połączenia 05\.12, 08:55: OK$/);

  // A day with a lost message and an application secret about to expire.
  fake.mail = { lost24: 1, lostAt: Math.floor(Date.now() / 1000) - 3600, secretDays: 10 };
  assert.equal(await t.run({}, at('2026-12-06T09:05:20Z')), 0);
  assert.match(fake.messages[1], /przepadła/);
  assert.match(fake.messages[2], /^🟡 Raport poranny 06\.12, 09:05\n.*\nPoczta 127\.0\.0\.1:\d+ – uwaga: ostatnia wiadomość przyjęta 06\.12, 09:00; w kolejce: 0; utraconych w ostatnich 24 godz\.: 1; kontrola połączenia 06\.12, 08:55: OK; hasło aplikacji w Microsoft Entra wygasa za 10 dni$/);

  // A problem that lasts, and one that is over.
  fake.mail = { sending: false, switchedOn: false };
  assert.equal(await t.run({}, at('2026-12-06T22:05:20Z')), 1);
  assert.equal(await t.run({}, at('2026-12-07T09:05:20Z')), 1);
  assert.match(fake.messages.at(-1), /^🔴 Raport poranny 07\.12, 09:05\n.*\nPoczta 127\.0\.0\.1:\d+ – KŁOPOT trwa od 06\.12, 22:05: wysyłka przez Microsoft 365 jest wyłączona; poczta idzie zwykłą drogą serwera$/);
  fake.mail = {};
  assert.equal(await t.run({}, at('2026-12-07T10:05:20Z')), 0);
  // A problem that began and ended between two reports is counted in the next one.
  fake.mail = { sending: false, switchedOn: true };
  assert.equal(await t.run({}, at('2026-12-07T12:05:20Z')), 1);
  fake.mail = {};
  assert.equal(await t.run({}, at('2026-12-07T13:05:20Z')), 0);
  assert.equal(await t.run({}, at('2026-12-08T09:05:20Z')), 0);
  assert.match(fake.messages.at(-1), /^🟡 Raport poranny 08\.12, 09:05\n.*\nPoczta 127\.0\.0\.1:\d+ – uwaga: .*; kłopotów od poprzedniego raportu: 1$/);
  assert.equal(await t.run({}, at('2026-12-09T09:05:20Z')), 0);
  assert.match(fake.messages.at(-1), /^🟢 Raport poranny 09\.12, 09:05\n.*\nPoczta 127\.0\.0\.1:\d+ – działa: /);
});

test('morning report when the mail status was never read', async () => {
  const t = mailSetup({ settings: REPORT });
  assert.equal(await t.run({}, at('2026-12-05T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟡 Raport poranny 05\.12, 09:05\n.*\nPoczta 127\.0\.0\.1:\d+ – stanu nie udało się odczytać \(HTTP 404\)$/);
});

test('site whose mail is not the WordPress plugin: its own wording in the alarms, the same layout of the status', async () => {
  const wording = { off: 'poczta aplikacji nie jest ustawiona', incomplete: 'ustawienia poczty aplikacji są niepełne; e-maile nie wychodzą', where: 'ustawienia aplikacji', lostWhere: 'dziennik wysyłek aplikacji' };
  const own = () => setup({
    sites: [shop({ ...onePL, mail: { tokenEnv: 'KALMED_MONITOR_MAIL_TOKEN_SKLEP', wording } })],
    env: { KALMED_MONITOR_MAIL_TOKEN_SKLEP: MAIL_TOKEN }, settings: { mailRead: { timeoutMs: 2000, retryDelayMs: 10 } },
  });
  let t = own();
  fake.mail = { sending: false, switchedOn: true };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /poczta – ustawienia poczty aplikacji są niepełne; e-maile nie wychodzą\./);
  assert.doesNotMatch(fake.messages[0], /zwykłą drogą serwera/);

  fake.messages.length = 0;
  t = own();
  fake.mail = { sending: false, switchedOn: false };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /poczta – poczta aplikacji nie jest ustawiona\./);

  fake.messages.length = 0;
  t = own();
  fake.mail = { checkOk: false, checkStatus: 401, checkFailures: 1 };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /Microsoft nie wydaje stronie tokenu \(HTTP 401; nieudanych kontroli z rzędu: 1\)\. Powód: ustawienia aplikacji\./);

  fake.messages.length = 0;
  t = own();
  fake.mail = { lost24: 1, lostAgo: 60 };
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[0], /wiadomość nie została wysłana i przepadła .* Szczegóły: dziennik wysyłek aplikacji\.$/);
});

test('mail block with a mistake is refused with a clear reason', () => {
  const site = (mail) => ({ baseUrl: 'https://example.test', type: 'pages', mail, scenarios: [{ label: 'PL', pages: [{ path: '/' }] }] });
  assert.throws(() => normalizeSite('x', site({})), /mail\.tokenEnv/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'the-token-itself' })), /mail\.tokenEnv/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', statusPath: 'wp-json/x' })), /mail\.statusPath/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', queueAlarmMinutes: 0 })), /mail\.queueAlarmMinutes/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', wording: 'tekst' })), /mail\.wording must be an object/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', wording: { nieznane: 'tekst' } })), /mail\.wording\.nieznane/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', wording: { off: '' } })), /mail\.wording\.off/);
  assert.equal(normalizeSite('x', site({ tokenEnv: 'KALMED_MONITOR_MAIL_TOKEN_X' })).mail.tokenEnv, 'KALMED_MONITOR_MAIL_TOKEN_X');
});

// --- Online booking of the EHR app: walked up to the form with the attendee's details, never further.

const ehr = (sc = {}, overrides = {}) => normalizeSite('ehr', {
  name: 'EHR testowy', baseUrl: base, type: 'online-booking', scenarios: [{ label: 'rezerwacja', ...sc }], ...overrides,
});
const bookingSetup = (sc) => setup({ sites: [ehr(sc)] });

test('online booking that works: walked to the details form, nothing typed, the code never asked for', async () => {
  const t = bookingSetup();
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.match(t.logLines.at(-1), /OK: EHR testowy: rezerwacja OK /);
  assert.deepEqual(fake.bookingSeen, ['start', 'a:m0'], 'one visit of the page and one calendar request');
  assert.equal(fake.otpSeen, 0, 'the verification code must never be asked for');
  assert.equal(fake.trackerHits, 0, 'the human check comes from another host and stays blocked');
});

test('online booking: a specialist without a free time is skipped, the next month and the next specialist are looked at', async () => {
  let t = bookingSetup();
  fake.booking = { free: { a: [0, 2] } };
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.bookingSeen, ['start', 'a:m0', 'a:m1'], 'the free day is in the second month');

  fake.bookingSeen.length = 0;
  t = bookingSetup();
  fake.booking = { free: { a: [0, 0] } };
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.bookingSeen, ['start', 'a:m0', 'a:m1', 'start', 'b:m0'], 'the second specialist has no mode to choose and a free day');
  assert.deepEqual(fake.messages, []);
});

test('online booking of one named clinic: only its specialists are tried; a clinic that is gone is an alarm', async () => {
  // "Laboratory" is the second clinic of the page; its first specialist (b) has no mode to choose.
  let t = bookingSetup({ clinic: 'laboratory' });
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.bookingSeen, ['start', 'b:m0'], 'the first clinic and its specialist a are never asked for');
  assert.equal(fake.otpSeen, 0);

  // By id, and with no free time there: the other clinic is not a way out.
  fake.bookingSeen.length = 0;
  t = bookingSetup({ clinic: 'k2' });
  fake.booking = { free: { b: [0, 0] } };
  assert.equal(await t.run(), 1);
  // The failed walk is repeated once before the alarm, so the same requests are seen twice.
  assert.deepEqual(fake.bookingSeen.slice(0, 4), ['start', 'b:m0', 'b:m1', 'start'], 'two months of b, then the page again for c, who has no service');
  assert.ok(!fake.bookingSeen.some((x) => x.startsWith('a:')), 'specialist a has free days but belongs to the other clinic only');
  assert.match(fake.messages[0], /brak wolnego terminu: sprawdzono specjalistów: 1, miesięcy kalendarza: 2 \(bez usługi do rezerwacji: 1\)/);

  fake.messages.length = 0;
  t = bookingSetup({ clinic: 'Radiology' });
  fake.booking = null;
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /rezerwacja: krok „strona rezerwacji” – rezerwacja nie ma przychodni „Radiology” \(wyłączona albo zmieniona nazwa\)/);

  fake.messages.length = 0;
  t = bookingSetup({ clinic: 'GP' });
  fake.booking = { clinics: [{ id: 'k1', name: 'GP', practitionerIds: ['zz'] }, BOOKING_CLINICS[1]] };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /przychodnia „GP” nie ma specjalisty z włączoną rezerwacją online/);
});

test('online booking of a clinic with several services per booking: one service is ticked and "Continue" opens the calendar', async () => {
  // The second clinic lets a patient choose several services; the first one keeps one service per booking.
  const clinics = [BOOKING_CLINICS[0], { ...BOOKING_CLINICS[1], allowMultipleServices: true }];
  let t = bookingSetup({ clinic: 'Laboratory' });
  fake.booking = { clinics };
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.match(t.logLines.at(-1), /OK: EHR testowy: rezerwacja OK /);
  assert.deepEqual(fake.bookingSeen, ['start', 'b:m0'], 'the calendar is asked for once, after "Continue"');
  assert.equal(fake.otpSeen, 0, 'the verification code must never be asked for');

  // All clinics in the order of the page: the first one opens the calendar at the click on the service, as before.
  fake.bookingSeen.length = 0;
  t = bookingSetup();
  fake.booking = { clinics };
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.bookingSeen, ['start', 'a:m0']);

  // "Continue" that stays inactive after a service is ticked: patients cannot get to the calendar.
  fake.bookingSeen.length = 0;
  t = setup({ sites: [ehr({ clinic: 'Laboratory' })], settings: { stepTimeoutSeconds: 2 } });
  fake.booking = { clinics, deadContinue: true };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /🔴 EHR testowy: rezerwacja online nie działa/);
  assert.match(fake.messages[0], /rezerwacja: krok „wybór usługi” – po zaznaczeniu usługi przycisk „Continue” jest nieczynny/);
  assert.ok(!fake.bookingSeen.some((x) => x.startsWith('b:')), 'no calendar request without "Continue"');
});

test('online booking with no free time at all: alarm that says how much was looked at, unless the site file accepts it', async () => {
  let t = bookingSetup();
  fake.booking = { free: { a: [0, 0], b: [0, 0] } };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /🔴 EHR testowy: rezerwacja online nie działa/);
  assert.match(fake.messages[0], /rezerwacja: krok „kalendarz” – brak wolnego terminu: sprawdzono specjalistów: 2, miesięcy kalendarza: 2 \(bez usługi do rezerwacji: 1\)/);

  fake.messages.length = 0;
  t = bookingSetup({ maxPractitioners: 1, months: 1 });
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /brak wolnego terminu: sprawdzono specjalistów: 1, miesięcy kalendarza: 1$/m);

  fake.messages.length = 0;
  t = bookingSetup({ noFreeSlot: 'ok' });
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);

  // Back to normal after an alarm: one message that the booking works again.
  t = bookingSetup();
  fake.booking = { free: { a: [0, 0], b: [0, 0] } };
  assert.equal(await t.run(), 1);
  fake.booking = null;
  assert.equal(await t.run(), 0);
  assert.match(fake.messages.at(-1), /🟢 EHR testowy: rezerwacja online znów działa/);
});

test('online booking whose data or calendar answers with an error, or whose page scripts are dead: alarm at that step', async () => {
  let t = bookingSetup();
  fake.booking = { startStatus: 500 };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /krok „strona rezerwacji” – lista przychodni i specjalistów: błąd serwera \(HTTP 500\)/);

  fake.messages.length = 0;
  t = bookingSetup();
  fake.booking = { calendarStatus: 500 };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /krok „kalendarz” – terminy specjalisty: błąd serwera \(HTTP 500\)/);

  fake.messages.length = 0;
  t = bookingSetup();
  fake.booking = { calendarStatus: 404 };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /krok „kalendarz” – terminy specjalisty: HTTP 404/);

  fake.messages.length = 0;
  t = setup({ sites: [ehr()], settings: { stepTimeoutSeconds: 2 } });
  fake.booking = { deadScripts: true };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /krok „strona rezerwacji” – strona nie pobrała danych \(lista przychodni i specjalistów\)/);
});

test('online booking with nobody to book: no clinic, no specialist, no service', async () => {
  let t = bookingSetup();
  fake.booking = { clinics: [] };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /rezerwacja nie ma żadnej przychodni do wyboru/);

  fake.messages.length = 0;
  t = bookingSetup();
  fake.booking = { clinics: [{ id: 'k', name: 'GP', practitionerIds: ['zz'] }] };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /żadna przychodnia nie ma specjalisty z włączoną rezerwacją online/);

  fake.messages.length = 0;
  t = bookingSetup();
  fake.booking = { clinics: [{ id: 'k', name: 'Laboratory', practitionerIds: ['c'] }] };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /żaden z 1 sprawdzonych specjalistów nie ma usługi do rezerwacji online/);
});

test('online booking whose details form is missing, or whose code button works on an empty form: alarm; the button is never pressed', async () => {
  let t = setup({ sites: [ehr()], settings: { stepTimeoutSeconds: 2 } });
  fake.booking = { noDetails: true };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /krok „dane pacjenta” – strona nie pokazała: formularza z danymi pacjenta/);
  assert.ok(readdirSync(t.artifactsDir).some((f) => f.endsWith('_ehr_rezerwacja.png')), 'a screenshot of the failure is kept');

  fake.messages.length = 0;
  t = bookingSetup();
  fake.booking = { sendEnabled: true };
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /krok „dane pacjenta” – przycisk wysyłki kodu jest czynny przy pustym formularzu/);
  assert.equal(fake.otpSeen, 0, 'even a working button is never pressed');
});

test('online booking and the mail of the same app: both in one pass and in the morning report', async () => {
  const t = setup({
    sites: [ehr({}, { mail: { tokenEnv: 'KALMED_MONITOR_MAIL_TOKEN_EHR', statusPath: '/wp-json/kalmed-mail/v1/status' } })],
    env: { KALMED_MONITOR_MAIL_TOKEN_EHR: MAIL_TOKEN },
    settings: { mailRead: { timeoutMs: 2000, retryDelayMs: 10 }, dailyReport: { time: '09:00', timeZone: 'Europe/London' } },
  });
  fake.mail = {};
  assert.equal(await t.run({}, at('2026-12-16T09:05:00Z')), 0);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /^🟢 Raport poranny 16\.12, 09:05\n127\.0\.0\.1:\d+ – żadnych błędów \(sprawdzeń: 1\)\nPoczta 127\.0\.0\.1:\d+ – działa: /);
});

test('online-booking scenario with a mistake is refused with a clear reason', () => {
  const site = (sc) => ({ baseUrl: 'https://example.test', type: 'online-booking', scenarios: [{ label: 'rezerwacja', ...sc }] });
  assert.throws(() => normalizeSite('x', site({ path: 'booking' })), /path must start with \//);
  assert.throws(() => normalizeSite('x', site({ maxPractitioners: 0 })), /maxPractitioners/);
  assert.throws(() => normalizeSite('x', site({ months: 2.5 })), /months/);
  assert.throws(() => normalizeSite('x', site({ noFreeSlot: 'maybe' })), /noFreeSlot/);
  assert.throws(() => normalizeSite('x', site({ clinic: '  ' })), /clinic must be/);
  assert.throws(() => normalizeSite('x', site({ clinic: 3 })), /clinic must be/);
  assert.throws(() => normalizeSite('x', site({ selectors: { nieznany: 'button' } })), /selector "nieznany"/);
  assert.equal(normalizeSite('x', site({ maxPractitioners: 3, selectors: { clinic: '.clinic' } })).scenarios[0].maxPractitioners, 3);
});

// --- WordPress: a new release that waits for the host's own update, and a version that changed,
//     for sites whose file has a "wordpress" block.

const WP_SITE = { wordpress: { autoUpdateHours: 72 } };
const wpSetup = ({ site = WP_SITE, settings = {}, env = {} } = {}) => setup({
  sites: [shop({ ...onePL, ...site })],
  env,
  settings: {
    timeZone: 'UTC',
    wordpress: { apiUrl: `${base}/wp-org/version-check`, releaseUrl: `${base}/wp-org/release/wordpress-{version}.zip`, timeoutMs: 2000 },
    ...settings,
  },
});
const siteState = (t) => JSON.parse(readFileSync(join(t.stateDir, 'sklep.json'), 'utf8'));
const asked = (what) => fake.wpSeen.filter((s) => s.what === what);

test('WordPress up to date: nothing is sent, the log says so; wordpress.org is asked once an hour and learns nothing about the site', async () => {
  const t = wpSetup({ env: { KALMED_MONITOR_HEADER_SECRET: 's3cret' } });
  fake.wp = { installed: '7.1.5', latest: '7.1.5', released: '2026-11-18T16:35:02Z' };
  assert.equal(await t.run({}, at('2026-12-08T10:05:20Z')), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.match(t.logLines.at(-1), /OK: Sklep testowy: PL OK .* \|\| WordPress Sklep testowy: 7\.1\.5, aktualny \| sygnał życia: wysłany$/);
  assert.match(fake.pingBodies[0], /WordPress Sklep testowy: 7\.1\.5, aktualny/);
  assert.equal(siteState(t).wordpress.installed, '7.1.5');

  assert.equal(await t.run({}, at('2026-12-08T10:15:20Z')), 0);
  assert.equal(asked('api').length, 1, 'not asked again within the hour');
  assert.equal(await t.run({}, at('2026-12-08T11:05:20Z')), 0);
  assert.equal(asked('api').length, 2, 'asked again after an hour');
  assert.equal(asked('release').length, 1, 'the release date is read once');
  assert.equal(asked('release')[0].method, 'HEAD');
  for (const seen of asked('api')) {
    assert.doesNotMatch(seen.agent, /kalmed/i, 'no user agent of the monitor');
    assert.equal(seen.secret, '', 'the firewall pass header stays with the monitored site');
    assert.equal(seen.query, '');
  }
  assert.deepEqual(fake.messages, []);
});

test('new minor release: told once with the date the host installs it, a line in the morning report, then the update itself', async () => {
  const t = wpSetup({ settings: REPORT });
  fake.wp = { installed: '7.1.5', latest: '7.1.5', released: '2026-11-18T16:35:02Z' };
  assert.equal(await t.run({}, at('2026-12-08T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟢 Raport poranny 08\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – 7\.1\.5, aktualny$/);
  fake.messages.length = 0;

  fake.wp = { installed: '7.1.5', latest: '7.1.6', released: '2026-12-08T14:00:00Z' };
  assert.equal(await t.run({}, at('2026-12-08T15:05:20Z')), 0, 'news, not a failure');
  assert.deepEqual(fake.messages, [
    '🔵 Sklep testowy: wyszedł WordPress 7.1.6 – wydanie poprawkowe (na stronie jest 7.1.5).\nWydany: 08.12, 14:00.\nHosting wgra go sam ok. 11.12, 14:00 (72 godz. po wydaniu). Do tego czasu: test na kopii lokalnej.',
  ]);
  assert.equal(fake.pings.at(-1), '/hc/abc', 'the heartbeat stays good');
  assert.match(t.logLines.at(-1), /^\S+ OK: .* \|\| WordPress Sklep testowy: 7\.1\.5, czeka 7\.1\.6 \(hosting: ok\. 11\.12, 14:00\) \| Telegram: wysłano \| sygnał życia: wysłany$/);

  assert.equal(await t.run({}, at('2026-12-08T16:05:20Z')), 0);
  assert.equal(fake.messages.length, 1, 'told once');

  assert.equal(await t.run({}, at('2026-12-09T09:05:20Z')), 0);
  assert.match(fake.messages[1], /^🟡 Raport poranny 09\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – czeka wydanie poprawkowe 7\.1\.6 \(na stronie 7\.1\.5\); hosting wgra je sam ok\. 11\.12, 14:00$/);

  // The host installs the release.
  fake.wp.installed = '7.1.6';
  assert.equal(await t.run({}, at('2026-12-10T14:35:20Z')), 0);
  assert.equal(fake.messages[2], '🔵 Sklep testowy: WordPress został zaktualizowany z 7.1.5 do 7.1.6 (wydanie poprawkowe; zauważone 10.12, 14:35). Monitor sprawdza stronę jak zwykle.');
  assert.match(fake.messages[3], /^🟢 Raport poranny 10\.12, 14:35\n.*\nWordPress 127\.0\.0\.1:\d+ – 7\.1\.6, aktualny; zmiana wersji od poprzedniego raportu: 7\.1\.5 → 7\.1\.6 \(10\.12, 14:35\)$/);
  assert.equal(siteState(t).wordpress.pending, undefined);

  assert.equal(await t.run({}, at('2026-12-11T09:05:20Z')), 0);
  assert.equal(fake.messages.length, 5);
  assert.match(fake.messages[4], /^🟢 Raport poranny 11\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – 7\.1\.6, aktualny$/);
});

test('major release, a site file without the hours, a release date that cannot be read yet', async () => {
  const t = wpSetup({ site: { wordpress: {} } });
  fake.wp = { installed: '7.1.5', latest: '7.2', released: null };
  assert.equal(await t.run({}, at('2026-12-08T15:05:20Z')), 0);
  assert.deepEqual(fake.messages, [
    '🔵 Sklep testowy: wyszedł WordPress 7.2 – wydanie główne (na stronie jest 7.1.5).\nZauważony: 08.12, 15:05.\nTermin samoczynnej aktualizacji nie jest ustawiony w pliku strony.',
  ]);
  assert.equal(siteState(t).wordpress.pending.exact, false);

  // The date is asked for again with the next check; the owner is not told twice.
  fake.wp.released = '2026-12-08T13:00:00Z';
  assert.equal(await t.run({}, at('2026-12-08T16:05:20Z')), 0);
  assert.equal(fake.messages.length, 1);
  assert.equal(asked('release').length, 2);
  assert.equal(siteState(t).wordpress.pending.exact, true);
  assert.equal(siteState(t).wordpress.pending.releasedAt, Date.parse('2026-12-08T13:00:00Z'));
});

test('news about a release that Telegram refused is sent with the next pass', async () => {
  const t = wpSetup();
  fake.wp = { installed: '7.1.5', latest: '7.1.6', released: '2026-12-08T14:00:00Z' };
  fake.telegramStatus = 500;
  assert.equal(await t.run({}, at('2026-12-08T15:05:20Z')), 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);
  assert.match(t.logLines.at(-1), /WordPress Sklep testowy: .* \| Telegram: NIE WYSŁANO – Telegram odpowiedział HTTP 500/);
  fake.telegramStatus = 200;
  assert.equal(await t.run({}, at('2026-12-08T15:15:20Z')), 0);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /wyszedł WordPress 7\.1\.6/);
  assert.equal(await t.run({}, at('2026-12-08T15:25:20Z')), 0);
  assert.equal(fake.messages.length, 1);
});

test('release the host should have installed already: the message and the morning report say so', async () => {
  const t = wpSetup({ settings: REPORT });
  fake.wp = { installed: '7.1.5', latest: '7.1.6', released: '2026-12-01T10:00:00Z' };
  assert.equal(await t.run({}, at('2026-12-08T09:05:20Z')), 0);
  assert.match(fake.messages[0], /\nWydany: 01\.12, 10:00\.\nHosting miał go wgrać ok\. 04\.12, 10:00 \(72 godz\. po wydaniu\) – ten termin już minął\.$/);
  assert.match(fake.messages[1], /^🟡 Raport poranny .*\nWordPress 127\.0\.0\.1:\d+ – czeka wydanie poprawkowe 7\.1\.6 \(na stronie 7\.1\.5\); hosting miał je wgrać ok\. 04\.12, 10:00, na stronie nadal stara wersja$/s);
});

test('wordpress.org that does not answer: no message and no failed pass; the morning report says it once nothing was ever read or after two days', async () => {
  const t = wpSetup({ settings: REPORT });
  fake.wp = { installed: '7.1.5', apiStatus: 503 };
  assert.equal(await t.run({}, at('2026-12-08T08:05:20Z')), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.match(t.logLines.at(-1), /WordPress Sklep testowy: 7\.1\.5, najnowszej wersji nie sprawdzono \(wordpress\.org odpowiedział HTTP 503\) \| sygnał życia: wysłany$/);
  assert.equal(await t.run({}, at('2026-12-08T08:15:20Z')), 0);
  assert.equal(asked('api').length, 2, 'asked again with the next pass');
  assert.equal(await t.run({}, at('2026-12-08T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟡 Raport poranny 08\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – 7\.1\.5; najnowszej wersji nie udało się sprawdzić od 08\.12, 08:05 \(wordpress\.org odpowiedział HTTP 503\)$/);

  // It answers again, then stops for longer than two days: what was known is trusted for 48 hours.
  fake.wp = { installed: '7.1.5', latest: '7.1.5' };
  assert.equal(await t.run({}, at('2026-12-09T09:05:20Z')), 0);
  assert.match(fake.messages[1], /^🟢 Raport poranny 09\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – 7\.1\.5, aktualny$/);
  fake.wp = { installed: '7.1.5', apiText: 'to nie jest JSON' };
  assert.equal(await t.run({}, at('2026-12-10T09:05:20Z')), 0);
  assert.match(fake.messages[2], /^🟢 Raport poranny 10\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – 7\.1\.5, aktualny$/);
  assert.match(t.logLines.at(-1), /WordPress Sklep testowy: 7\.1\.5, aktualny/);
  fake.wp = { installed: '7.1.5', apiText: '{"offers":[]}' };
  assert.equal(await t.run({}, at('2026-12-12T09:05:20Z')), 0);
  assert.match(fake.messages[3], /^🟡 Raport poranny 12\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – 7\.1\.5; najnowszej wersji nie udało się sprawdzić od 10\.12, 09:05 \(odpowiedź wordpress\.org w nieznanym układzie\)$/);
});

test('pages that state no WordPress version: said in the log and in the morning report, nothing else', async () => {
  const t = wpSetup({ settings: REPORT });
  fake.wp = { installed: null, latest: '7.1.6', released: '2026-12-08T14:00:00Z' };
  assert.equal(await t.run({}, at('2026-12-09T09:05:20Z')), 0);
  assert.match(t.logLines.at(-1), /WordPress Sklep testowy: wersji nie widać na stronie \(brak znacznika „generator”\)/);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /^🟡 Raport poranny 09\.12, 09:05\n.*\nWordPress 127\.0\.0\.1:\d+ – wersji nie widać na stronie \(brak znacznika „generator”\)$/);
});

test('site without a wordpress block: wordpress.org is never asked and nothing is said', async () => {
  const t = setup({ sites: [shop(onePL)], settings: { wordpress: { apiUrl: `${base}/wp-org/version-check` } } });
  fake.wp = { installed: '7.1.5', latest: '7.1.6' };
  assert.equal(await t.run(), 0);
  assert.equal(fake.wpSeen.length, 0);
  assert.deepEqual(fake.messages, []);
  assert.doesNotMatch(t.logLines.at(-1), /WordPress/);
  assert.equal(existsSync(join(t.stateDir, '_wordpress.json')), false);
});

test('a cached page that still states the old version: the highest version seen in the pass counts', async () => {
  const t = wpSetup();
  fake.wp = { installed: '7.1.6', productInstalled: '7.1.5', latest: '7.1.6' };
  assert.equal(await t.run({}, at('2026-12-08T15:05:20Z')), 0);
  assert.deepEqual(fake.messages, []);
  assert.match(t.logLines.at(-1), /WordPress Sklep testowy: 7\.1\.6, aktualny/);
});

test('version that went back (a restored backup): told, together with the release that waits again', async () => {
  const t = wpSetup();
  fake.wp = { installed: '7.1.6', latest: '7.1.6', released: '2026-12-08T14:00:00Z' };
  assert.equal(await t.run({}, at('2026-12-11T15:05:20Z')), 0);
  fake.wp.installed = '7.1.5';
  assert.equal(await t.run({}, at('2026-12-11T15:15:20Z')), 0);
  assert.equal(fake.messages.length, 2);
  assert.equal(fake.messages[0], '🟠 Sklep testowy: WordPress cofnął się z 7.1.6 do 7.1.5 (zauważone 11.12, 15:15). Możliwe przywrócenie kopii zapasowej.');
  assert.match(fake.messages[1], /^🔵 Sklep testowy: wyszedł WordPress 7\.1\.6 – wydanie poprawkowe \(na stronie jest 7\.1\.5\)\.\nWydany: 08\.12, 14:00\.\nHosting miał go wgrać ok\. 11\.12, 14:00/);
});

test('broken shop with a new release out: both are told, the pass counts as a failure of the shop only', async () => {
  const t = wpSetup();
  fake.wp = { installed: '7.1.5', latest: '7.1.5' };
  assert.equal(await t.run({}, at('2026-12-08T10:05:20Z')), 0);
  fake.wp = { installed: '7.1.5', latest: '7.1.6', released: '2026-12-08T14:00:00Z' };
  fake.mode = 'fatal';
  assert.equal(await t.run({}, at('2026-12-08T15:05:20Z')), 1);
  assert.equal(fake.messages.length, 2);
  assert.match(fake.messages[0], /🔴 Sklep testowy: ścieżka zakupu nie działa/);
  assert.match(fake.messages[1], /wyszedł WordPress 7\.1\.6/);
  assert.match(t.logLines.at(-1), /^\S+ AWARIA: /);
});

test('wordpress block with a mistake is refused; the version is read from the generator tag only', () => {
  const site = (wordpress) => ({ baseUrl: 'https://example.test', type: 'pages', wordpress, scenarios: [{ label: 'PL', pages: [{ path: '/' }] }] });
  assert.throws(() => normalizeSite('x', site([])), /wordpress must be an object/);
  assert.throws(() => normalizeSite('x', site({ autoUpdateHours: 0 })), /wordpress\.autoUpdateHours/);
  assert.throws(() => normalizeSite('x', site({ autoUpdateHours: '72' })), /wordpress\.autoUpdateHours/);
  assert.equal(normalizeSite('x', site({ autoUpdateHours: 72 })).wordpress.autoUpdateHours, 72);
  assert.deepEqual(normalizeSite('x', site({})).wordpress, {});

  assert.equal(generatorVersion('<meta name="generator" content="WooCommerce 11.3.1" />\n<meta name="generator" content="WordPress 7.1.5" />'), '7.1.5');
  assert.equal(generatorVersion("<meta content='WordPress 7.2' name='generator'>"), '7.2');
  assert.equal(generatorVersion('<meta name="description" content="WordPress 7.1.5"><p>WordPress 9.9.9</p>'), null);
  assert.equal(generatorVersion('<meta name="generator" content="WordPress.com">'), null);
  assert.ok(compareVersions('7.2', '7.1.9') > 0);
  assert.ok(compareVersions('7.1.10', '7.1.9') > 0);
  assert.equal(compareVersions('7.2', '7.2.0'), 0);
});

// --- Newsletter: the status address of a site's mass sending, for sites whose file has a "newsletter" block.

const NEWS_ENV = 'KALMED_MONITOR_NEWSLETTER_TOKEN_STRONA';
const newsSetup = ({ settings = {}, env = { [NEWS_ENV]: NEWS_TOKEN }, site = {} } = {}) => setup({
  sites: [clinic({ newsletter: { tokenEnv: NEWS_ENV }, ...site })], env, settings: { mailRead: { timeoutMs: 2000, retryDelayMs: 10 }, ...settings },
});

test('newsletter that is being sent: nothing is told, the log says so, the token travels in a header and never reaches the log', async () => {
  const t = newsSetup();
  fake.news = { sent: 500 };
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.match(t.logLines.at(-1), /OK: Strona testowa: PL OK .* \|\| newsletter Strona testowa: wysyłka trwa, wysłane 500 z 6432, czeka 5932, nieudane 0, niepewne 0, w 24 godz\. 500 z 2000 \| sygnał życia: wysłany$/);
  assert.equal(fake.newsSeen.length, 1);
  assert.equal(fake.newsSeen[0].token, NEWS_TOKEN);
  assert.match(fake.newsSeen[0].query, /^\?nc=\w+$/);
  assert.match(fake.newsSeen[0].agent, /KalmedMonitor/);
  assert.match(fake.pingBodies[0], /newsletter Strona testowa: wysyłka trwa/);

  // Outside the sending hours and with the daily cap used up, the log says why nothing moves.
  fake.news = { sent: 2000, day: 2000 };
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /w 24 godz\. 2000 z 2000 \(limit dobowy wyczerpany\)/);
  fake.news = { sent: 2000, inside: false };
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /\(poza godzinami wysyłki\)/);
  assert.notEqual(fake.newsSeen[1].query, fake.newsSeen[0].query, 'a new address every pass, so no cache can answer');
  assert.deepEqual(fake.messages, []);
  assert.ok(!t.logLines.join('\n').includes(NEWS_TOKEN));
});

test('site without a newsletter block: its status address is never asked; a site with no sending at all says so in the log only', async () => {
  let t = setup({ sites: [clinic()] });
  fake.news = {};
  assert.equal(await t.run(), 0);
  assert.equal(fake.newsSeen.length, 0);
  assert.doesNotMatch(t.logLines.at(-1), /newsletter/);

  t = newsSetup({ settings: REPORT });
  fake.news = { campaign: null };
  assert.equal(await t.run({}, at('2026-12-19T09:05:20Z')), 0);
  assert.match(t.logLines.at(-1), /newsletter Strona testowa: żadnej wysyłki/);
  assert.equal(fake.messages.length, 1);
  assert.doesNotMatch(fake.messages[0], /Newsletter/, 'no line in the morning report when there is nothing to say');
});

test('paused sending: told at once with the reason, the heartbeat stays good; reminder only inside the sending hours; good news when it runs again', async () => {
  const t = newsSetup();
  fake.news = { sent: 500 };
  assert.equal(await t.run(), 0);
  fake.news = { sent: 525, state: 'paused', reason: '5 wiadomości z rzędu nie wyszło. Ostatnia: odmowa dla jan.kowalski@example.test.' };
  assert.equal(await t.run(), 0, 'news for the owner, not a failure of the site');
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /^🔴 Strona testowa: newsletter – wysyłka jest wstrzymana \(5 wiadomości z rzędu nie wyszło\. Ostatnia: odmowa dla \[adres\]\); wysłane 525 z 6432, czeka 5907\.\nGodzina: /);
  assert.ok(!fake.messages[0].includes('@'), 'nothing that looks like an address goes to Telegram');
  assert.equal(fake.pings.at(-1), '/hc/abc');
  assert.match(t.logLines.at(-1), /KŁOPOT Z NEWSLETTEREM: Strona testowa: PL OK .* \|\| newsletter Strona testowa: KŁOPOT: wysyłka jest wstrzymana/);
  assert.ok(!t.logLines.join('\n').includes('@'));

  assert.equal(await t.run({}, later(60)), 0);
  assert.equal(fake.messages.length, 1, 'no reminder after an hour');
  fake.news = { ...fake.news, inside: false };
  assert.equal(await t.run({}, later(181)), 0);
  assert.equal(fake.messages.length, 1, 'no reminder outside the sending hours');
  fake.news = { ...fake.news, inside: true };
  assert.equal(await t.run({}, later(190)), 0);
  assert.match(fake.messages[1], /^🔴 Strona testowa: newsletter nadal – wysyłka jest wstrzymana .*\nOd \d\d\.\d\d, \d\d:\d\d \(3 godz\. 10 min\)\.$/);

  fake.news = { sent: 550 };
  assert.equal(await t.run({}, later(200)), 0);
  assert.match(fake.messages[2], /^🟢 Strona testowa: newsletter – kłopot minął\. Trwał ok\. 3 godz\. 20 min \(od \d\d\.\d\d, \d\d:\d\d\)\. Wysyłka trwa: wysłane 550 z 6432, czeka 5882\.$/);
  assert.equal(await t.run({}, later(210)), 0);
  assert.equal(fake.messages.length, 3);
});

test('messages that did not leave: told when their number grows, not more often than a reminder', async () => {
  const t = newsSetup();
  fake.news = { sent: 500, failed: 1 };
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[0], /^🟠 Strona testowa: newsletter – wiadomości, które nie wyszły: nieudane 1, niepewne 0 \(wysłane 500 z 6432, czeka 5931\)\. Wysyłka idzie dalej\. Szczegóły: panel strony, Newsletter\.$/);
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 1);

  fake.news = { sent: 520, failed: 2, unknown: 1 };
  assert.equal(await t.run({}, later(30)), 0);
  assert.equal(fake.messages.length, 1, 'a row of refusals is not a message with every pass');
  fake.news = { sent: 545, failed: 2, unknown: 1 };
  assert.equal(await t.run({}, later(181)), 0);
  assert.match(fake.messages[1], /nieudane 2, niepewne 1 .*Niepewna to wiadomość bez odpowiedzi Microsoft 365: nie wiadomo, czy doszła\. Wysyłka idzie dalej\./);
  fake.news = { sent: 900, failed: 2, unknown: 1 };
  assert.equal(await t.run({}, later(400)), 0);
  assert.equal(fake.messages.length, 2, 'numbers that did not grow are not news');
});

test('queue that is free to send and does not move for 25 minutes: alarm; a queue held by its hours, its daily cap or a requested wait is not standing', async () => {
  const t = newsSetup();
  fake.news = { sent: 500, lastAgo: 20 * 3600 };
  assert.equal(await t.run(), 0, 'a queue just let go is given time, however old its last message');
  assert.equal(await t.run({}, later(10)), 0);
  assert.equal(await t.run({}, later(20)), 0);
  assert.deepEqual(fake.messages, []);
  assert.equal(await t.run({}, later(26)), 0);
  assert.match(fake.messages[0], /^🔴 Strona testowa: newsletter – kolejka stoi: od \d\d\.\d\d, \d\d:\d\d nic nie wyszło, a nic wysyłki nie wstrzymuje \(wysłane 500 z 6432, czeka 5932; WP-Cron strony nie działa\?\)\.\nGodzina: /);
  fake.news = { sent: 525 };
  assert.equal(await t.run({}, later(36)), 0);
  assert.match(fake.messages[1], /kłopot minął/);
  assert.equal(await t.run({}, later(46)), 0);
  assert.equal(await t.run({}, later(56)), 0);
  assert.equal(fake.messages.length, 2, 'the time is counted again from the last movement');

  for (const held of [{ inside: false }, { day: 2000 }, { waitIn: 7200 }, { sent: 6432, waiting: 0 }]) {
    const q = newsSetup();
    fake.messages.length = 0;
    fake.news = { sent: 500, ...held };
    assert.equal(await q.run(), 0);
    assert.equal(await q.run({}, later(40)), 0);
    assert.equal(await q.run({}, later(80)), 0);
    assert.ok(!fake.messages.some((m) => /kolejka stoi/.test(m)), JSON.stringify(held));
  }
});

test('Microsoft asks the site to wait: told once, the sending goes on by itself', async () => {
  const t = newsSetup();
  fake.news = { sent: 500, waitIn: 1800 };
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[0], /^🟠 Strona testowa: newsletter – Microsoft 365 poprosił o przerwę do \d\d\.\d\d, \d\d:\d\d; wysyłka ruszy dalej sama \(wysłane 500 z 6432, czeka 5932\)\.$/);
  assert.match(t.logLines.at(-1), /\(przerwa na prośbę Microsoft 365\)/);
  assert.equal(await t.run({}, later(10)), 0);
  assert.equal(fake.messages.length, 1);
});

test('end of a sending: told once when the monitor saw it at work; a sending found finished is not news; the next sending starts anew', async () => {
  const t = newsSetup();
  fake.news = { sent: 6400 };
  assert.equal(await t.run(), 0);
  const done = { state: 'finished', sent: 6431, skipped: 1, waiting: 0, finishedAgo: 120 };
  fake.news = done;
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[0], /^🟢 Strona testowa: newsletter – wysyłka zakończona \d\d\.\d\d, \d\d:\d\d: wysłane 6431 z 6432, nieudane 0, niepewne 0, pominięte 1\.$/);
  assert.match(t.logLines.at(-1), /OK: .* newsletter Strona testowa: ostatnia wysyłka zakończona, wysłane 6431 z 6432, nieudane 0, niepewne 0 \|/);
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 1);

  // The next issue: what was told about the old sending no longer counts.
  fake.news = { started: '2027-01-10T09:00:00Z', sent: 25, failed: 1 };
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[1], /nieudane 1, niepewne 0/);
  fake.news = { started: '2027-01-10T09:00:00Z', state: 'finished', sent: 6429, failed: 1, unknown: 2, waiting: 0, finishedAgo: 60 };
  assert.equal(await t.run(), 0);
  assert.match(fake.messages.at(-1), /^🟡 Strona testowa: newsletter – wysyłka zakończona .*: wysłane 6429 z 6432, nieudane 1, niepewne 2, pominięte 0\.$/);

  const found = newsSetup();
  fake.messages.length = 0;
  fake.news = done;
  assert.equal(await found.run(), 0);
  assert.deepEqual(fake.messages, []);

  // Paused by hand and then ended before its end: the problem is over and the end is told.
  const cut = newsSetup();
  fake.news = { sent: 100, state: 'paused', reason: 'Wstrzymana ręcznie.' };
  assert.equal(await cut.run(), 0);
  assert.match(fake.messages[0], /wysyłka jest wstrzymana \(Wstrzymana ręcznie\); wysłane 100 z 6432, czeka 6332\./);
  fake.news = { sent: 100, state: 'cancelled', cancelled: 6332, waiting: 0, finishedAgo: 30 };
  assert.equal(await cut.run(), 0);
  assert.equal(fake.messages.length, 3);
  assert.match(fake.messages[1], /^🟠 Strona testowa: newsletter – wysyłka przerwana przed końcem \d\d\.\d\d, \d\d:\d\d: wysłane 100 z 6432, nie dostało 6332, nieudane 0, niepewne 0, pominięte 0\.$/);
  assert.match(fake.messages[2], /^🟢 Strona testowa: newsletter – kłopot minął\. Trwał ok\. 1 min \(od \d\d\.\d\d, \d\d:\d\d\)\.$/);
});

test('newsletter status that cannot be read: told after the third pass in a row, then the good news; a module that is not loaded is told at once', async () => {
  let t = newsSetup();
  fake.news = { status: 503 };
  assert.equal(await t.run(), 0);
  assert.equal(fake.newsSeen.length, 2, 'a server error is asked about twice in one pass');
  assert.match(t.logLines.at(-1), /newsletter Strona testowa: stan nieodczytany \(HTTP 503\), z rzędu: 1/);
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[0], /^🔴 Strona testowa: newsletter – monitor nie może odczytać stanu wysyłki \(HTTP 503\); przejść z rzędu: 3\.\nGodzina: /);
  assert.equal(await t.run({}, later(400)), 0);
  assert.equal(fake.messages.length, 1, 'no reminder while the sending hours cannot be read');
  fake.news = { sent: 500 };
  assert.equal(await t.run({}, later(410)), 0);
  assert.match(fake.messages[1], /newsletter – kłopot minął\. .* Wysyłka trwa: wysłane 500 z 6432, czeka 5932\.$/);

  t = newsSetup();
  fake.news = null;
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /newsletter Strona testowa: stan nieodczytany \(HTTP 404\)/);

  t = newsSetup({ env: { [NEWS_ENV]: 'WRONG-TOKEN-000-0123456789-0123456789' } });
  fake.news = {};
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /newsletter Strona testowa: stan nieodczytany \(HTTP 403\)/);
  assert.ok(!t.logLines.join('\n').includes('WRONG-TOKEN-000'));

  fake.newsSeen.length = 0;
  t = newsSetup({ env: {} });
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(brak tokenu na maszynie monitora \(zmienna KALMED_MONITOR_NEWSLETTER_TOKEN_STRONA\)\)/);
  assert.equal(fake.newsSeen.length, 0);

  t = newsSetup();
  fake.news = { status: 200, text: '<html>strona logowania</html>' };
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(odpowiedź nie jest w formacie JSON\)/);
  fake.news = { status: 200, text: '{"time":"2026-12-18T09:00:00Z","module":true}' };
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /stan nieodczytany \(odpowiedź w nieznanym układzie\), z rzędu: 2/);

  fake.messages.length = 0;
  t = newsSetup();
  fake.news = { module: false };
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[0], /^🔴 Strona testowa: newsletter – moduł newslettera nie jest wczytany na stronie\.\nGodzina: /);
});

test('broken site: its newsletter is not judged, only the site is reported', async () => {
  const t = newsSetup();
  fake.news = { sent: 500, state: 'paused', reason: 'Wstrzymana ręcznie.' };
  fake.mode = 'contact-broken';
  for (let i = 0; i < 4; i++) assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.doesNotMatch(fake.messages[0], /newsletter/);
  assert.match(t.logLines.at(-1), /newsletter Strona testowa: nie oceniany \(strona nie działa\)/);
});

test('alarm and good news about the newsletter that Telegram refused are sent with the next pass', async () => {
  const t = newsSetup();
  fake.news = { sent: 500, state: 'paused', reason: 'Wstrzymana ręcznie.', inside: false };
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  assert.deepEqual(fake.messages, []);
  assert.match(t.logLines.at(-1), /newsletter Strona testowa: KŁOPOT: .* \| Telegram: NIE WYSŁANO/);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 0);
  assert.match(fake.messages[0], /newsletter nadal – wysyłka jest wstrzymana/);
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 1);

  fake.news = { sent: 6431, state: 'finished', skipped: 1, waiting: 0, finishedAgo: 60 };
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.filter((m) => /wysyłka zakończona/.test(m)).length, 1);
  assert.equal(fake.messages.filter((m) => /kłopot minął/.test(m)).length, 1);
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 3);
});

test('morning report has a line for the newsletter while a sending is on, once after its end, and none afterwards', async () => {
  let t = newsSetup({ settings: REPORT });
  fake.news = { sent: 2000, day: 2000, lastAgo: 320 };
  assert.equal(await t.run({}, at('2026-12-19T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟢 Raport poranny 19\.12, 09:05\n127\.0\.0\.1:\d+ – żadnych błędów \(sprawdzeń: 1\)\nNewsletter 127\.0\.0\.1:\d+ – wysyłka trwa: wysłane 2000 z 6432; czeka 4432; nieudane 0; niepewne 0; ostatnia wiadomość 19\.12, 09:00$/);

  fake.news = { sent: 6431, state: 'finished', skipped: 1, waiting: 0, finishedAgo: 620 };
  assert.equal(await t.run({}, at('2026-12-21T11:35:20Z')), 0);
  assert.match(fake.messages[1], /newsletter – wysyłka zakończona/);
  assert.match(fake.messages[2], /^🟢 Raport poranny 21\.12, 11:35\n.*\nNewsletter 127\.0\.0\.1:\d+ – wysyłka zakończona 21\.12, 11:25: wysłane 6431 z 6432; nieudane 0; niepewne 0; pominięte 1$/);
  assert.equal(await t.run({}, at('2026-12-22T09:05:20Z')), 0);
  assert.match(fake.messages[3], /^🟢 Raport poranny 22\.12, 09:05\n/);
  assert.doesNotMatch(fake.messages[3], /Newsletter/);

  // A paused sending that lasts, one that began and ended between two reports, messages that did
  // not leave, and a status that was never read.
  fake.messages.length = 0;
  t = newsSetup({ settings: REPORT });
  const paused = { sent: 700, failed: 5, state: 'paused', reason: '5 wiadomości z rzędu nie wyszło.' };
  fake.news = { sent: 500 };
  assert.equal(await t.run({}, at('2026-12-19T09:05:20Z')), 0);
  fake.news = paused;
  assert.equal(await t.run({}, at('2026-12-19T12:05:20Z')), 0);
  assert.equal(await t.run({}, at('2026-12-20T09:05:20Z')), 0);
  assert.match(fake.messages.at(-1), /^🔴 Raport poranny 20\.12, 09:05\n.*\nNewsletter 127\.0\.0\.1:\d+ – KŁOPOT trwa od 19\.12, 12:05: wysyłka jest wstrzymana \(5 wiadomości z rzędu nie wyszło\); wysłane 700 z 6432, czeka 5727$/);
  fake.news = { sent: 900, failed: 5 };
  assert.equal(await t.run({}, at('2026-12-20T10:05:20Z')), 0);
  fake.news = paused;
  assert.equal(await t.run({}, at('2026-12-20T12:05:20Z')), 0);
  fake.news = { sent: 900, failed: 5 };
  assert.equal(await t.run({}, at('2026-12-20T13:05:20Z')), 0);
  fake.news = { sent: 925, failed: 5, lastAgo: 140 };
  assert.equal(await t.run({}, at('2026-12-21T09:05:20Z')), 0);
  assert.match(fake.messages.at(-1), /^🟡 Raport poranny 21\.12, 09:05\n.*\nNewsletter 127\.0\.0\.1:\d+ – uwaga, wysyłka trwa: wysłane 925 z 6432; czeka 5502; nieudane 5; niepewne 0; ostatnia wiadomość 21\.12, 09:03; kłopotów od poprzedniego raportu: 1$/);

  fake.messages.length = 0;
  t = newsSetup({ settings: REPORT });
  fake.news = null;
  assert.equal(await t.run({}, at('2026-12-19T09:05:20Z')), 0);
  assert.match(fake.messages[0], /^🟡 Raport poranny 19\.12, 09:05\n.*\nNewsletter 127\.0\.0\.1:\d+ – stanu wysyłki nie udało się odczytać \(HTTP 404\)$/);
});

test('mail and newsletter of one site: both read in one pass, each with its own token; a mail problem still fails the pass', async () => {
  const t = newsSetup({ site: { mail: { tokenEnv: 'KALMED_MONITOR_MAIL_TOKEN_SKLEP' } }, env: { [NEWS_ENV]: NEWS_TOKEN, KALMED_MONITOR_MAIL_TOKEN_SKLEP: MAIL_TOKEN } });
  fake.mail = {};
  fake.news = { sent: 500 };
  assert.equal(await t.run(), 0);
  assert.match(t.logLines.at(-1), /\|\| poczta Strona testowa: wysyłka włączona.* \|\| newsletter Strona testowa: wysyłka trwa/);
  assert.equal(fake.mailSeen[0].token, MAIL_TOKEN);
  assert.equal(fake.newsSeen[0].token, NEWS_TOKEN);

  fake.mail = { sending: false, switchedOn: false };
  fake.news = { sent: 500, state: 'paused', reason: 'Wstrzymana ręcznie.' };
  assert.equal(await t.run(), 1);
  assert.equal(fake.pings.at(-1), '/hc/abc/fail');
  assert.equal(fake.messages.length, 2);
  assert.match(t.logLines.at(-1), /^\S+ KŁOPOT Z POCZTĄ: /);
});

test('newsletter block with a mistake is refused with a clear reason', () => {
  const site = (newsletter) => ({ baseUrl: 'https://example.test', type: 'pages', newsletter, scenarios: [{ label: 'PL', pages: [{ path: '/' }] }] });
  assert.throws(() => normalizeSite('x', site('tak')), /newsletter must be an object/);
  assert.throws(() => normalizeSite('x', site({})), /newsletter\.tokenEnv/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'the-token-itself' })), /newsletter\.tokenEnv/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', statusPath: 'wp-json/x' })), /newsletter\.statusPath/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', standstillMinutes: 0 })), /newsletter\.standstillMinutes/);
  assert.throws(() => normalizeSite('x', site({ tokenEnv: 'T', reminderMinutes: 'często' })), /newsletter\.reminderMinutes/);
  assert.equal(normalizeSite('x', site({ tokenEnv: 'KALMED_MONITOR_NEWSLETTER_TOKEN_X' })).newsletter.tokenEnv, 'KALMED_MONITOR_NEWSLETTER_TOKEN_X');
});
