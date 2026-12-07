// WordPress core of a monitored site: tells the owner that a new release is out before the host
// installs it by itself, and that the installed version has changed.
//
// A site takes part when its file has a "wordpress" block:
//   "wordpress": { "autoUpdateHours": 72 }
// autoUpdateHours (optional): the host installs a new release by itself this many hours after it
// came out (SiteGround: at most 72). Without it the messages name no date.
//
// Two sources, neither needs a secret:
// - the installed version: the <meta name="generator" content="WordPress x.y.z"> tag of the pages the
//   browser opens anyway (no extra request to the site);
// - the newest version: wordpress.org, asked at most once per `checkMinutes` for all sites together.
//   The request carries nothing about the monitored sites: no address, no version, no own user agent.
//
// Nothing here is an alarm: a new release never fails a pass or the heartbeat.

export const WORDPRESS_DEFAULTS = {
  apiUrl: 'https://api.wordpress.org/core/version-check/1.7/',
  // The release package: its Last-Modified header is taken as the time of the release.
  releaseUrl: 'https://downloads.wordpress.org/release/wordpress-{version}.zip',
  checkMinutes: 60,
  timeoutMs: 10000,
  // The newest version unread for this long is said in the morning report.
  staleHours: 48,
};

const VERSION_RE = /^\d+\.\d+(?:\.\d+)?$/;

export function validateWordpress(wp, where) {
  if (wp === undefined) return;
  if (!wp || typeof wp !== 'object' || Array.isArray(wp)) throw new Error(`${where}: wordpress must be an object`);
  if (wp.autoUpdateHours !== undefined && !(Number.isFinite(wp.autoUpdateHours) && wp.autoUpdateHours > 0)) {
    throw new Error(`${where}: wordpress.autoUpdateHours must be a number above 0`);
  }
}

const parts = (v) => String(v).split('.').map(Number).concat(0, 0).slice(0, 3);

// Below 0: a is older than b.
export function compareVersions(a, b) {
  const x = parts(a);
  const y = parts(b);
  for (let i = 0; i < 3; i++) if (x[i] !== y[i]) return x[i] - y[i];
  return 0;
}

// 7.1.5 -> 7.2 is a major release, 7.1.5 -> 7.1.6 a minor one.
const isMajor = (from, to) => parts(from)[0] !== parts(to)[0] || parts(from)[1] !== parts(to)[1];
const kind = (from, to) => (isMajor(from, to) ? 'wydanie główne' : 'wydanie poprawkowe');

