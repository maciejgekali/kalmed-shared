// Scenario "woocommerce-purchase": an anonymous customer walks the purchase path of a WooCommerce shop
// in a real browser: product page -> click "add to cart" -> mini-cart -> cart -> checkout page.
// It never places an order, never logs in and submits nothing except adding one product to the cart.

import { diagnose, StepFailure } from '../lib/common.mjs';

export const wording = {
  down: 'ścieżka zakupu nie działa',
  still: 'awaria ścieżki zakupu',
  up: 'ścieżka zakupu znów działa',
};

export const defaults = {
  addToCartSelector: 'button.single_add_to_cart_button',
  cartSelectors: ['.woocommerce-cart-form__cart-item', '.checkout-button'],
  checkoutSelectors: ['form.checkout', '#place_order'],
  // The classic checkout recalculates the order summary in the background as soon as it loads.
  // No such request means the checkout scripts did not start. Set to false for a block checkout.
  checkoutRecalculates: true,
};

export function validate(sc) {
  if (!Array.isArray(sc.productIds) || sc.productIds.length === 0 || !sc.cartPath || !sc.checkoutPath) {
    throw new Error('scenario woocommerce-purchase needs productIds, cartPath and checkoutPath');
  }
}

export async function run({ page, context, site, sc, h }) {
  const opt = { ...defaults, ...site };
  const base = site.baseUrl + (sc.prefix || '');

  // 1. Product page and a real click on "add to cart". Several candidate products, so that one
  //    product going out of stock or being removed does not look like an outage.
  let added = false;
  let soft = 'brak produktów testowych w konfiguracji';
  for (const id of sc.productIds) {
    h.step('strona produktu');
    const res = await h.open(`${base}/?p=${id}`);
    if (res.status() !== 200) { soft = `produkt ${id}: strona zwraca HTTP ${res.status()}`; continue; }

    h.step('dodanie do koszyka');
    const button = page.locator(opt.addToCartSelector).first();
    if (!(await button.isVisible().catch(() => false)) || (await button.isDisabled().catch(() => true))) {
      soft = `produkt ${id}: brak czynnego przycisku „Dodaj do koszyka” (możliwy brak na stanie)`;
      continue;
    }
    await button.click();
    const inCart = async () => (await context.cookies(site.baseUrl)).some((c) => c.name === 'woocommerce_items_in_cart');
    const refused = async () => page.locator('.woocommerce-error').first().isVisible().catch(() => false);
    await h.until(async () => (await inCart()) || (await refused()) || h.hasBackgroundProblem(), h.stepTimeoutMs);
    await page.waitForLoadState('load').catch(() => {});
    h.checkBackground();
    const d = diagnose({ status: null, text: await page.content().catch(() => '') });
    if (d) throw new StepFailure(d.kind, d.reason);
    if (await inCart()) { added = true; break; }
    soft = (await refused())
      ? `produkt ${id}: sklep odmówił dodania do koszyka (możliwy brak na stanie)`
      : `produkt ${id}: kliknięcie „Dodaj do koszyka” nic nie dodało (możliwy błąd skryptów strony)`;
  }
  if (!added) {
    h.step('dodanie do koszyka');
    throw new StepFailure('site', `żaden produkt testowy nie trafił do koszyka; ostatni – ${soft}`);
  }

  // 2. Mini-cart: the request the shop's own script sends in the background, with the browser's cookies.
  h.step('mini-koszyk');
  const frag = await h.post(`${base}/?wc-ajax=get_refreshed_fragments`);
  const fd = diagnose(frag);
  if (fd) throw new StepFailure(fd.kind, fd.reason);
  let fragments = null;
  try { fragments = JSON.parse(frag.text).fragments; } catch { /* handled below */ }
  if (frag.status !== 200 || !fragments) throw new StepFailure('site', `odpowiedź nie jest poprawnym mini-koszykiem (HTTP ${frag.status})`);
  if (!JSON.stringify(fragments).includes('mini_cart_item')) throw new StepFailure('site', 'mini-koszyk jest pusty, choć produkt został dodany');
  h.checkBackground();

  // 3. Cart page.
  h.step('koszyk');
  const cart = await h.open(site.baseUrl + sc.cartPath);
  const cartMissing = await h.missing(opt.cartSelectors);
  if (cart.status() !== 200 || cartMissing.length) {
    throw new StepFailure('site', `strona koszyka niekompletna (HTTP ${cart.status()}${cartMissing.length ? `, brak: ${cartMissing.join(', ')}` : ''})`);
  }
  h.checkBackground();

  // 4. Checkout page: opened and left to settle, nothing is submitted.
  h.step('strona zamówienia');
  const recalculated = opt.checkoutRecalculates
    ? page.waitForResponse((r) => /[?&]wc-ajax=update_order_review/.test(r.url()), { timeout: h.stepTimeoutMs }).catch(() => null)
    : null;
  const checkout = await h.open(site.baseUrl + sc.checkoutPath);
  const checkoutMissing = await h.missing(opt.checkoutSelectors);
  if (checkout.status() !== 200 || checkoutMissing.length) {
    throw new StepFailure('site', `strona zamówienia niekompletna (HTTP ${checkout.status()}${checkoutMissing.length ? `, brak: ${checkoutMissing.join(', ')}` : ''})`);
  }
  if (recalculated) {
    const review = await recalculated;
    if (!review) throw new StepFailure('site', 'strona zamówienia nie przeliczyła podsumowania (skrypty strony nie wysłały zapytania update_order_review)');
    const text = await review.text().catch(() => '');
    const rd = diagnose({ status: review.status(), headers: review.headers(), text });
    if (rd) throw new StepFailure(rd.kind, `przeliczenie podsumowania zamówienia: ${rd.reason}`);
    let parsed = null;
    try { parsed = JSON.parse(text); } catch { /* handled below */ }
    if (review.status() !== 200 || !parsed || !parsed.fragments) {
      throw new StepFailure('site', `przeliczenie podsumowania zamówienia zwróciło niepoprawną odpowiedź (HTTP ${review.status()})`);
    }
  }
  h.checkBackground();
}
