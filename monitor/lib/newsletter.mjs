// Newsletter of a monitored site: reads the status address of the site's mass sending and decides
// whether the owner must be told. A sending of a whole list takes days and stops by itself when
// the mail service refuses it; nobody sees that outside the site's panel. The address answers with
// numbers and times only (layout: README.md, "Newsletter strony"); no address of a subscriber
// reaches the monitor.
//
// A site takes part when its file has a "newsletter" block:
//   "newsletter": { "tokenEnv": "KALMED_MONITOR_NEWSLETTER_TOKEN_KALMED" }
// tokenEnv names the environment variable that holds the token of the status address. The token is
// a secret of the machine, like the Telegram token: never in the repository, never in a log.
//
// Unlike the mail of a site, a newsletter in trouble is news for the owner and not a failure of the
// site: the pass keeps its exit code and the heartbeat stays good. A sending may stay paused for
// days by the owner's own choice, and a heartbeat that fails all that time would hide a dead monitor.

export const NEWSLETTER_DEFAULTS = {
  statusPath: '/wp-json/kalmed-newsletter/v1/status',
  // A queue that is free to send (inside its hours, under its daily cap, not asked to wait) and
  // has not moved for this long stands still. Measured between passes of the monitor, not from the
  // time of the last message: a queue that has just been let go again is given the same time.
  standstillMinutes: 25,
  // The status address unreadable in this many passes in a row is reported; fewer is a blip.
  unreadablePasses: 3,
  // A lasting problem is repeated this often, and only while the site says its sending hours are on.
  reminderMinutes: 180,
};

const NUMBERS = ['standstillMinutes', 'unreadablePasses', 'reminderMinutes'];
export const NO_NEWSLETTER_STATS = { passes: 0, incidents: 0, unread: 0, ended: 0 };
const ACTIVE = ['running', 'paused'];
const COUNTS = ['total', 'sent', 'waiting', 'failed', 'unknown', 'skipped', 'cancelled'];

export function validateNewsletter(block, where) {
  if (block === undefined) return;
  if (!block || typeof block !== 'object' || Array.isArray(block)) throw new Error(`${where}: newsletter must be an object`);
  if (!/^[A-Z][A-Z0-9_]*$/.test(block.tokenEnv || '')) throw new Error(`${where}: newsletter.tokenEnv must name an environment variable (capital letters, digits and _)`);
  if (block.statusPath !== undefined && !/^\/\S*$/.test(block.statusPath)) throw new Error(`${where}: newsletter.statusPath must start with /`);
  for (const key of NUMBERS) {
    if (block[key] !== undefined && !(Number.isFinite(block[key]) && block[key] > 0)) throw new Error(`${where}: newsletter.${key} must be a number above 0`);
  }
}

const isTime = (v) => typeof v === 'string' && Number.isFinite(Date.parse(v));
const isTimeOrNull = (v) => v === null || isTime(v);
const isCount = (v) => Number.isInteger(v) && v >= 0;

// The answer must have the shape this file reads; anything else is "unreadable", not "all is well".
function wellFormed(d) {
  if (!d || typeof d !== 'object' || typeof d.module !== 'boolean' || !isTime(d.time)) return false;
  if (!d.module) return true;
  if (typeof d.inside_send_hours !== 'boolean' || !isCount(d.daily_cap) || !isCount(d.sent_last_24h)) return false;
  const c = d.campaign;
  if (c === null) return true;
  return !!c && typeof c === 'object' && typeof c.state === 'string' && typeof c.reason === 'string'
    && COUNTS.every((key) => isCount(c[key]))
    && isTimeOrNull(c.started) && isTimeOrNull(c.finished) && isTimeOrNull(c.wait_until) && isTimeOrNull(c.last_sent);
}

