// Local test of the plugin KAL-Med Security together with the plugin Two Factor.
//
//   node <this file> --root=C:\Projects\<site> [--mailpit=http://localhost:8025]
//
// Local copy only. --root is the folder of the site (the one that holds wp-config.php and
// .local-server); the address of the site is read from WordPress. Both plugins have to be active.
// The script makes test accounts (tests/test-accounts.php), logs in the way a browser does and
// removes everything it made: the accounts, the files that switch the requirement on locally, the
// pause file, its settings and its messages in Mailpit. Takes about a minute.
// Sections 1-7 run on every site; section 8 only on a site with WooCommerce.
// Prints one line per check; the last line is "ALL PASSED" or "FAILED: n".

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { execFileSync } = require('child_process');

const option = (name, fallback) => {
  const found = process.argv.find((arg) => arg.startsWith('--' + name + '='));
  return found ? found.slice(name.length + 3) : fallback;
};

const ROOT = option('root', '');
if (!ROOT || !fs.existsSync(path.join(ROOT, 'wp-config.php'))) {
  console.log('Usage: node test-security.js --root=<folder of the site> [--mailpit=http://localhost:8025]');
  process.exit(2);
}
const MAILPIT = option('mailpit', 'http://localhost:8025');
const PHP = path.join(ROOT, '.local-server', 'php', 'php.exe');
const WP_CLI = path.join(ROOT, '.local-server', 'downloads', 'wp-cli.phar');
const ACCOUNTS = path.join(__dirname, 'test-accounts.php');
const SETTINGS = 'kalmed_security_settings';

let BASE = '';
let REQUIRE_FILE = '';
let ROLES_FILE = '';
let PAUSE_FILE = '';
let settingBefore = null;
let passed = 0;
let failed = 0;

