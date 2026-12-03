// Tests for monitor.mjs against a fake shop, a fake Telegram and a fake heartbeat service.
// No real addresses and no real secrets. Run: node --test monitor/tests/
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { runMonitor } from '../monitor.mjs';

const TOKEN = 'TEST-TOKEN-123';
const fake = { mode: 'ok', telegramStatus: 200, messages: [], pings: [] };
let server;
let base;

const FATAL_PAGE = '<html><body><div class="wp-die-message"><p>W witrynie wystąpił błąd krytyczny.</p></div></body></html>';

before(async () => {
  server = createServer((req, res) => {
    let body = '';
    req.on('data', (c) => { body += c; });
    req.on('end', () => {
      const url = new URL(req.url, 'http://x');
      const path = url.pathname.replace(/^\/en(?=\/)/, '');
      const send = (status, text, headers = {}) => { res.writeHead(status, headers); res.end(text); };
      const inCart = /woocommerce_items_in_cart=1/.test(req.headers.cookie || '');

      if (path === `/bot${TOKEN}/sendMessage`) {
        if (fake.telegramStatus === 200) fake.messages.push(JSON.parse(body).text);
        return send(fake.telegramStatus, '{}');
      }
      if (path.startsWith('/hc/')) { fake.pings.push(path); return send(200, 'OK'); }
      if (path === '/control') return send(204, '');
      if (fake.mode === 'challenge') return send(403, '<title>Just a moment...</title>', { 'cf-mitigated': 'challenge' });

      if (path === '/' && url.searchParams.has('p')) {
        const id = url.searchParams.get('p');
        if (fake.mode === 'first-product-gone' && id === '1') return send(404, 'not found');
        return send(302, '', { location: `${url.pathname.replace(/\/$/, '')}/produkt/p-${id}/` });
      }
      if (path.startsWith('/produkt/')) {
        if (req.method === 'POST') {
          if (fake.mode === 'first-out-of-stock' && body.includes('add-to-cart=1&')) return send(200, '<ul class="woocommerce-error"><li>Brak na stanie</li></ul>');
          return send(200, '<div class="woocommerce-message">Dodano</div>', { 'set-cookie': 'woocommerce_items_in_cart=1; path=/' });
        }
        return send(200, '<h1>Produkt</h1>');
      }
      if (path === '/' && url.searchParams.get('wc-ajax') === 'get_refreshed_fragments') {
        if (fake.mode === 'fatal') return send(500, FATAL_PAGE);
        return send(200, JSON.stringify({ fragments: { 'div.widget_shopping_cart_content': inCart ? '<li class="mini_cart_item">x</li>' : '<p>pusty</p>' }, cart_hash: 'h' }));
      }
      if (path === '/koszyk/') return send(200, inCart ? '<tr class="woocommerce-cart-form__cart-item"></tr><a class="checkout-button">Dalej</a>' : '<p class="cart-empty">pusty</p>');
      if (path === '/checkout/') {
        if (!inCart) return send(302, '', { location: '/koszyk/' });
        return send(200, '<input name="woocommerce-process-checkout-nonce"><button id="place_order">Kupuję</button>');
      }
      return send(404, 'not found');
    });
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  base = `http://127.0.0.1:${server.address().port}`;
});

after(() => server.close());

beforeEach(() => { Object.assign(fake, { mode: 'ok', telegramStatus: 200, messages: [], pings: [] }); });

function setup(overrides = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'kalmed-monitor-'));
  const logLines = [];
  return {
    logLines,
    stateFile: join(dir, 'state.json'),
    run() {
      return runMonitor({
        cfg: {
          name: 'Sklep testowy', baseUrl: base, userAgent: 'test', requestTimeoutSeconds: 5, retryDelaySeconds: 0, reminderMinutes: 30,
          timeZone: 'Europe/Warsaw', telegramApiBase: base, controlUrl: `${base}/control`, heartbeatFailWhenDown: true,
          cartMarkers: ['woocommerce-cart-form__cart-item', 'checkout-button'],
          checkoutMarkers: ['woocommerce-process-checkout-nonce', 'id="place_order"'],
          scenarios: [
            { label: 'PL', prefix: '', productIds: [1, 2], cartPath: '/koszyk/', checkoutPath: '/checkout/' },
            { label: 'EN', prefix: '/en', productIds: [1, 2], cartPath: '/en/koszyk/', checkoutPath: '/en/checkout/' },
          ],
          ...overrides,
        },
        env: { KALMED_MONITOR_TELEGRAM_TOKEN: TOKEN, KALMED_MONITOR_TELEGRAM_CHAT_ID: '42', KALMED_MONITOR_HEARTBEAT_URL: `${base}/hc/abc` },
        stateFile: this.stateFile,
        log: (l) => logLines.push(l),
      });
    },
  };
}

