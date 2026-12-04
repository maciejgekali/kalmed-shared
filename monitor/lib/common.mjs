// Shared pieces for the scenarios: the failure type and the rules that tell a broken page
// from a firewall that stopped the monitor.

// Exact phrases only: a loose match such as "krytyczn" also hits ordinary product descriptions.
export const FATAL_RE = /There has been a critical error on this website|W witrynie wystąpił błąd krytyczny|class="wp-die-message"|<b>Fatal error<\/b>/i;

// kind: 'site' = the site is broken, 'blocked' = a firewall stopped the monitor so it sees nothing,
// 'network' = no answer at all (the site is down or the monitor is offline; decided later).
export class StepFailure extends Error {
  constructor(kind, reason) {
    super(reason);
    this.kind = kind;
    this.reason = reason;
  }
}

// null when the response is a normal page. `status` may be null when only the page text is known.
export function diagnose({ status, headers = {}, text = '' }) {
  const code = status ? ` (HTTP ${status})` : '';
  if (headers['cf-mitigated'] || headers['sg-captcha'] || /<title>Just a moment/i.test(text) || /\.well-known\/sgcaptcha/i.test(text)) {
    return { kind: 'blocked', reason: `zapora (Cloudflare albo SiteGround) pokazała monitorowi test „czy jesteś człowiekiem”${code}` };
  }
  if (status === 429) return { kind: 'blocked', reason: 'serwer odrzucił monitor: za dużo zapytań (HTTP 429)' };
  if (FATAL_RE.test(text)) return { kind: 'site', reason: `strona błędu krytycznego WordPressa${code}` };
  if (status >= 500) return { kind: 'site', reason: `błąd serwera (HTTP ${status})` };
  return null;
}

export function describeNavigationError(err, timeoutSeconds) {
  const text = String(err?.message || err);
  if (err?.name === 'TimeoutError' || /Timeout \d+ms exceeded/.test(text)) return `brak odpowiedzi w ${timeoutSeconds} s`;
  const code = /net::(ERR_[A-Z_]+)/.exec(text)?.[1];
  return `błąd połączenia${code ? ` (${code})` : ''}`;
}

export function shortUrl(url) {
  try {
    const u = new URL(url);
    const ajax = u.searchParams.get('wc-ajax');
    return ajax ? `wc-ajax=${ajax}` : u.pathname.slice(0, 60);
  } catch {
    return String(url).slice(0, 60);
  }
}