// One read of the status address, with a second try after no answer or a server error.
// Returns { ok: true, data } or { ok: false, why } (why: a few words in Polish, never the token).
export async function readNewsletterStatus({ site, token, secretHeader = '', userAgent = '', timeoutMs = 10000, retryDelayMs = 3000 }) {
  if (!token) return { ok: false, why: `brak tokenu na maszynie monitora (zmienna ${site.newsletter.tokenEnv})` };
  const path = site.newsletter.statusPath || NEWSLETTER_DEFAULTS.statusPath;
  let why = 'brak odpowiedzi';
  for (let attempt = 1; attempt <= 2; attempt++) {
    if (attempt > 1) await new Promise((done) => setTimeout(done, retryDelayMs));
    try {
      // A new address every time: the answer must never come out of a page cache.
      const res = await fetch(`${site.baseUrl}${path}${path.includes('?') ? '&' : '?'}nc=${Date.now().toString(36)}${attempt}`, {
        headers: {
          accept: 'application/json',
          'x-kalmed-newsletter-token': token,
          ...(userAgent ? { 'user-agent': userAgent } : {}),
          ...(secretHeader ? { 'x-kalmed-monitor': secretHeader } : {}),
        },
        redirect: 'manual',
        signal: AbortSignal.timeout(timeoutMs),
      });
      const text = await res.text().catch(() => '');
      if (res.status >= 500) { why = `HTTP ${res.status}`; continue; }
      if (res.status !== 200) return { ok: false, why: `HTTP ${res.status}` };
      let data;
      try { data = JSON.parse(text); } catch { return { ok: false, why: 'odpowiedź nie jest w formacie JSON' }; }
      return wellFormed(data) ? { ok: true, data } : { ok: false, why: 'odpowiedź w nieznanym układzie' };
    } catch (err) {
      why = err?.name === 'TimeoutError' ? `brak odpowiedzi w ${Math.round(timeoutMs / 1000)} s` : 'brak połączenia';
    }
  }
  return { ok: false, why };
}

function span(ms) {
  const m = Math.max(1, Math.round(ms / 60000));
  return m < 120 ? `${m} min` : `${Math.floor(m / 60)} godz. ${m % 60} min`;
}

// The reason of a pause as the site gives it (it may quote the mail service). The site already
// takes addresses out; anything that still looks like one is taken out here as well.
function clean(reason) {
  return String(reason || '').replace(/\S*@\S*/g, '[adres]').replace(/\s+/g, ' ').trim().slice(0, 200);
}

