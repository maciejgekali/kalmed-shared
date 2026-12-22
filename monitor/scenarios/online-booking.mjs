// Scenario "online-booking": an anonymous visitor walks the online booking of the clinic's EHR app
// (kalmedpro.co.uk/booking) in a real browser: clinic -> specialist -> visit mode -> service ->
// calendar -> day -> time -> the form with the attendee's details. A site file can name one clinic
// to walk ("clinic"); without it the clinics are tried in the order of the page.
// A clinic that lets a patient choose several services at once shows the services as check boxes
// with a "Continue" button: there the first service is ticked and "Continue" opens the calendar.
// It stops at that form. It types nothing, submits nothing and never asks for the verification
// code: the code, the temporary hold of the time slot and the e-mail all happen only after the
// human check of the form, which the monitor cannot pass. So a pass leaves nothing in the calendar.

import { diagnose, StepFailure } from '../lib/common.mjs';

export const wording = {
  down: 'rezerwacja online nie działa',
  still: 'awaria rezerwacji online',
  up: 'rezerwacja online znów działa',
};

export const defaults = {
  path: '/booking',
  // The address the page asks for its data: without parameters the clinics, specialists and
  // services; with practitionerId the working hours and taken times of one specialist.
  dataPath: '/api/public/schedule',
  // The one clinic to walk, by the name the page shows (or its id); null = every clinic in the
  // order of the page. One clinic keeps a pass short and cheap: each calendar request makes the
  // app read that specialist's appointments.
  clinic: null,
  // A specialist with no free time is normal (fully booked, on leave), so the next one is tried.
  // Each try is a new visit of the page and one calendar request per month looked at.
  maxPractitioners: 8,
  months: 2,
  // No free time with any specialist tried: "fail" = patients cannot book anything, report it;
  // "ok" = the walk ends at the calendar and that is good enough.
  noFreeSlot: 'fail',
  selectors: {
    clinic: '[data-testid="booking-clinic"]',
    practitioner: '[data-testid="booking-practitioner"]',
    mode: '[data-testid="booking-mode"]',
    service: '[data-testid="booking-service"]',
    // Only on the services screen of a clinic with several services per booking
    continue: '[data-testid="booking-continue"]',
    calendar: '[data-testid="booking-calendar"]',
    nextMonth: '[data-testid="booking-next-month"]',
    day: '[data-testid="booking-day"]',
    slot: '[data-testid="booking-slot"]',
    nextStep: '[data-testid="booking-next-step"]',
    details: '[data-testid="booking-details"]',
    email: '[data-testid="booking-details"] input[type="email"]',
    sendCode: '[data-testid="booking-send-code"]',
  },
};

export function validate(sc) {
  for (const key of ['path', 'dataPath']) {
    if (sc[key] !== undefined && !/^\/\S*$/.test(sc[key])) throw new Error(`scenario online-booking: ${key} must start with /`);
  }
  for (const key of ['maxPractitioners', 'months']) {
    if (sc[key] !== undefined && !(Number.isInteger(sc[key]) && sc[key] >= 1 && sc[key] <= 24)) throw new Error(`scenario online-booking: ${key} must be a whole number from 1 to 24`);
  }
  if (sc.clinic !== undefined && sc.clinic !== null && !(typeof sc.clinic === 'string' && sc.clinic.trim())) throw new Error('scenario online-booking: clinic must be the name or the id of a clinic');
  if (sc.noFreeSlot !== undefined && !['fail', 'ok'].includes(sc.noFreeSlot)) throw new Error('scenario online-booking: noFreeSlot must be "fail" or "ok"');
  if (sc.selectors !== undefined) {
    if (!sc.selectors || typeof sc.selectors !== 'object' || Array.isArray(sc.selectors)) throw new Error('scenario online-booking: selectors must be an object');
    for (const [key, value] of Object.entries(sc.selectors)) {
      if (!(key in defaults.selectors) || typeof value !== 'string' || !value) throw new Error(`scenario online-booking: unknown or empty selector "${key}"`);
    }
  }
}

// The services the page offers for a visit mode (the same rule as the page itself uses).
const fits = (service, mode) => (mode === 'in-person'
  ? ['In-Person', 'Both'].includes(service.visitType)
  : mode === 'remote' ? ['Online', 'Both'].includes(service.visitType) : true);