test('healthy shop: no message, one heartbeat', async () => {
  const t = setup();
  assert.equal(await t.run(), 0);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, ['/hc/abc']);
});

test('fatal in the mini-cart: one alarm, silence, reminder, recovery', async () => {
  const t = setup();
  fake.mode = 'fatal';
  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1);
  assert.match(fake.messages[0], /🔴 Sklep testowy: ścieżka zakupu nie działa/);
  assert.match(fake.messages[0], /PL: krok „mini-koszyk” – strona błędu krytycznego WordPressa \(HTTP 500\)/);
  assert.deepEqual(fake.pings, ['/hc/abc/fail']);

  assert.equal(await t.run(), 1);
  assert.equal(fake.messages.length, 1, 'no second message before the reminder time');

  const remind = setup({ reminderMinutes: 0 });
  remind.stateFile = t.stateFile;
  assert.equal(await remind.run(), 1);
  assert.equal(fake.messages.length, 2);
  assert.match(fake.messages[1], /nadal awaria ścieżki zakupu/);

  fake.mode = 'ok';
  fake.pings.length = 0;
  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 3);
  assert.match(fake.messages[2], /🟢 Sklep testowy: ścieżka zakupu znów działa/);
  assert.deepEqual(fake.pings, ['/hc/abc']);
  assert.equal(JSON.parse(readFileSync(t.stateFile, 'utf8')).down, false);

  assert.equal(await t.run(), 0);
  assert.equal(fake.messages.length, 3, 'silence once the shop works');
});

test('firewall challenge is reported as a blocked monitor, not as a shop failure', async () => {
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
  const t = setup({ scenarios: [{ label: 'PL', prefix: '', productIds: [1], cartPath: '/koszyk/', checkoutPath: '/checkout/' }] });
  fake.mode = 'first-out-of-stock';
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /żaden produkt testowy nie trafił do koszyka/);
});

test('alarm that Telegram refused is sent on the next pass; the token never reaches the log', async () => {
  const t = setup();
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
  const t = setup();
  fake.mode = 'fatal';
  await t.run();
  fake.mode = 'ok';
  fake.telegramStatus = 500;
  assert.equal(await t.run(), 2);
  fake.telegramStatus = 200;
  assert.equal(await t.run(), 0);
  assert.match(fake.messages.at(-1), /znów działa/);
});

test('machine without internet: no alarm about the shop and no heartbeat', async () => {
  const t = setup({ baseUrl: 'http://127.0.0.1:9', controlUrl: 'http://127.0.0.1:9/control' });
  assert.equal(await t.run(), 2);
  assert.deepEqual(fake.messages, []);
  assert.deepEqual(fake.pings, []);
  assert.match(t.logLines.join('\n'), /MONITOR BEZ INTERNETU/);
});

test('shop unreachable while the internet works: alarm', async () => {
  const t = setup({ baseUrl: 'http://127.0.0.1:9' });
  assert.equal(await t.run(), 1);
  assert.match(fake.messages[0], /błąd połączenia/);
});