// One pass for one site. Takes the previous newsletter state and the read, returns:
//   state    – the new state as it stands if no message is delivered;
//   messages – [{ text, delivered(state) }]: what to send, and what to note once it was sent
//              (a message that Telegram refused goes out again with the next pass);
//   summary  – a few words for the log;
//   down     – a problem is on (after this pass).
// `siteFailed`: the site's own checks failed in this pass. Then the newsletter is not judged at all:
// an unreadable address is no news, and the alarm about the site is already out.
// Ages are measured with the site's own clock (data.time), so a monitor whose clock differs from
// the site's does not invent a delay; `label(ms)` gives a time of day for a message.
export function judgeNewsletter({ site, read, prev, siteFailed, nowMs, label }) {
  const opts = { ...NEWSLETTER_DEFAULTS, ...site.newsletter };
  const state = { down: false, unreadable: 0, ...prev, stats: { ...NO_NEWSLETTER_STATS, ...prev?.stats } };
  const messages = [];
  const name = `${site.name}: newsletter`;
  if (siteFailed) return { state, messages, summary: 'nie oceniany (strona nie działa)', down: state.down };

  state.stats.passes += 1;
  const everyMs = opts.reminderMinutes * 60000;
  let problems = [];
  let summary;
  // A sentence about the sending as it stands, for the good news after a problem.
  let standing = '';
  // Reminders go out only while the site says its sending hours are on: not at night.
  let remind = false;

  if (!read.ok) {
    state.unreadable += 1;
    state.stats.unread += 1;
    state.lastWhy = read.why;
    summary = `stan nieodczytany (${read.why}), z rzędu: ${state.unreadable}`;
    if (state.unreadable < opts.unreadablePasses) return { state, messages, summary, down: state.down };
    problems = [`monitor nie może odczytać stanu wysyłki (${read.why}); przejść z rzędu: ${state.unreadable}`];
  } else {
    const d = read.data;
    const siteNow = Date.parse(d.time);
    const toMs = (iso) => (iso === null ? null : nowMs - (siteNow - Date.parse(iso)));
    state.unreadable = 0;
    delete state.lastWhy;
    remind = d.inside_send_hours === true;
    const c = d.module ? d.campaign : null;

    if (!d.module) problems.push('moduł newslettera nie jest wczytany na stronie');

    if (!c) {
      summary = d.module ? 'żadnej wysyłki' : 'moduł nie jest wczytany';
      state.last = { at: nowMs, state: null };
      delete state.stillSince;
      delete state.stillMark;
    } else {
      // Another sending than the one seen so far: what was told about the old one no longer counts.
      const id = `${c.issue || ''}|${c.started}`;
      if (state.campaign !== id) {
        state.campaign = id;
        state.active = false;
        state.toldFailed = 0;
        state.toldUnknown = 0;
        for (const key of ['toldAt', 'toldWait', 'toldWaitAt', 'stillSince', 'stillMark']) delete state[key];
      }

      const counts = `wysłane ${c.sent} z ${c.total}, czeka ${c.waiting}`;
      const waitOn = c.wait_until !== null && Date.parse(c.wait_until) > siteNow;
      const capOn = d.sent_last_24h >= d.daily_cap;
      const free = c.state === 'running' && d.inside_send_hours && !waitOn && !capOn && c.waiting > 0;

      if (c.state === 'paused') {
        const reason = clean(c.reason);
        problems.push(`wysyłka jest wstrzymana${reason ? ` (${reason.replace(/\.$/, '')})` : ''}; ${counts}`);
      }

      if (free) {
        // Any number that changed means the queue moved since the previous pass.
        const mark = [c.sent, c.waiting, c.failed, c.unknown, c.skipped].join('/');
        if (!(state.stillSince && state.stillMark === mark)) {
          state.stillSince = nowMs;
          state.stillMark = mark;
        }
        if (nowMs - state.stillSince >= opts.standstillMinutes * 60000) {
          problems.push(`kolejka stoi: od ${label(state.stillSince)} nic nie wyszło, a nic wysyłki nie wstrzymuje (${counts}; WP-Cron strony nie działa?)`);
        }
      } else {
        delete state.stillSince;
        delete state.stillMark;
      }

      // Messages that did not leave are events: told when their number grows, at first at once,
      // later no more often than a reminder, so a row of refusals is one message and not twenty.
      const grew = c.failed > (state.toldFailed || 0) || c.unknown > (state.toldUnknown || 0);
      const first = !(state.toldFailed || state.toldUnknown);
      if (grew && (first || nowMs - (state.toldAt || 0) >= everyMs)) {
        messages.push({
          text: `🟠 ${name} – wiadomości, które nie wyszły: nieudane ${c.failed}, niepewne ${c.unknown} (${counts}).${c.unknown ? ' Niepewna to wiadomość bez odpowiedzi Microsoft 365: nie wiadomo, czy doszła.' : ''}${c.state === 'running' ? ' Wysyłka idzie dalej.' : ''} Szczegóły: panel strony, Newsletter.`,
          delivered: (s) => { s.toldFailed = c.failed; s.toldUnknown = c.unknown; s.toldAt = nowMs; },
        });
      }

      // The mail service asked the site to wait: the sending goes on by itself, the owner hears of it once.
      if (c.state === 'running' && waitOn && state.toldWait !== c.wait_until && nowMs - (state.toldWaitAt || 0) >= everyMs) {
        messages.push({
          text: `🟠 ${name} – Microsoft 365 poprosił o przerwę do ${label(toMs(c.wait_until))}; wysyłka ruszy dalej sama (${counts}).`,
          delivered: (s) => { s.toldWait = c.wait_until; s.toldWaitAt = nowMs; },
        });
      }

      // The end of a sending the monitor saw at work is told once.
      if (ACTIVE.includes(c.state)) {
        state.active = true;
      } else if (state.active) {
        const when = c.finished === null ? '' : ` ${label(toMs(c.finished))}`;
        const text = c.state === 'finished'
          ? `${c.failed || c.unknown ? '🟡' : '🟢'} ${name} – wysyłka zakończona${when}: wysłane ${c.sent} z ${c.total}, nieudane ${c.failed}, niepewne ${c.unknown}, pominięte ${c.skipped}.`
          : `🟠 ${name} – wysyłka przerwana przed końcem${when}: wysłane ${c.sent} z ${c.total}, nie dostało ${c.cancelled}, nieudane ${c.failed}, niepewne ${c.unknown}, pominięte ${c.skipped}.`;
        messages.push({ text, delivered: (s) => { s.active = false; s.stats.ended += 1; } });
      }

      state.last = {
        at: nowMs,
        state: c.state,
        total: c.total,
        sent: c.sent,
        waiting: c.waiting,
        failed: c.failed,
        unknown: c.unknown,
        skipped: c.skipped,
        cancelled: c.cancelled,
        lastSent: toMs(c.last_sent),
        finished: toMs(c.finished),
      };

      const tail = `, nieudane ${c.failed}, niepewne ${c.unknown}`;
      if (c.state === 'running') {
        const note = capOn ? ' (limit dobowy wyczerpany)' : waitOn ? ' (przerwa na prośbę Microsoft 365)' : d.inside_send_hours ? '' : ' (poza godzinami wysyłki)';
        summary = `wysyłka trwa, ${counts}${tail}, w 24 godz. ${d.sent_last_24h} z ${d.daily_cap}${note}`;
        standing = `Wysyłka trwa: ${counts}.`;
      } else if (c.state === 'paused') {
        summary = `wysyłka wstrzymana, ${counts}${tail}`;
      } else {
        summary = `ostatnia wysyłka ${c.state === 'finished' ? 'zakończona' : 'przerwana przed końcem'}, wysłane ${c.sent} z ${c.total}${tail}`;
      }
    }
  }

  if (problems.length) {
    state.problems = problems;
    if (!state.down) {
      state.down = true;
      state.since = nowMs;
      state.stats.incidents += 1;
      delete state.lastAlertAt;
      messages.push({ text: `🔴 ${name} – ${problems.join('; ')}.\nGodzina: ${label(nowMs)}.`, delivered: (s) => { s.lastAlertAt = nowMs; } });
    } else if (!state.lastAlertAt || (remind && nowMs - state.lastAlertAt >= everyMs)) {
      // The first alarm that Telegram refused goes out again at once, whatever the hour.
      messages.push({ text: `🔴 ${name} nadal – ${problems.join('; ')}.\nOd ${label(state.since)} (${span(nowMs - state.since)}).`, delivered: (s) => { s.lastAlertAt = nowMs; } });
    }
    summary = `KŁOPOT: ${problems.join('; ')}`;
  } else if (state.down) {
    // Stays "down" until the good news is delivered, so a refused message is sent again.
    messages.push({
      text: `🟢 ${name} – kłopot minął. Trwał ok. ${span(nowMs - state.since)} (od ${label(state.since)}).${standing ? ` ${standing}` : ''}`,
      delivered: (s) => { s.down = false; delete s.since; delete s.lastAlertAt; delete s.problems; },
    });
  }

  return { state, messages, summary, down: state.down && problems.length > 0 };
}