// What the page will show after a click on this specialist: which mode button to press (null =
// the page asks for no mode) and whether any service is then offered.
function planFor(p) {
  const services = Array.isArray(p.services) ? p.services : [];
  if (p.modeInPerson && p.modeOnline) {
    if (services.some((s) => fits(s, 'in-person'))) return { modeButton: 0, hasService: true };
    return { modeButton: 1, hasService: services.some((s) => fits(s, 'remote')) };
  }
  const only = p.modeInPerson ? 'in-person' : p.modeOnline ? 'remote' : 'any';
  return { modeButton: null, hasService: services.some((s) => fits(s, only)) };
}

// The [clinic, specialist] pairs in the order the page lists them, as positions of their buttons.
// With "only" (a clinic's name or id) the pairs of that one clinic.
const same = (a, b) => String(a ?? '').trim().toLowerCase() === String(b ?? '').trim().toLowerCase();
function candidates(data, only) {
  const out = [];
  data.clinics.forEach((clinic, clinicAt) => {
    if (only && !same(clinic.name, only) && !same(clinic.id, only)) return;
    const ids = Array.isArray(clinic.practitionerIds) ? clinic.practitionerIds : [];
    data.practitioners.filter((p) => ids.includes(p.id)).forEach((p, practitionerAt) => {
      // The same specialist listed in a second clinic is the same calendar: not tried twice.
      if (!out.some((c) => c.id === p.id)) out.push({ id: p.id, clinicAt, practitionerAt, ...planFor(p) });
    });
  });
  return out;
}