// The WordPress version a page states about itself, or null (the tag can be switched off).
export function generatorVersion(html) {
  for (const tag of String(html).match(/<meta\b[^>]*>/gi) || []) {
    if (!/\bname\s*=\s*["']generator["']/i.test(tag)) continue;
    const version = /\bcontent\s*=\s*["']WordPress (\d+\.\d+(?:\.\d+)?)["']/i.exec(tag)?.[1];
    if (version) return version;
  }
  return null;
}

async function ask(url, { method = 'GET', timeoutMs }) {
  const res = await fetch(url, { method, redirect: 'follow', signal: AbortSignal.timeout(timeoutMs) });
  const text = method === 'HEAD' ? '' : await res.text().catch(() => '');
  if (method === 'HEAD') await res.arrayBuffer().catch(() => {});
  return { status: res.status, text, lastModified: res.headers.get('last-modified') };
}

// The newest WordPress version, kept in `cache` between passes:
//   { latest, checkedAt, release: { version, firstSeen, released }, lastError, failedSince }
// release.released: the time the release came out (ms), null while it could not be read;
// release.firstSeen: when this monitor first saw the version. Returns the new cache; never throws.
export async function readLatest({ cache = {}, options = {}, nowMs }) {
  const opts = { ...WORDPRESS_DEFAULTS, ...options };
  const out = { ...cache };
  const dueAgain = !out.checkedAt || nowMs - out.checkedAt >= opts.checkMinutes * 60000 || out.checkedAt > nowMs;
  if (!dueAgain) return out;

  let why = null;
  let latest = null;
  try {
    const res = await ask(opts.apiUrl, { timeoutMs: opts.timeoutMs });
    if (res.status !== 200) why = `wordpress.org odpowiedział HTTP ${res.status}`;
    else {
      const versions = (JSON.parse(res.text).offers || []).map((o) => o?.version).filter((v) => VERSION_RE.test(v || ''));
      latest = versions.sort(compareVersions).at(-1) || null;
      if (!latest) why = 'odpowiedź wordpress.org w nieznanym układzie';
    }
  } catch (err) {
    why = err?.name === 'TimeoutError' ? `wordpress.org nie odpowiedział w ${Math.round(opts.timeoutMs / 1000)} s`
      : err instanceof SyntaxError ? 'odpowiedź wordpress.org nie jest w formacie JSON' : 'brak połączenia z wordpress.org';
  }
  if (!latest) {
    // Asked again with the next pass; what was known before stays.
    out.lastError = why;
    out.failedSince = out.failedSince || nowMs;
    return out;
  }

  out.latest = latest;
  out.checkedAt = nowMs;
  delete out.lastError;
  delete out.failedSince;
  if (out.release?.version !== latest) out.release = { version: latest, firstSeen: nowMs, released: null };
  if (out.release.released === null && opts.releaseUrl) {
    try {
      const head = await ask(opts.releaseUrl.replace('{version}', latest), { method: 'HEAD', timeoutMs: opts.timeoutMs });
      const released = head.status === 200 ? Date.parse(head.lastModified || '') : NaN;
      // A time in the future would be a wrong clock somewhere: not used.
      if (Number.isFinite(released) && released <= nowMs + 3600000) out.release = { ...out.release, released };
    } catch { /* the date is asked for again with the next check */ }
  }
  return out;
}

// One pass for one site.
//   seen   – the WordPress version read from the site's pages in this pass, or null;
//   cache  – what readLatest() knows; prev – the wordpress part of the site's state.
// Returns { state, messages: [{ text, delivered(state) }], summary }. A message that Telegram
// refused is built again by the next pass, because the state only notes what was delivered.
export function judgeWordpress({ site, seen, cache = {}, prev, nowMs, label }) {
  const state = { ...prev, events: [...(prev?.events || [])] };
  const messages = [];

  if (seen) {
    if (state.installed && state.installed !== seen) state.events.push({ from: state.installed, to: seen, at: nowMs });
    state.installed = seen;
    // The first version ever seen is not news.
    if (!state.toldInstalled) state.toldInstalled = seen;
    delete state.unseenSince;
  } else {
    state.unseenSince = state.unseenSince || nowMs;
  }

  if (state.installed && state.toldInstalled !== state.installed) {
    const from = state.toldInstalled;
    const to = state.installed;
    const at = state.events.findLast((e) => e.to === to)?.at || nowMs;
    const text = compareVersions(to, from) > 0
      ? `🔵 ${site.name}: WordPress został zaktualizowany z ${from} do ${to} (${kind(from, to)}; zauważone ${label(at)}). Monitor sprawdza stronę jak zwykle.`
      : `🟠 ${site.name}: WordPress cofnął się z ${from} do ${to} (zauważone ${label(at)}). Możliwe przywrócenie kopii zapasowej.`;
    messages.push({ text, delivered: (s) => { s.toldInstalled = to; } });
  }

  const latest = cache.latest || null;
  if (latest && state.installed && compareVersions(latest, state.installed) > 0) {
    const release = cache.release?.version === latest ? cache.release : null;
    const exact = Number.isFinite(release?.released);
    const releasedAt = exact ? release.released : release?.firstSeen || nowMs;
    const hours = site.wordpress.autoUpdateHours;
    const due = hours ? releasedAt + hours * 3600000 : null;
    state.pending = { version: latest, releasedAt, exact, due };
    if (state.toldLatest !== latest) {
      const when = `${exact ? 'Wydany' : 'Zauważony'}: ${label(releasedAt)}.`;
      const plan = due === null ? 'Termin samoczynnej aktualizacji nie jest ustawiony w pliku strony.'
        : due > nowMs ? `Hosting wgra go sam ok. ${label(due)} (${hours} godz. po wydaniu). Do tego czasu: test na kopii lokalnej.`
          : `Hosting miał go wgrać ok. ${label(due)} (${hours} godz. po wydaniu) – ten termin już minął.`;
      messages.push({
        text: `🔵 ${site.name}: wyszedł WordPress ${latest} – ${kind(state.installed, latest)} (na stronie jest ${state.installed}).\n${when}\n${plan}`,
        delivered: (s) => { s.toldLatest = latest; },
      });
    }
  } else {
    delete state.pending;
  }

  const p = state.pending;
  const summary = !state.installed ? 'wersji nie widać na stronie (brak znacznika „generator”)'
    : p ? `${state.installed}, czeka ${p.version}${p.due ? ` (hosting: ok. ${label(p.due)})` : ''}`
      : latest ? `${state.installed}, aktualny`
        : `${state.installed}, najnowszej wersji nie sprawdzono${cache.lastError ? ` (${cache.lastError})` : ''}`;
  return { state, messages, summary };
}

// One line of the morning report for the WordPress of one site.
export function wordpressReportLine({ site, state, cache = {}, options = {}, nowMs, label }) {
  const opts = { ...WORDPRESS_DEFAULTS, ...options };
  const host = new URL(site.baseUrl).host;
  if (!state?.installed) return { level: 1, text: `WordPress ${host} – wersji nie widać na stronie (brak znacznika „generator”)` };
  if (state.unseenSince && nowMs - state.unseenSince >= opts.staleHours * 3600000) {
    return { level: 1, text: `WordPress ${host} – wersji nie widać na stronie od ${label(state.unseenSince)} (ostatnio ${state.installed})` };
  }
  const changes = (state.events || []).map((e) => `${e.from} → ${e.to} (${label(e.at)})`);
  const changed = changes.length ? `; zmiana wersji od poprzedniego raportu: ${changes.join(', ')}` : '';
  const p = state.pending;
  if (p) {
    const plan = p.due === null || p.due === undefined ? 'termin samoczynnej aktualizacji nieustawiony'
      : p.due > nowMs ? `hosting wgra je sam ok. ${label(p.due)}`
        : `hosting miał je wgrać ok. ${label(p.due)}, na stronie nadal stara wersja`;
    return { level: 1, text: `WordPress ${host} – czeka ${kind(state.installed, p.version)} ${p.version} (na stronie ${state.installed}); ${plan}${changed}` };
  }
  // Nothing known yet, or what is known could not be refreshed for a long time.
  const stale = Number.isFinite(cache.failedSince) && nowMs - cache.failedSince >= opts.staleHours * 3600000;
  if (!cache.latest || stale) {
    const why = cache.lastError ? ` (${cache.lastError})` : '';
    return { level: 1, text: `WordPress ${host} – ${state.installed}; najnowszej wersji nie udało się sprawdzić${cache.failedSince ? ` od ${label(cache.failedSince)}` : ''}${why}${changed}` };
  }
  return { level: 0, text: `WordPress ${host} – ${state.installed}, aktualny${changed}` };
}
