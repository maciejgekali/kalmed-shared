// Tests for monitor.mjs: a real headless browser against a fake shop, a fake Telegram and a fake
// heartbeat service. No real addresses and no real secrets.
// Run: npm test (needs the browser: npm run browser:install).
import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readdirSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { normalizeSite, runMonitor } from '../monitor.mjs';

const TOKEN = 'TEST-TOKEN-123';
const fake = { mode: 'ok', telegramStatus: 200, messages: [], pings: [], trackerHits: 0, secretSeen: [] };
let server;
let tracker;
let base;
let trackerBase;
let closedPort;

const FATAL_PAGE = '<html><body><div class="wp-die-message"><p>W witrynie wystąpił błąd krytyczny.</p></div></body></html>';
const html = (body) => `<!doctype html><html><head><meta charset="utf-8"><title>Sklep testowy</title></head><body>${body}</body></html>`;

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
      const send = (status, text, headers = {}) => { res.writeHead(status, { 'content-type': 'text/html; charset=utf-8', ...headers }); res.end(text); };
      const json = (obj) => send(200, JSON.stringify(obj), { 'content-type': 'application/json' });
      const inCart = /woocommerce_items_in_cart=1/.test(req.headers.cookie || '');
      if (req.headers['x-kalmed-monitor']) fake.secretSeen.push(req.headers['x-kalmed-monitor']);

      if (path === `/bot${TOKEN}/sendMessage`) {
        if (fake.telegramStatus === 200) fake.messages.push(JSON.parse(body).text);
        return send(fake.telegramStatus, '{}');
      }
      if (path.startsWith('/hc/')) { fake.pings.push(path); return send(200, 'OK'); }
      if (path === '/control') return send(204, '');
      if (path === '/favicon.ico') return send(204, '');
      if (fake.mode === 'challenge') return send(403, '<title>Just a moment...</title>', { 'cf-mitigated': 'challenge' });

      if (path === '/' && url.searchParams.has('p')) {
        const id = url.searchParams.get('p');
        if (fake.mode === 'first-product-gone' && id === '1') return send(404, html('<h1>Nie znaleziono</h1>'));
        return send(302, '', { location: `${lang}/produkt/p-${id}/` });
      }
      if (path.startsWith('/produkt/')) {
        const id = /p-(\d+)/.exec(path)[1];
        const page = (notice) => html(`${notice}<h1>Produkt ${id}</h1>
          <form class="cart" method="post"${fake.mode === 'dead-button' ? ' onsubmit="return false"' : ''}>
            <button type="submit" name="add-to-cart" value="${id}" class="single_add_to_cart_button">Dodaj do koszyka</button>
          </form><script src="${trackerBase}/track.js"></script>`);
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
      if (path === '/kontakt/') return send(200, html(fake.mode === 'contact-broken' ? '<h1>Kontakt</h1>' : '<h1>Kontakt</h1><form class="wpcf7-form"><input name="email"></form>'));
      if (path === '/') return send(200, html('<header id="top">KAL-Med</header><main>Witamy</main>'));
      return send(404, html('<h1>Nie znaleziono</h1>'));
    });
  });
  base = `http://127.0.0.1:${server.address().port}`;
});

after(() => { server.close(); tracker.close(); });

beforeEach(() => { Object.assign(fake, { mode: 'ok', telegramStatus: 200, messages: [], pings: [], trackerHits: 0, secretSeen: [] }); });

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
    run(extra = {}) {
      return runMonitor({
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
  const code = await runMonitor({
    settings: { telegramApiBase: base, controlUrl: `${base}/control` },
    sites: [shop(onePL)],
    env: { KALMED_MONITOR_TELEGRAM_TOKEN: TOKEN, KALMED_MONITOR_TELEGRAM_CHAT_ID: '42', KALMED_MONITOR_HEARTBEAT_URL: `${base}/hc/abc` },
    stateDir: dir,
    log: (l) => logLines.push(l),
    launch: async () => { throw new Error('browser executable is missing'); },
  });
  assert.equal(code, 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);
  assert.match(logLines.join('\n'), /MONITOR NIE URUCHOMIŁ PRZEGLĄDARKI/);
});

test('site file with a mistake is refused with a clear reason', () => {
  assert.throws(() => normalizeSite('x', { baseUrl: 'https://example.test/', type: 'pages', scenarios: [] }), /baseUrl/);
  assert.throws(() => normalizeSite('x', { baseUrl: 'https://example.test', type: 'nope', scenarios: [] }), /unknown type/);
  assert.throws(() => normalizeSite('x', { baseUrl: 'https://example.test', type: 'woocommerce-purchase', scenarios: [{ label: 'PL' }] }), /productIds/);
});