function check(what, ok, detail) {
  if (ok) {
    passed++;
    console.log('ok    ' + what);
  } else {
    failed++;
    console.log('FAIL  ' + what + (detail ? ' – ' + detail : ''));
  }
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// The local server closes an idle connection after a few seconds; a request sent on such a
// connection fails before it reaches WordPress, so it is safe to send it again.
async function fetchAgain(url, options) {
  for (let attempt = 0; ; attempt++) {
    try {
      return await fetch(url, options);
    } catch (error) {
      if (attempt >= 2) throw error;
      await sleep(300);
    }
  }
}

function wp(...args) {
  return execFileSync(PHP, [WP_CLI, '--path=' + ROOT, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
}

// A browser session: its own cookies.
function session() {
  const cookies = { wordpress_test_cookie: 'WP%20Cookie%20check' };
  async function request(url, options = {}) {
    const headers = { ...(options.headers || {}) };
    headers.Cookie = Object.entries(cookies).map(([name, value]) => `${name}=${value}`).join('; ');
    const response = await fetchAgain(url, { redirect: 'manual', ...options, headers });
    for (const line of response.headers.getSetCookie()) {
      const [pair] = line.split(';');
      const at = pair.indexOf('=');
      const name = pair.slice(0, at);
      const value = pair.slice(at + 1);
      if (value === '' || value === '+' || value === '%20' || value === 'deleted') delete cookies[name];
      else cookies[name] = value;
    }
    return { status: response.status, location: response.headers.get('location') || '', headers: response.headers, text: await response.text() };
  }
  const post = (url, fields) => request(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams(fields).toString(),
  });
  // Follows redirects the way a browser does, at most five.
  async function open(url) {
    let answer = await request(url);
    for (let hop = 0; hop < 5 && answer.status >= 300 && answer.status < 400 && answer.location; hop++) {
      answer = await request(new URL(answer.location, url).toString());
    }
    return answer;
  }
  const login = (user, password) => post(BASE + '/wp-login.php', {
    log: user, pwd: password, 'wp-submit': 'Log In', redirect_to: BASE + '/wp-admin/', testcookie: '1',
  });
  // Logged in to the panel = the dashboard opens instead of sending the browser to the login form.
  const inPanel = async () => (await request(BASE + '/wp-admin/')).status === 200;
  const restNonce = async () => (await request(BASE + '/wp-admin/admin-ajax.php?action=rest-nonce')).text.trim();
  return { request, post, open, login, inPanel, restNonce };
}

const field = (html, name) => (html.match(new RegExp('name="' + name + '"[^>]*value="([^"]*)"')) || [])[1] || '';

// The hidden fields of the second-step form.
function secondStep(html) {
  return {
    shown: html.includes('name="validate_2fa_form"'),
    provider: field(html, 'provider'),
    id: field(html, 'wp-auth-id'),
    nonce: field(html, 'wp-auth-nonce'),
  };
}

const plain = (html) => html.replace(/<[^>]+>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();

function errorText(html) {
  const match = html.match(/<div[^>]*id="login_error"[^>]*>([\s\S]*?)<\/div>/);
  return match ? plain(match[1]) : '';
}

// The error notice of a WooCommerce page.
function shopError(html) {
  const match = html.match(/<(ul|div)[^>]*class="[^"]*woocommerce-error[^"]*"[^>]*>([\s\S]*?)<\/\1>/);
  return match ? plain(match[2]) : '';
}

// The code an authenticator app shows for this secret now (RFC 6238: SHA-1, 30 seconds, 6 digits).
function appCode(secret, at = Date.now()) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const letter of secret.replace(/=+$/, '').toUpperCase()) bits += alphabet.indexOf(letter).toString(2).padStart(5, '0');
  const key = Buffer.from((bits.match(/.{8}/g) || []).map((byte) => parseInt(byte, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(at / 30000)));
  const hash = crypto.createHmac('sha1', key).update(counter).digest();
  const offset = hash[hash.length - 1] & 15;
  return String((hash.readUInt32BE(offset) & 0x7fffffff) % 1000000).padStart(6, '0');
}

async function mailTo(address) {
  for (let attempt = 0; attempt < 20; attempt++) {
    const found = await (await fetchAgain(MAILPIT + '/api/v1/search?query=' + encodeURIComponent('to:"' + address + '"'))).json();
    if (found.messages && found.messages.length) {
      return await (await fetchAgain(MAILPIT + '/api/v1/message/' + found.messages[0].ID)).json();
    }
    await sleep(250);
  }
  return null;
}

async function mailCode(address) {
  const message = await mailTo(address);
  if (!message) return { code: '', from: '', subject: '' };
  const match = (message.Text || '').match(/\b(\d{4} ?\d{4})\b/);
  return { code: match ? match[1].replace(' ', '') : '', from: (message.From && message.From.Address) || '', subject: message.Subject || '' };
}

async function clearMail() {
  await fetchAgain(MAILPIT + '/api/v1/search?query=' + encodeURIComponent('to:security-test.example'), { method: 'DELETE' });
}

const utc = (date) => date.toISOString().slice(0, 16).replace('T', ' ');
const pauseFile = (end) => fs.writeFileSync(PAUSE_FILE, "<?php return '" + utc(end) + "';\n");
const savedSettings = () => {
  try {
    return JSON.parse(wp('option', 'get', SETTINGS, '--format=json').trim().split('\n').pop());
  } catch (error) {
    return null; // the option does not exist
  }
};
const securityHeaders = (answer) => [answer.headers.get('x-content-type-options'), answer.headers.get('x-frame-options'), answer.headers.get('referrer-policy')].join(' | ');
const THREE_HEADERS = 'nosniff | SAMEORIGIN | strict-origin-when-cross-origin';

async function main() {
  const accounts = JSON.parse(wp('eval-file', ACCOUNTS, 'create').trim().split('\n').pop());
  const { password, app, none, manager, customer, site } = accounts;
  BASE = site.home;
  PAUSE_FILE = site.pause_file;
  REQUIRE_FILE = path.join(site.mu_plugins, 'local-kalmed-security-test-require.php');
  ROLES_FILE = path.join(site.mu_plugins, 'local-kalmed-security-test-roles.php');
  settingBefore = site.setting_before;
  console.log('Site ' + BASE + ', KAL-Med Security ' + site.version + (site.woocommerce ? ', WooCommerce' : '') + (site.wpml ? ', WPML' : ''));
  try {
    wp('option', 'delete', SETTINGS); // the test starts from "nothing saved"; the earlier value comes back at the end
  } catch (error) {
    // nothing was saved
  }
  await clearMail();

  // The screen of the plugin: under the menu of the site, or under "Narzędzia".
  const screenUrl = async (who) => {
    for (const address of ['/wp-admin/admin.php?page=kalmed-security', '/wp-admin/tools.php?page=kalmed-security']) {
      const answer = await who.request(BASE + address);
      if (answer.status === 200 && answer.text.includes('KAL-Med Security')) return { url: BASE + address, answer };
    }
    return { url: '', answer: { status: 0, text: '' } };
  };

  // ---------------------------------------------------------------------------------------------
  console.log('\n1. Logins are not public (visitor, not logged in)');
  const visitor = session();
  check('the users controller serves exactly the routes of /wp/v2/users', site.user_routes.length > 0 && site.user_routes.every((route) => /^\/wp\/v2\/users(\/|$)/.test(route)), JSON.stringify(site.user_routes));
  for (const address of ['/wp-json/wp/v2/users', '/wp-json/WP/V2/Users', '/wp-json/wp/v2/users/' + app.id, '/wp-json/wp/v2/users/me', '/?rest_route=/wp/v2/users', '/wp-json/wp/v2/users?search=kalmed']) {
    const answer = await visitor.request(BASE + address);
    check(address + ' answers 404 without any login', answer.status === 404 && !answer.text.includes('kalmed-2fa'), 'status ' + answer.status);
  }
  if (site.author) {
    const real = await visitor.request(BASE + '/wp-json/wp/v2/users/' + site.author.id);
    check('the account that wrote the content of the site is not given either', real.status === 404 && !real.text.includes(site.author.nicename), 'status ' + real.status);
  }
  const pages = await visitor.request(BASE + '/wp-json/wp/v2/pages?per_page=1&_embed=author');
  check('a page with its author embedded gives no login', pages.status === 200 && !/"slug":"[^"]+","avatar_urls"/.test(pages.text) && !pages.text.includes('"author":[{"id"'), 'status ' + pages.status);
  const pageUrl = site.page_url || JSON.parse(pages.text)[0].link;
  const oembed = await visitor.request(BASE + '/wp-json/oembed/1.0/embed?url=' + encodeURIComponent(pageUrl));
  const card = JSON.parse(oembed.text);
  check('the oEmbed answer of a page has a title and no author', oembed.status === 200 && !!card.title && !('author_name' in card) && !('author_url' in card));
  const index = await visitor.request(BASE + '/wp-json/');
  check('the REST API itself still answers', index.status === 200);

  if (site.author) {
    const byNumber = await visitor.request(BASE + '/?author=' + site.author.id);
    check('/?author=<number> answers 404 and does not lead to the address with the name', byNumber.status === 404 && byNumber.location === '', 'status ' + byNumber.status + ' ' + byNumber.location);
    const byName = await visitor.request(BASE + '/author/' + site.author.nicename + '/');
    check('the author archive answers 404', byName.status === 404, 'status ' + byName.status);
    const title = (byName.text.match(/<title>([\s\S]*?)<\/title>/) || [])[1] || '';
    check('the 404 page does not name the account in its title', !title.toLowerCase().includes(site.author.display.toLowerCase()) && !title.toLowerCase().includes(site.author.nicename.toLowerCase()), title);
  }
  const noAuthor = await visitor.request(BASE + '/?author=987654');
  check('a number without an account answers the same 404', noAuthor.status === 404 && noAuthor.location === '', 'status ' + noAuthor.status);
  // The sitemap of WordPress itself; a site whose SEO plugin replaced it answers with a redirect or 404.
  const sitemapIndex = await visitor.request(BASE + '/wp-sitemap.xml');
  const sitemapUsers = await visitor.request(BASE + '/wp-sitemap-users-1.xml');
  check('the sitemap of WordPress lists no author archives', !sitemapIndex.text.includes('wp-sitemap-users') && (sitemapUsers.status !== 200 || !sitemapUsers.text.includes('<loc>')), 'index ' + sitemapIndex.status + ', users ' + sitemapUsers.status);

  const wrongUser = await session().login('kalmed-no-such-user', 'wrong-password');
  const wrongPassword = await session().login(app.login, 'wrong-password');
  const wrongEmail = await session().login('nobody@security-test.example', 'wrong-password');
  check('wrong login and wrong password give the same sentence', errorText(wrongUser.text) !== '' && errorText(wrongUser.text) === errorText(wrongPassword.text) && errorText(wrongUser.text) === errorText(wrongEmail.text), JSON.stringify([errorText(wrongUser.text), errorText(wrongPassword.text), errorText(wrongEmail.text)]));
  check('the sentence does not repeat the login', !errorText(wrongPassword.text).includes(app.login), errorText(wrongPassword.text));
  const empty = await session().login('', '');
  check('an empty form keeps its own message', errorText(empty.text) !== errorText(wrongUser.text), errorText(empty.text));

  // ---------------------------------------------------------------------------------------------
  console.log('\n2. Security headers');
  const home = await visitor.open(BASE + '/');
  check('page: the three headers', home.status === 200 && securityHeaders(home) === THREE_HEADERS, 'status ' + home.status + ', ' + securityHeaders(home));
  check('page: "HTTPS only" exactly when the site runs on HTTPS', (home.headers.get('strict-transport-security') !== null) === BASE.startsWith('https://'), String(home.headers.get('strict-transport-security')));
  for (const address of ['/wp-login.php', '/wp-json/', '/wp-admin/admin-ajax.php?action=kalmed-security-test']) {
    const answer = await visitor.request(BASE + address);
    check(address + ': the three headers', securityHeaders(answer) === THREE_HEADERS, 'status ' + answer.status + ', ' + securityHeaders(answer));
  }
  const embedView = await visitor.open(pageUrl.replace(/\/$/, '') + '/embed/');
  check('the "embed" view of a page may be framed by another site', embedView.status === 200 && embedView.headers.get('x-frame-options') === null && embedView.headers.get('x-content-type-options') === 'nosniff', 'status ' + embedView.status + ', frame ' + embedView.headers.get('x-frame-options'));

  // ---------------------------------------------------------------------------------------------
  console.log('\n3. An account without a second step (requirement off)');
  const noneSession = session();
  const plainLogin = await noneSession.login(none.login, password);
  check('logs in with the password alone', plainLogin.status === 302 && await noneSession.inPanel(), 'status ' + plainLogin.status);
  const users = await noneSession.request(BASE + '/wp-json/wp/v2/users?per_page=100', { headers: { 'X-WP-Nonce': await noneSession.restNonce() } });
  check('logged in, the list of users works (the editor needs it)', users.status === 200 && users.text.includes('"slug"'), 'status ' + users.status);
  if (site.author) {
    const archive = await noneSession.request(BASE + '/?author=' + site.author.id);
    check('logged in, the author archive is there as before', archive.status !== 404, 'status ' + archive.status);
  }
  const profile = await noneSession.request(BASE + '/wp-admin/profile.php');
  check('the profile has the section of Two Factor', profile.status === 200 && profile.text.includes('id="two-factor-options"'));
  check('the profile does not offer the test method that lets anybody through', !profile.text.includes('Dummy Method'));

  // ---------------------------------------------------------------------------------------------
  console.log('\n4. An account with the authenticator app and recovery codes');
  const appSession = session();
  let form = secondStep((await appSession.login(app.login, password)).text);
  check('after the password the form asks for the code of the app', form.shown && form.provider === 'Two_Factor_Totp' && form.id === String(app.id) && form.nonce !== '', JSON.stringify(form));
  check('the password alone does not open the panel', !(await appSession.inPanel()));
  const wrongCode = await appSession.post(BASE + '/wp-login.php?action=validate_2fa', { provider: 'Two_Factor_Totp', 'wp-auth-id': form.id, 'wp-auth-nonce': form.nonce, authcode: '000000', redirect_to: BASE + '/wp-admin/' });
  form = secondStep(wrongCode.text);
  check('a wrong code is refused and the form comes back', wrongCode.status !== 302 && form.shown && !(await appSession.inPanel()), 'status ' + wrongCode.status);
  await sleep(2500); // after a wrong code the plugin makes the account wait
  const rightCode = await appSession.post(BASE + '/wp-login.php?action=validate_2fa', { provider: 'Two_Factor_Totp', 'wp-auth-id': form.id, 'wp-auth-nonce': form.nonce, authcode: appCode(app.secret), redirect_to: BASE + '/wp-admin/' });
  check('the right code opens the panel', rightCode.status === 302 && await appSession.inPanel(), 'status ' + rightCode.status + ' ' + errorText(rightCode.text));

  const withBackup = session();
  form = secondStep((await withBackup.login(app.login, password)).text);
  const backup = await withBackup.post(BASE + '/wp-login.php?action=validate_2fa', { provider: 'Two_Factor_Backup_Codes', 'wp-auth-id': form.id, 'wp-auth-nonce': form.nonce, 'two-factor-backup-code': app.codes[0], redirect_to: BASE + '/wp-admin/' });
  check('a recovery code opens the panel', backup.status === 302 && await withBackup.inPanel(), 'status ' + backup.status + ' ' + errorText(backup.text));
  const again = session();
  form = secondStep((await again.login(app.login, password)).text);
  const reused = await again.post(BASE + '/wp-login.php?action=validate_2fa', { provider: 'Two_Factor_Backup_Codes', 'wp-auth-id': form.id, 'wp-auth-nonce': form.nonce, 'two-factor-backup-code': app.codes[0], redirect_to: BASE + '/wp-admin/' });
  check('the same recovery code does not work twice', reused.status !== 302 && !(await again.inPanel()), 'status ' + reused.status);
  wp('two-factor', 'unlock', app.login);

  const xmlrpc = (login) => visitor.request(BASE + '/xmlrpc.php', {
    method: 'POST',
    headers: { 'Content-Type': 'text/xml' },
    body: '<?xml version="1.0"?><methodCall><methodName>wp.getUsersBlogs</methodName><params><param><value><string>' + login + '</string></value></param><param><value><string>' + password + '</string></value></param></params></methodCall>',
  });
  const remoteApp = await xmlrpc(app.login);
  const remoteNone = await xmlrpc(none.login);
  check('XML-RPC: the password of the account with the app is refused', remoteApp.text.includes('<fault>'), remoteApp.text.slice(0, 200));
  check('XML-RPC: the same request works for the account without a second step (the check is real)', remoteNone.text.includes('isAdmin'), remoteNone.text.slice(0, 200));

  const basic = 'Basic ' + Buffer.from(app.login + ':' + app.app_password).toString('base64');
  const byProgram = await visitor.request(BASE + '/wp-json/wp/v2/users/me?context=edit', { headers: { Authorization: basic } });
  check('an application password still logs a program in, without the second step', app.app_password !== '' && byProgram.status === 200 && byProgram.text.includes('"id":' + app.id), 'status ' + byProgram.status);
  const listByProgram = await visitor.request(BASE + '/wp-json/wp/v2/users?per_page=100', { headers: { Authorization: basic } });
  check('a program logged in that way gets the list of users', listByProgram.status === 200 && listByProgram.text.includes('"slug"'), 'status ' + listByProgram.status);

  // ---------------------------------------------------------------------------------------------
  console.log('\n5. The screen of the plugin and its settings');
  const screen = await screenUrl(noneSession);
  check('the screen opens for an administrator', screen.url !== '' && screen.answer.text.includes('Konta objęte wymogiem'), screen.url);
  check('the screen shows no PHP warning or notice', !/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Stack trace/.test(screen.answer.text));
  check('it lists the test accounts with what each has set up', /kalmed-2fa-none[\s\S]{0,400}BRAK/.test(screen.answer.text) && /kalmed-2fa-app[\s\S]{0,400}(Authenticator|Aplikacja)/i.test(screen.answer.text));
  check('it says that the second step is not required', plain(screen.answer.text).includes('niewymagany: konto bez drugiego etapu loguje się samym hasłem'));
  check('it counts the application password of the account that has one', /kalmed-2fa-app[\s\S]{0,600}1 – logują bez drugiego etapu/.test(screen.answer.text));
  const save = (who, html, fields) => who.post(BASE + '/wp-admin/admin-post.php', { action: 'kalmed_security_save', kalmed_security_save_nonce: field(html, 'kalmed_security_save_nonce'), ...fields });

  const refused = await save(noneSession, screen.answer.text, { kalmed_security_require: '1' });
  check('an administrator without an own second step cannot switch the requirement on', refused.location.includes('kalmed_security_result=nomethod') && savedSettings() === null, refused.status + ' ' + refused.location);
  const forged = await noneSession.post(BASE + '/wp-admin/admin-post.php', { action: 'kalmed_security_save', kalmed_security_save_nonce: 'forged', kalmed_security_require: '1' });
  check('a request without the token of the form is refused', forged.status === 403 && savedSettings() === null, 'status ' + forged.status);
  const outside = await visitor.post(BASE + '/wp-admin/admin-post.php', { action: 'kalmed_security_save', kalmed_security_require: '1' });
  check('a visitor changes nothing', savedSettings() === null, 'status ' + outside.status);

  const appScreen = await screenUrl(appSession);
  const switched = await save(appSession, appScreen.answer.text, { kalmed_security_require: '1' });
  const afterSwitch = savedSettings();
  check('an administrator with an own second step switches the requirement on', switched.location.includes('kalmed_security_result=saved') && afterSwitch && afterSwitch.require === true, switched.location + ' ' + JSON.stringify(afterSwitch));
  const localScreen = await screenUrl(appSession);
  check('on the local copy the screen says the requirement does not work here', plain(localScreen.answer.text).includes('to jest kopia lokalna'));
  const stillPlain = session();
  check('on the local copy the account without a second step still logs in with the password', (await stillPlain.login(none.login, password)).status === 302 && await stillPlain.inPanel());
  if (site.woocommerce) {
    const withRole = await save(appSession, localScreen.answer.text, { kalmed_security_require: '1', 'kalmed_security_roles[]': 'shop_manager' });
    const afterRole = savedSettings();
    check('a role can be added to the requirement in the settings', withRole.location.includes('result=saved') && afterRole && afterRole.roles.includes('shop_manager'), JSON.stringify(afterRole));
    const badRole = await save(appSession, localScreen.answer.text, { kalmed_security_require: '1', 'kalmed_security_roles[]': 'customer' });
    check('a role that cannot work in the panel is not accepted', badRole.location.includes('result=saved') && JSON.stringify(savedSettings().roles) === '[]', JSON.stringify(savedSettings()));
  }
  const off = await save(appSession, localScreen.answer.text, {});
  check('the requirement can be switched off again', off.location.includes('result=saved') && savedSettings().require === false, JSON.stringify(savedSettings()));

  // ---------------------------------------------------------------------------------------------
  console.log('\n6. The requirement (switched on here by a local file, as the setting does on a server)');
  fs.writeFileSync(REQUIRE_FILE, "<?php\n// Made by kalmed-security/tests/test-security.js; removed when the test ends.\nadd_filter( 'kalmed_security_require_two_factor', '__return_true' );\n");
  await sleep(300);
  const required = session();
  form = secondStep((await required.login(none.login, password)).text);
  check('an administrator without a second step is asked for a code sent by e-mail', form.shown && form.provider === 'Two_Factor_Email', JSON.stringify(form));
  check('the password alone no longer opens the panel', !(await required.inPanel()));
  const mail = await mailCode(none.email);
  check('the code arrives in the mailbox of the account (Mailpit)', /^\d{8}$/.test(mail.code), JSON.stringify(mail));
  const mailed = await required.post(BASE + '/wp-login.php?action=validate_2fa', { provider: 'Two_Factor_Email', 'wp-auth-id': form.id, 'wp-auth-nonce': form.nonce, 'two-factor-email-code': mail.code, redirect_to: BASE + '/wp-admin/' });
  check('the code from the e-mail opens the panel', mailed.status === 302 && await required.inPanel(), 'status ' + mailed.status + ' ' + errorText(mailed.text));
  const requiredScreen = await screenUrl(required);
  check('the screen says that an account without a second step gets the e-mail code', plain(requiredScreen.answer.text).includes('dostaje po haśle kod e-mailem'));
  const appStill = secondStep((await session().login(app.login, password)).text);
  check('the account with the app is still asked for the app, not for the e-mail', appStill.shown && appStill.provider === 'Two_Factor_Totp', JSON.stringify(appStill));
  const programStill = await visitor.request(BASE + '/wp-json/wp/v2/users/me?context=edit', { headers: { Authorization: basic } });
  check('the application password works with the requirement on', programStill.status === 200, 'status ' + programStill.status);

  // ---------------------------------------------------------------------------------------------
  console.log('\n7. The emergency pause (a file in the plugin folder)');
  pauseFile(new Date(Date.now() + 3600 * 1000));
  const paused = session();
  const pausedLogin = await paused.login(app.login, password);
  check('during the pause the account with the app logs in with the password alone', pausedLogin.status === 302 && await paused.inPanel(), 'status ' + pausedLogin.status);
  const pausedScreen = await paused.request(BASE + '/wp-admin/index.php');
  check('every admin screen warns about the pause', pausedScreen.text.includes('logowanie dwuetapowe jest wstrzymane plikiem na serwerze'));
  const direct = await visitor.request(BASE + '/wp-content/plugins/kalmed-security/two-factor-pause.php');
  check('the pause file shows nothing when opened in a browser', direct.text.trim() === '', 'status ' + direct.status + ', ' + direct.text.length + ' characters');

  pauseFile(new Date(Date.now() - 60 * 1000));
  check('a file with a past time ends the pause', secondStep((await session().login(app.login, password)).text).shown);

  pauseFile(new Date(Date.now() + 30 * 24 * 3600 * 1000));
  const old = new Date(Date.now() - 25 * 3600 * 1000);
  fs.utimesSync(PAUSE_FILE, old, old);
  check('a file older than 24 hours pauses nothing, whatever time it names', secondStep((await session().login(app.login, password)).text).shown);

  fs.writeFileSync(PAUSE_FILE, '<?php // nothing useful\n');
  check('a file without a time pauses nothing', secondStep((await session().login(app.login, password)).text).shown);
  fs.unlinkSync(PAUSE_FILE);

  // ---------------------------------------------------------------------------------------------
  if (site.woocommerce) {
    console.log('\n8. Shop (WooCommerce) – the requirement is still on, for administrators only');

    // 8a. The shop manager.
    const managerSession = session();
    const managerLogin = await managerSession.login(manager.login, password);
    check('shop manager: logs in with the password alone while the requirement covers administrators only', managerLogin.status === 302 && await managerSession.inPanel(), 'status ' + managerLogin.status);
    const managerUsers = await managerSession.request(BASE + '/wp-json/wp/v2/users?per_page=100', { headers: { 'X-WP-Nonce': await managerSession.restNonce() } });
    check('shop manager: gets the list of users (works in the panel)', managerUsers.status === 200, 'status ' + managerUsers.status);
    const managerScreen = await managerSession.request(BASE + '/wp-admin/admin.php?page=kalmed-security');
    check('shop manager: the screen of the plugin is closed', managerScreen.status === 403 || !managerScreen.text.includes('Wymóg drugiego etapu'), 'status ' + managerScreen.status);
    const managerPanel = await managerSession.request(BASE + '/wp-admin/index.php');
    check('shop manager: no reminder about a missing second step', !managerPanel.text.includes('to konto nie ma logowania dwuetapowego'));

    fs.writeFileSync(ROLES_FILE, "<?php\n// Made by kalmed-security/tests/test-security.js; removed when the test ends.\nadd_filter( 'kalmed_security_required_roles', static fn() => [ 'shop_manager' ] );\n");
    await sleep(300);
    const managerRequired = session();
    form = secondStep((await managerRequired.login(manager.login, password)).text);
    check('shop manager: with the role added to the requirement, asked for the e-mail code', form.shown && form.provider === 'Two_Factor_Email', JSON.stringify(form));
    const managerMail = await mailCode(manager.email);
    const managerIn = await managerRequired.post(BASE + '/wp-login.php?action=validate_2fa', { provider: 'Two_Factor_Email', 'wp-auth-id': form.id, 'wp-auth-nonce': form.nonce, 'two-factor-email-code': managerMail.code, redirect_to: BASE + '/wp-admin/' });
    check('shop manager: the code from the e-mail opens the panel', managerIn.status === 302 && await managerRequired.inPanel(), 'status ' + managerIn.status);
    fs.unlinkSync(ROLES_FILE);

    // 8b. A customer: nothing changes but the wording of the error.
    const accountUrls = [['PL', site.my_account]].concat(site.my_account_en ? [['EN', site.my_account_en]] : []);
    const shopLogin = async (who, url, user, pass) => {
      const page = await who.open(url);
      return who.post(url, { username: user, password: pass, 'woocommerce-login-nonce': field(page.text, 'woocommerce-login-nonce'), _wp_http_referer: new URL(url).pathname, login: 'Log in' });
    };
    for (const [language, url] of accountUrls) {
      const badPassword = await shopLogin(session(), url, customer.login, 'wrong-password');
      const badLogin = await shopLogin(session(), url, 'kalmed-no-such-user', 'wrong-password');
      const sentence = shopError(badPassword.text);
      check('customer ' + language + ': "My account" gives one sentence for a wrong login and a wrong password', sentence !== '' && sentence === shopError(badLogin.text), JSON.stringify([sentence, shopError(badLogin.text)]));
      check('customer ' + language + ': the sentence is in the language of the page', language === 'PL' ? sentence.includes('nieprawidłowy login lub hasło') : sentence.includes('The username or password is incorrect'), sentence);
      const lost = (badPassword.text.match(/woocommerce-error[\s\S]*?<a href="([^"]+)"/) || [])[1] || '';
      check('customer ' + language + ': the link in the sentence leads to the shop page for a lost password', lost.startsWith(url.replace(/\/$/, '')), lost);
    }
    const buyer = session();
    const buyerLogin = await shopLogin(buyer, site.my_account, customer.login, password);
    const buyerAccount = await buyer.open(site.my_account);
    check('customer: logs in on "My account" with the password alone, no second step', buyerLogin.status === 302 && buyerAccount.text.includes('woocommerce-MyAccount-navigation'), 'status ' + buyerLogin.status);
    const buyerNonce = await buyer.restNonce();
    const buyerList = await buyer.request(BASE + '/wp-json/wp/v2/users?per_page=100', { headers: { 'X-WP-Nonce': buyerNonce } });
    check('customer: logged in, the list of users still answers 404', buyerList.status === 404, 'status ' + buyerList.status);
    const buyerOther = await buyer.request(BASE + '/wp-json/wp/v2/users/' + (site.author ? site.author.id : app.id), { headers: { 'X-WP-Nonce': buyerNonce } });
    check('customer: another account answers 404', buyerOther.status === 404, 'status ' + buyerOther.status);
    const buyerMe = await buyer.request(BASE + '/wp-json/wp/v2/users/me', { headers: { 'X-WP-Nonce': buyerNonce } });
    check('customer: the own account ("me") answers', buyerMe.status === 200 && buyerMe.text.includes('"id":' + customer.id), 'status ' + buyerMe.status);
    if (site.author) {
      const buyerArchive = await buyer.request(BASE + '/?author=' + site.author.id);
      check('customer: the author archive answers 404', buyerArchive.status === 404 && buyerArchive.location === '', 'status ' + buyerArchive.status);
    }
    const viaLoginForm = session();
    const customerWpLogin = await viaLoginForm.login(customer.login, password);
    check('customer: wp-login.php lets the customer in with the password alone', customerWpLogin.status === 302 && !secondStep(customerWpLogin.text).shown, 'status ' + customerWpLogin.status);

    // 8c. Registration and a lost password.
    const newcomer = session();
    const registerPage = await newcomer.open(site.my_account);
    const registered = await newcomer.post(site.my_account, { email: 'kalmed-2fa-new@security-test.example', 'woocommerce-register-nonce': field(registerPage.text, 'woocommerce-register-nonce'), _wp_http_referer: new URL(site.my_account).pathname, register: 'Register' });
    const newcomerAccount = await newcomer.open(site.my_account);
    check('registration on "My account" works and logs the new customer in', registered.status === 302 && newcomerAccount.text.includes('woocommerce-MyAccount-navigation'), 'status ' + registered.status + ' ' + shopError(registered.text));

    const forgetful = session();
    const lostUrl = site.my_account.replace(/\/$/, '') + '/lost-password/';
    const lostPage = await forgetful.open(lostUrl);
    const asked = await forgetful.post(lostUrl, { user_login: customer.login, wc_reset_password: 'true', 'woocommerce-lost-password-nonce': field(lostPage.text, 'woocommerce-lost-password-nonce'), _wp_http_referer: new URL(lostUrl).pathname });
    const resetMail = await mailTo(customer.email);
    const resetLink = resetMail ? (((resetMail.Text || '') + ' ' + (resetMail.HTML || '')).match(/https?:\/\/[^\s"<>]*[?&]key=[^\s"<>]+/) || [''])[0].replace(/&amp;/g, '&') : '';
    check('a lost password: the message with the link arrives', asked.status === 302 && resetLink !== '', 'status ' + asked.status);
    if (resetLink) {
      const resetForm = await forgetful.open(resetLink);
      check('a lost password: the link opens the form for a new password', resetForm.status === 200 && resetForm.text.includes('name="password_1"'), 'status ' + resetForm.status);
      check('a lost password: the page with the reset key keeps the stricter referrer rule of WooCommerce', resetForm.headers.get('referrer-policy') === 'no-referrer' && resetForm.headers.get('x-frame-options') === 'SAMEORIGIN', String(resetForm.headers.get('referrer-policy')));
    }

    // 8d. The purchase path of a visitor.
    const guest = session();
    const product = await guest.open(site.product_url);
    check('visitor: product page with the three headers', product.status === 200 && securityHeaders(product) === THREE_HEADERS, 'status ' + product.status + ', ' + securityHeaders(product));
    const added = await guest.open(BASE + '/?add-to-cart=' + site.product_id);
    check('visitor: adding to the cart works', added.status === 200, 'status ' + added.status);
    const cart = await guest.open(site.cart);
    check('visitor: cart page with the product and the three headers', cart.status === 200 && securityHeaders(cart) === THREE_HEADERS && /cart_item|wc-block-cart|product-remove|cart-form/.test(cart.text), 'status ' + cart.status + ', ' + securityHeaders(cart));
    const checkout = await guest.open(site.checkout);
    check('visitor: checkout page opens with the three headers', checkout.status === 200 && securityHeaders(checkout) === THREE_HEADERS && /place_order|wc-block-checkout|checkout/.test(checkout.text), 'status ' + checkout.status + ', ' + securityHeaders(checkout));
    const fragments = await guest.request(BASE + '/?wc-ajax=get_refreshed_fragments', { method: 'POST' });
    check('visitor: the mini cart refresh answers JSON', fragments.status === 200 && fragments.text.includes('"fragments"'), 'status ' + fragments.status);
    const storeCart = await guest.request(BASE + '/wp-json/wc/store/v1/cart');
    check('visitor: Store API cart answers with the product in it', storeCart.status === 200 && storeCart.text.includes('"items":[{'), 'status ' + storeCart.status);
    const storeProducts = await visitor.request(BASE + '/wp-json/wc/store/v1/products?per_page=1');
    check('visitor: Store API products answers', storeProducts.status === 200 && storeProducts.text.startsWith('['), 'status ' + storeProducts.status);
    // The login form on the checkout page ("returning customer"), with the product still in the cart.
    if (/name="woocommerce-login-nonce"/.test(checkout.text)) {
      const tillWrong = await shopLogin(guest, site.checkout, customer.login, 'wrong-password');
      check('checkout: a wrong password in the login form of the checkout gives the one sentence', shopError(tillWrong.text) !== '' && shopError(tillWrong.text) === shopError((await shopLogin(session(), site.my_account, 'kalmed-no-such-user', 'wrong-password')).text), shopError(tillWrong.text));
      const tillLogin = await shopLogin(guest, site.checkout, customer.login, password);
      const tillCheckout = await guest.open(site.checkout);
      const tillAccount = await guest.open(site.my_account);
      check('checkout: the customer logs in there with the password alone and stays on the checkout with the cart', tillLogin.status === 302 && tillAccount.text.includes('woocommerce-MyAccount-navigation') && tillCheckout.status === 200 && !/name="woocommerce-login-nonce"/.test(tillCheckout.text) && /place_order|wc-block-checkout/.test(tillCheckout.text), 'status ' + tillLogin.status + ' ' + tillLogin.location);
    } else {
      console.log('      (the checkout page has no login form on this site: not checked)');
    }
    const orders = await visitor.request(BASE + '/wp-json/wc/v3/orders');
    check('the REST API of WooCommerce without a key keeps its own refusal (401, not the 404 of this plugin)', orders.status === 401, 'status ' + orders.status);
    const customers = await visitor.request(BASE + '/wp-json/wc/v3/customers');
    check('the same for its customers address', customers.status === 401, 'status ' + customers.status);
  }

  fs.unlinkSync(REQUIRE_FILE);
  await sleep(300);
  const after = session();
  const afterLogin = await after.login(none.login, password);
  check('with the requirement off again the account without a second step logs in with the password', afterLogin.status === 302 && await after.inPanel(), 'status ' + afterLogin.status);
}

main()
  .catch((error) => {
    failed++;
    console.log('FAIL  the test stopped: ' + (error && error.stack ? error.stack : error));
  })
  .finally(async () => {
    for (const file of [REQUIRE_FILE, ROLES_FILE, PAUSE_FILE]) {
      if (file && fs.existsSync(file)) fs.unlinkSync(file);
    }
    try {
      wp('eval-file', ACCOUNTS, 'delete');
    } catch (error) {
      failed++;
      console.log('FAIL  the test accounts were not removed: ' + error.message);
    }
    try {
      if (settingBefore === null || settingBefore === false) wp('option', 'delete', SETTINGS);
      else wp('option', 'update', SETTINGS, JSON.stringify(settingBefore), '--format=json');
    } catch (error) {
      // "delete" of an option that is not there ends with an error; nothing to restore then.
    }
    await clearMail().catch(() => {});
    console.log('\n' + passed + ' checks passed.');
    console.log(failed ? 'FAILED: ' + failed : 'ALL PASSED');
    process.exit(failed ? 1 : 0);
  });