export async function run({ page, site, sc, h }) {
  const opt = { ...defaults, ...sc, selectors: { ...defaults.selectors, ...sc.selectors } };
  const sel = opt.selectors;
  const dataPath = (r) => { try { return new URL(r.url()).pathname === opt.dataPath; } catch { return false; } };
  const isStart = (r) => dataPath(r) && !new URL(r.url()).searchParams.has('practitionerId');
  const isCalendar = (r) => dataPath(r) && new URL(r.url()).searchParams.has('practitionerId');

  // An answer of the app to one of the page's own requests, as { json } or a failure.
  const answer = async (waiting, what) => {
    const res = await waiting;
    if (!res) throw new StepFailure('site', `strona nie pobrała danych (${what}); możliwy błąd skryptów strony`);
    const text = await res.text().catch(() => '');
    const d = diagnose({ status: res.status(), headers: res.headers(), text });
    if (d) throw new StepFailure(d.kind, `${what}: ${d.reason}`);
    if (res.status() !== 200) throw new StepFailure('site', `${what}: HTTP ${res.status()}`);
    try { return JSON.parse(text); } catch { throw new StepFailure('site', `${what}: odpowiedź nie jest w formacie JSON`); }
  };
  const shown = async (selector, what) => {
    const found = await page.locator(selector).first().waitFor({ state: 'visible', timeout: h.stepTimeoutMs }).then(() => true, () => false);
    if (!found) throw new StepFailure('site', `strona nie pokazała: ${what}`);
  };

  // The booking page with its data. Opened anew for every specialist tried.
  const openBooking = async () => {
    h.step('strona rezerwacji');
    const waiting = page.waitForResponse(isStart, { timeout: h.stepTimeoutMs }).catch(() => null);
    const res = await h.open(site.baseUrl + opt.path);
    if (res.status() !== 200) throw new StepFailure('site', `strona zwraca HTTP ${res.status()} zamiast 200`);
    const data = await answer(waiting, 'lista przychodni i specjalistów');
    if (!Array.isArray(data.clinics) || !Array.isArray(data.practitioners)) throw new StepFailure('site', 'lista przychodni i specjalistów: odpowiedź w nieznanym układzie');
    if (data.clinics.length === 0) throw new StepFailure('site', 'rezerwacja nie ma żadnej przychodni do wyboru');
    if (data.practitioners.length === 0) throw new StepFailure('site', 'rezerwacja nie ma żadnego specjalisty do wyboru');
    return data;
  };

  const start = await openBooking();
  if (opt.clinic && !start.clinics.some((k) => same(k.name, opt.clinic) || same(k.id, opt.clinic))) {
    throw new StepFailure('site', `rezerwacja nie ma przychodni „${opt.clinic}” (wyłączona albo zmieniona nazwa)`);
  }
  let list = candidates(start, opt.clinic);
  if (list.length === 0) {
    throw new StepFailure('site', opt.clinic
      ? `przychodnia „${opt.clinic}” nie ma specjalisty z włączoną rezerwacją online`
      : 'żadna przychodnia nie ma specjalisty z włączoną rezerwacją online');
  }
  list = list.slice(0, opt.maxPractitioners);
  let withoutService = 0;

  for (let i = 0; i < list.length; i++) {
    const c = list[i];
    if (i > 0) await openBooking();

    h.step('wybór przychodni');
    await shown(sel.clinic, 'listy przychodni');
    await page.locator(sel.clinic).nth(c.clinicAt).click();

    h.step('wybór specjalisty');
    await shown(sel.practitioner, 'listy specjalistów');
    await page.locator(sel.practitioner).nth(c.practitionerAt).click();

    h.step('wybór usługi');
    if (c.modeButton !== null) {
      await shown(sel.mode, 'wyboru trybu wizyty');
      await page.locator(sel.mode).nth(c.modeButton).click();
    }
    // A specialist without any service set up for online booking: nothing to book, try the next one.
    if (!c.hasService) { withoutService += 1; continue; }
    await shown(sel.service, 'listy usług');
    let calendar = page.waitForResponse(isCalendar, { timeout: h.stepTimeoutMs }).catch(() => null);
    await page.locator(sel.service).first().click();
    // Several services per booking: the click above only ticked the first service, and the calendar
    // opens after "Continue". The button is on the screen from the start (inactive until a service
    // is ticked), so its presence tells the two kinds of screen apart without waiting.
    const further = page.locator(sel.continue);
    if (await further.count()) {
      const pressed = await further.first().click({ timeout: h.stepTimeoutMs }).then(() => true, () => false);
      if (!pressed) throw new StepFailure('site', 'po zaznaczeniu usługi przycisk „Continue” jest nieczynny (nie da się przejść do kalendarza)');
    }

    h.step('kalendarz');
    const free = page.locator(`${sel.day}:not([disabled])`);
    let found = false;
    for (let month = 1; month <= opt.months; month++) {
      if (month > 1) {
        calendar = page.waitForResponse(isCalendar, { timeout: h.stepTimeoutMs }).catch(() => null);
        await page.locator(sel.nextMonth).click();
      }
      const times = await answer(calendar, 'terminy specjalisty');
      if (!Array.isArray(times.blocks) || !Array.isArray(times.appointments)) throw new StepFailure('site', 'terminy specjalisty: odpowiedź w nieznanym układzie');
      await shown(sel.calendar, 'kalendarza');
      h.checkBackground();
      if (await free.count()) { found = true; break; }
    }
    if (!found) continue;

    h.step('wybór terminu');
    await free.first().click();
    await shown(sel.slot, 'godzin wybranego dnia');
    await page.locator(sel.slot).first().click();
    await shown(sel.nextStep, 'przycisku przejścia dalej');
    await page.locator(sel.nextStep).click();

    // The last screen the monitor may see. Nothing is typed and the button is never pressed.
    h.step('dane pacjenta');
    await shown(sel.details, 'formularza z danymi pacjenta');
    const missing = await h.missing([sel.email, sel.sendCode]);
    if (missing.length) throw new StepFailure('site', `formularz z danymi pacjenta niekompletny, brak: ${missing.join(', ')}`);
    if (!(await page.locator(sel.sendCode).isDisabled())) {
      throw new StepFailure('site', 'przycisk wysyłki kodu jest czynny przy pustym formularzu (kod dałoby się zamówić bez danych pacjenta)');
    }
    h.checkBackground();
    return;
  }

  h.step('kalendarz');
  h.checkBackground();
  if (opt.noFreeSlot === 'ok') return;
  const tried = list.length - withoutService;
  throw new StepFailure('site', tried === 0
    ? `żaden z ${list.length} sprawdzonych specjalistów nie ma usługi do rezerwacji online`
    : `brak wolnego terminu: sprawdzono specjalistów: ${tried}, miesięcy kalendarza: ${opt.months}${withoutService ? ` (bez usługi do rezerwacji: ${withoutService})` : ''}`);
}