// One line of the morning report for the newsletter of one site, or null when there is nothing to
// say: no sending is on, none ended since the previous report and nothing went wrong.
export function newsletterReportLine(site, state, label) {
  const host = new URL(site.baseUrl).host;
  const s = { ...NO_NEWSLETTER_STATS, ...state?.stats };
  if (state?.down) return { level: 2, text: `Newsletter ${host} – KŁOPOT trwa od ${label(state.since)}: ${(state.problems || []).join('; ')}` };
  const l = state?.last;
  if (!l) return state?.lastWhy ? { level: 1, text: `Newsletter ${host} – stanu wysyłki nie udało się odczytać (${state.lastWhy})` } : null;
  const extra = [];
  if (s.incidents) extra.push(`kłopotów od poprzedniego raportu: ${s.incidents}`);
  if (s.unread) extra.push(`przejść bez odczytu stanu: ${s.unread} z ${s.passes}`);
  const active = ACTIVE.includes(l.state);
  if (!active && !s.ended && !extra.length) return null;
  if (l.state === null) return { level: 1, text: `Newsletter ${host} – żadnej wysyłki; ${extra.join('; ')}` };

  const trouble = l.failed > 0 || l.unknown > 0 || extra.length > 0;
  if (active) {
    const parts = [
      `wysłane ${l.sent} z ${l.total}`,
      `czeka ${l.waiting}`,
      `nieudane ${l.failed}`,
      `niepewne ${l.unknown}`,
      l.lastSent === null ? 'żadna wiadomość jeszcze nie wyszła' : `ostatnia wiadomość ${label(l.lastSent)}`,
      ...extra,
    ];
    const attention = trouble || l.state === 'paused';
    return { level: attention ? 1 : 0, text: `Newsletter ${host} – ${attention ? 'uwaga, ' : ''}wysyłka ${l.state === 'paused' ? 'wstrzymana' : 'trwa'}: ${parts.join('; ')}` };
  }
  const done = l.state === 'finished';
  const parts = [
    `wysłane ${l.sent} z ${l.total}`,
    ...(done ? [] : [`nie dostało ${l.cancelled}`]),
    `nieudane ${l.failed}`,
    `niepewne ${l.unknown}`,
    `pominięte ${l.skipped}`,
    ...extra,
  ];
  return { level: trouble || !done ? 1 : 0, text: `Newsletter ${host} – wysyłka ${done ? 'zakończona' : 'przerwana przed końcem'}${l.finished === null ? '' : ` ${label(l.finished)}`}: ${parts.join('; ')}` };
}
