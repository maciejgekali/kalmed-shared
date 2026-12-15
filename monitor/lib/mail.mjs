// Mail of a monitored site: reads the status address of the KAL-Med Mail plugin and decides whether
// the owner must be told. The address answers with numbers and times only (see the plugin's README,
// "Kontrola połączenia i odczyt stanu"); nothing personal reaches the monitor.
//
// A site takes part when its file has a "mail" block:
//   "mail": { "tokenEnv": "KALMED_MONITOR_MAIL_TOKEN_APTEKA" }
// tokenEnv names the environment variable that holds the token of the status address. The token is
// a secret of the machine, like the Telegram token: never in the repository, never in a log.
//
// A site that is not WordPress can answer in the same layout under its own address (statusPath)
// and replace the phrases that name the plugin's panel with its own ("wording", see MAIL_WORDING).

export const MAIL_DEFAULTS = {
  statusPath: '/wp-json/kalmed-mail/v1/status',
  // A message that has waited this long has failed four retries of the plugin (2, 5, 15, 30 minutes).
  queueAlarmMinutes: 60,
  // The plugin checks its connection every hour; older than this and its WP-Cron is not running.
  checkStaleMinutes: 150,
  // The status address unreadable in this many passes in a row is reported; fewer is a blip.
  unreadablePasses: 3,
  reminderMinutes: 120,
};

// The phrases of the alarms that speak about the WordPress plugin. A site file may replace any of
// them in "mail": { "wording": { ... } }, for a site whose mail works differently.
export const MAIL_WORDING = {
  // sending is false and the site says it is switched off / switched on but not fully set up
  off: 'wysyłka przez Microsoft 365 jest wyłączona; poczta idzie zwykłą drogą serwera',
  incomplete: 'wysyłka przez Microsoft 365 jest włączona, ale ustawienia są niepełne; poczta idzie zwykłą drogą serwera',
  // where the owner finds the reason of a refused sign-in, and the details of a lost message
  where: 'panel strony, Poczta',
  lostWhere: 'panel strony, Poczta, dziennik',
};

const NUMBERS = ['queueAlarmMinutes', 'checkStaleMinutes', 'unreadablePasses', 'reminderMinutes'];
export const NO_MAIL_STATS = { passes: 0, incidents: 0, unread: 0 };

export function validateMail(mail, where) {
  if (mail === undefined) return;
  if (!mail || typeof mail !== 'object' || Array.isArray(mail)) throw new Error(`${where}: mail must be an object`);
  if (!/^[A-Z][A-Z0-9_]*$/.test(mail.tokenEnv || '')) throw new Error(`${where}: mail.tokenEnv must name an environment variable (capital letters, digits and _)`);
  if (mail.statusPath !== undefined && !/^\/\S*$/.test(mail.statusPath)) throw new Error(`${where}: mail.statusPath must start with /`);
  for (const key of NUMBERS) {
    if (mail[key] !== undefined && !(Number.isFinite(mail[key]) && mail[key] > 0)) throw new Error(`${where}: mail.${key} must be a number above 0`);
  }
  if (mail.wording !== undefined) {
    if (!mail.wording || typeof mail.wording !== 'object' || Array.isArray(mail.wording)) throw new Error(`${where}: mail.wording must be an object`);
    for (const [key, text] of Object.entries(mail.wording)) {
      if (!(key in MAIL_WORDING) || typeof text !== 'string' || !text.trim()) throw new Error(`${where}: mail.wording.${key} must be one of ${Object.keys(MAIL_WORDING).join(', ')} with a text`);
    }
  }
}

const isTime = (v) => v === null || (Number.isFinite(v) && v >= 0);

// The answer must have the shape this file reads; anything else is "unreadable", not "all is well".
function wellFormed(d) {
  return !!d && typeof d === 'object'
    && typeof d.sending === 'boolean' && Number.isFinite(d.time)
    && !!d.queue && Number.isFinite(d.queue.waiting) && isTime(d.queue.oldest)
    && !!d.lost && Number.isFinite(d.lost.last_24h) && isTime(d.lost.last)
    && !!d.check && isTime(d.check.time) && [true, false, null].includes(d.check.ok)
    && !!d.journal && isTime(d.journal.last_accepted);
}

// One read of the status address, with a second try after no answer or a server error.
// Returns { ok: true, data } or { ok: false, why } (why: a few words in Polish, never the token).
export async function readMailStatus({ site, token, secretHeader = '', userAgent = '', timeoutMs = 10000, retryDelayMs = 3000 }) {
  if (!token) return { ok: false, why: `brak tokenu na maszynie monitora (zmienna ${site.mail.tokenEnv})` };
  const path = site.mail.statusPath || MAIL_DEFAULTS.statusPath;
  let why = 'brak odpowiedzi';
  for (let attempt = 1; attempt <= 2; attempt++) {
    if (attempt > 1) await new Promise((done) => setTimeout(done, retryDelayMs));
    try {
      // A new address every time: the answer must never come out of a page cache.
      const res = await fetch(`${site.baseUrl}${path}${path.includes('?') ? '&' : '?'}nc=${Date.now().toString(36)}${attempt}`, {
        headers: {
          accept: 'application/json',
          'x-kalmed-mail-token': token,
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

// What is wrong right now, as short Polish phrases. Ages are measured with the site's own clock
// (data.time), so a monitor whose clock differs from the site's does not invent a delay.
// `prev`: the mail part of the site's state; `label(ms)`: a time of day for a message.
export function mailProblems({ data, mail, prev, nowMs, label }) {
  const opts = { ...MAIL_DEFAULTS, ...mail };
  const words = { ...MAIL_WORDING, ...mail?.wording };
  const siteNow = data.time * 1000;
  const toLocal = (seconds) => label(nowMs - (siteNow - seconds * 1000));
  const problems = [];
  let checkMissingSince = null;

  if (!data.sending) {
    problems.push(data.switched_on ? words.incomplete : words.off);
    return { problems, checkMissingSince };
  }

  if (data.queue.waiting > 0 && data.queue.oldest !== null && siteNow - data.queue.oldest * 1000 >= opts.queueAlarmMinutes * 60000) {
    problems.push(`Microsoft 365 nie przyjmuje wiadomości: czeka ${data.queue.waiting}, najstarsza od ${toLocal(data.queue.oldest)} (${span(siteNow - data.queue.oldest * 1000)})`);
  }

  if (data.check.ok === false) {
    const status = Number(data.check.status) || 0;
    const failures = Number(data.check.failures) || 1;
    // A refusal (400, 401, 403) will not pass by itself; no answer or a server error may, so those wait for the second failed check.
    if ([400, 401, 403].includes(status) || failures >= 2) {
      problems.push(`Microsoft nie wydaje stronie tokenu (${status ? `HTTP ${status}` : 'brak odpowiedzi'}; nieudanych kontroli z rzędu: ${failures}). Powód: ${words.where}`);
    }
  }

  if (data.check.time === null) {
    checkMissingSince = prev?.checkMissingSince || nowMs;
    if (nowMs - checkMissingSince >= opts.checkStaleMinutes * 60000) problems.push('kontrola połączenia co godzinę nie wykonała się ani razu (WP-Cron strony nie działa?)');
  } else if (siteNow - data.check.time * 1000 >= opts.checkStaleMinutes * 60000) {
    problems.push(`kontrola połączenia co godzinę nie wykonała się od ${toLocal(data.check.time)} (WP-Cron strony nie działa?)`);
  }

  return { problems, checkMissingSince };
}

// One pass for one site. Takes the previous mail state and the read, returns:
//   state    – the new mail state as it stands if no message is delivered;
//   messages – [{ text, delivered(state) }]: what to send, and what to note once it was sent
//              (an alarm that Telegram refused goes out again with the next pass);
//   summary  – a few words for the log;
//   down     – a problem is on (after this pass).
// `siteFailed`: the site's own checks failed in this pass. Then the mail is not judged at all: an
// unreadable address is no news, and the alarm about the site is already out.
export function judgeMail({ site, read, prev, siteFailed, nowMs, label }) {
  const opts = { ...MAIL_DEFAULTS, ...site.mail };
  const words = { ...MAIL_WORDING, ...site.mail?.wording };
  const state = { down: false, unreadable: 0, lostSeen: 0, ...prev, stats: { ...NO_MAIL_STATS, ...prev?.stats } };
  const messages = [];
  if (siteFailed) return { state, messages, summary: 'nie oceniana (strona nie działa)', down: state.down };

  state.stats.passes += 1;
  let problems = [];
  let summary;

  if (!read.ok) {
    state.unreadable += 1;
    state.stats.unread += 1;
    state.lastWhy = read.why;
    summary = `stan nieodczytany (${read.why}), z rzędu: ${state.unreadable}`;
    if (state.unreadable < opts.unreadablePasses) return { state, messages, summary, down: state.down };
    problems = [`monitor nie może odczytać stanu poczty (${read.why}); przejść z rzędu: ${state.unreadable}`];
  } else {
    const d = read.data;
    state.unreadable = 0;
    delete state.lastWhy;
    const judged = mailProblems({ data: d, mail: site.mail, prev, nowMs, label });
    problems = judged.problems;
    if (judged.checkMissingSince) state.checkMissingSince = judged.checkMissingSince; else delete state.checkMissingSince;
    state.last = {
      at: nowMs,
      sending: d.sending,
      waiting: d.queue.waiting,
      lost24: d.lost.last_24h,
      lastAccepted: d.journal.last_accepted === null ? null : nowMs - (d.time - d.journal.last_accepted) * 1000,
      checkOk: d.check.ok,
      checkAt: d.check.time === null ? null : nowMs - (d.time - d.check.time) * 1000,
      secretDays: Number.isFinite(d.secret_days_left) ? d.secret_days_left : null,
    };
    summary = `${d.sending ? 'wysyłka włączona' : 'WYSYŁKA WYŁĄCZONA'}, w kolejce ${d.queue.waiting}, utracone w 24 godz. ${d.lost.last_24h}, kontrola ${d.check.ok === true ? 'OK' : d.check.ok === false ? 'NIEUDANA' : 'brak'}`;

    // A lost message is an event, not a state: told once, no "works again" afterwards.
    const lostLast = d.lost.last || 0;
    if (d.lost.last_24h > 0 && lostLast > (state.lostSeen || 0)) {
      messages.push({
        text: `🔴 ${site.name}: poczta – wiadomość nie została wysłana i przepadła (ostatnia ${label(nowMs - (d.time - lostLast) * 1000)}; w ostatnich 24 godz.: ${d.lost.last_24h}). Szczegóły: ${words.lostWhere}.`,
        delivered: (s) => { s.lostSeen = lostLast; },
      });
    }
  }

  if (problems.length) {
    state.problems = problems;
    if (!state.down) {
      state.down = true;
      state.since = nowMs;
      state.stats.incidents += 1;
      delete state.lastAlertAt;
      messages.push({ text: `🔴 ${site.name}: poczta – ${problems.join('; ')}.\nGodzina: ${label(nowMs)}.`, delivered: (s) => { s.lastAlertAt = nowMs; } });
    } else if (nowMs - (state.lastAlertAt || 0) >= opts.reminderMinutes * 60000) {
      messages.push({ text: `🔴 ${site.name}: poczta nadal – ${problems.join('; ')}.\nOd ${label(state.since)} (${span(nowMs - state.since)}).`, delivered: (s) => { s.lastAlertAt = nowMs; } });
    }
    summary = `KŁOPOT: ${problems.join('; ')}`;
  } else if (state.down) {
    // Stays "down" until the good news is delivered, so a refused message is sent again.
    messages.push({
      text: `🟢 ${site.name}: poczta znów działa. Kłopot trwał ok. ${span(nowMs - state.since)} (od ${label(state.since)}).`,
      delivered: (s) => { s.down = false; delete s.since; delete s.lastAlertAt; delete s.problems; },
    });
  }

  return { state, messages, summary, down: state.down && problems.length > 0 };
}

// One line of the morning report for the mail of one site.
export function mailReportLine(site, state, label) {
  const host = new URL(site.baseUrl).host;
  const s = { ...NO_MAIL_STATS, ...state?.stats };
  if (state?.down) return { level: 2, text: `Poczta ${host} – KŁOPOT trwa od ${label(state.since)}: ${(state.problems || []).join('; ')}` };
  const l = state?.last;
  if (!l) return { level: 1, text: `Poczta ${host} – stanu nie udało się odczytać${state?.lastWhy ? ` (${state.lastWhy})` : ''}` };
  const parts = [
    l.lastAccepted === null ? 'żadnej przyjętej wiadomości w dzienniku' : `ostatnia wiadomość przyjęta ${label(l.lastAccepted)}`,
    `w kolejce: ${l.waiting}`,
    `utraconych w ostatnich 24 godz.: ${l.lost24}`,
    l.checkAt === null ? 'kontrola połączenia: jeszcze nie wykonana' : `kontrola połączenia ${label(l.checkAt)}: ${l.checkOk ? 'OK' : 'nieudana'}`,
  ];
  if (s.incidents) parts.push(`kłopotów od poprzedniego raportu: ${s.incidents}`);
  if (s.unread) parts.push(`przejść bez odczytu stanu: ${s.unread} z ${s.passes}`);
  if (l.secretDays !== null && l.secretDays <= 30) parts.push(`hasło aplikacji w Microsoft Entra wygasa za ${l.secretDays} dni`);
  const attention = l.lost24 > 0 || l.waiting > 0 || s.incidents > 0 || s.unread > 0 || l.checkOk === false || (l.secretDays !== null && l.secretDays <= 14);
  return { level: attention ? 1 : 0, text: `Poczta ${host} – ${attention ? 'uwaga' : 'działa'}: ${parts.join('; ')}` };
}
