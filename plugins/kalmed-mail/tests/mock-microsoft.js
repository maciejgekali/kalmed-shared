// A local stand-in for the two Microsoft services the plugin talks to: the token endpoint of
// Microsoft Entra and "sendMail" of Microsoft Graph. It never sends anything anywhere; it records
// what it was asked and answers the way the real services are documented to answer.
//
//   node mock-microsoft.js [port] [mailbox]   (defaults: 8099, reception@kalmed.co.uk; listens on 127.0.0.1 only)
//
// Behaviour is steered from the test through markers in the message subject:
//   [revoke-token]  first request: the token is declared expired (401); the next token works
//   [429-once]      first request: 429 with "Retry-After: 1"; the second one is accepted
//   [500]           always 500
//   [500-once]      first request: 500; the second one is accepted
//   [400]           always 400 ErrorInvalidRequest (a message Graph will never take)
//   [403]           always 403 ErrorAccessDenied
// A mailbox other than the allowed one (second argument) is refused with 403, like an application
// limited to one mailbox in Exchange Online.
//
//   GET  /__requests   everything recorded so far, as JSON
//   POST /__reset      forget recorded requests and the "…-once" subjects already seen (issued tokens stay valid)
//   POST /__reset?keep=markers   forget recorded requests only

const http = require('http');
const crypto = require('crypto');

const port = parseInt(process.argv[2] || '8099', 10);
const GOOD_SECRET = 'test-secret';
const KNOWN_TENANT = 'test-tenant';
const ALLOWED_MAILBOX = (process.argv[3] || 'reception@kalmed.co.uk').toLowerCase();

let requests = [];
let tokens = new Set();
let tokenCounter = 0;
let seenMarkers = new Set();

function send(res, status, body, headers = {}) {
  const text = body === null ? '' : JSON.stringify(body);
  res.writeHead(status, { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(text), ...headers });
  res.end(text);
}

function graphError(res, status, code, message, headers = {}) {
  send(res, status, { error: { code, message } }, headers);
}

http
  .createServer((req, res) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const raw = Buffer.concat(chunks);
      const url = new URL(req.url, 'http://127.0.0.1');

      if (req.method === 'GET' && url.pathname === '/__requests') {
        return send(res, 200, requests);
      }
      if (req.method === 'POST' && url.pathname === '/__reset') {
        requests = [];
        if (url.searchParams.get('keep') !== 'markers') {
          seenMarkers = new Set();
        }
        return send(res, 200, { ok: true });
      }

      const tokenMatch = url.pathname.match(/^\/([^/]+)\/oauth2\/v2\.0\/token$/);
      if (req.method === 'POST' && tokenMatch) {
        const form = new URLSearchParams(raw.toString('utf8'));
        const record = {
          kind: 'token',
          tenant: decodeURIComponent(tokenMatch[1]),
          client_id: form.get('client_id'),
          scope: form.get('scope'),
          grant_type: form.get('grant_type'),
          contentType: req.headers['content-type'] || '',
        };
        if (record.tenant !== KNOWN_TENANT) {
          record.status = 400;
          requests.push(record);
          return send(res, 400, {
            error: 'invalid_request',
            error_description: "AADSTS90002: Tenant '" + record.tenant + "' not found.\r\nTrace ID: 00000000-0000-0000-0000-000000000000\r\nTimestamp: 2026-12-01 13:00:00Z",
            error_codes: [90002],
          });
        }
        if (form.get('client_secret') !== GOOD_SECRET || form.get('grant_type') !== 'client_credentials') {
          record.status = 401;
          requests.push(record);
          return send(res, 401, {
            error: 'invalid_client',
            error_description: 'AADSTS7000215: Invalid client secret provided. Ensure the secret being sent in the request is the client secret value, not the client secret ID.\r\nTrace ID: 00000000-0000-0000-0000-000000000000',
            error_codes: [7000215],
          });
        }
        const token = 'token-' + ++tokenCounter;
        tokens.add(token);
        record.status = 200;
        requests.push(record);
        return send(res, 200, { token_type: 'Bearer', expires_in: 3599, ext_expires_in: 3599, access_token: token });
      }

      const mailMatch = url.pathname.match(/^\/v1\.0\/users\/([^/]+)\/sendMail$/);
      if (req.method === 'POST' && mailMatch) {
        const mailbox = decodeURIComponent(mailMatch[1]);
        const token = (req.headers.authorization || '').replace(/^Bearer /, '');
        let payload = null;
        try {
          payload = JSON.parse(raw.toString('utf8'));
        } catch {
          payload = null;
        }
        const message = payload && payload.message ? payload.message : {};
        const subject = String(message.subject || '');
        // Attachments are recorded as size and checksum, not as megabytes of base64.
        const attachments = (message.attachments || []).map((a) => {
          const bytes = Buffer.from(String(a.contentBytes || ''), 'base64');
          return { ...a, contentBytes: undefined, size: bytes.length, sha256: crypto.createHash('sha256').update(bytes).digest('hex') };
        });
        const record = {
          kind: 'sendMail',
          mailbox,
          token,
          contentType: req.headers['content-type'] || '',
          bytes: raw.length,
          saveToSentItems: payload ? payload.saveToSentItems : undefined,
          message: { ...message, attachments: attachments.length ? attachments : undefined },
        };
        const finish = (status, fn) => {
          record.status = status;
          requests.push(record);
          fn();
        };

        if (!payload) {
          return finish(400, () => graphError(res, 400, 'BadRequest', 'Unable to read JSON request payload.'));
        }
        if (!tokens.has(token)) {
          return finish(401, () => graphError(res, 401, 'InvalidAuthenticationToken', 'Access token is empty or not valid.'));
        }
        if (subject.includes('[revoke-token]') && !seenMarkers.has('revoke:' + subject)) {
          seenMarkers.add('revoke:' + subject);
          tokens.delete(token);
          return finish(401, () => graphError(res, 401, 'InvalidAuthenticationToken', 'Lifetime validation failed, the token is expired.'));
        }
        if (mailbox.toLowerCase() !== ALLOWED_MAILBOX || subject.includes('[403]')) {
          return finish(403, () => graphError(res, 403, 'ErrorAccessDenied', 'Access is denied. Check credentials and try again.'));
        }
        if (subject.includes('[429-once]') && !seenMarkers.has('429:' + subject)) {
          seenMarkers.add('429:' + subject);
          return finish(429, () => graphError(res, 429, 'ApplicationThrottled', 'Application is over its MailboxConcurrency limit.', { 'Retry-After': '1' }));
        }
        if (subject.includes('[500-once]') && !seenMarkers.has('500:' + subject)) {
          seenMarkers.add('500:' + subject);
          return finish(500, () => graphError(res, 500, 'generalException', 'An internal server error occurred.'));
        }
        if (subject.includes('[400]')) {
          return finish(400, () => graphError(res, 400, 'ErrorInvalidRequest', 'The request is not valid.'));
        }
        if (subject.includes('[500]')) {
          return finish(500, () => graphError(res, 500, 'generalException', 'An internal server error occurred.'));
        }
        if (!Array.isArray(message.toRecipients) || message.toRecipients.length === 0) {
          return finish(400, () => graphError(res, 400, 'ErrorInvalidRecipients', "At least one recipient isn't valid."));
        }
        return finish(202, () => {
          res.writeHead(202, { 'Content-Length': 0 });
          res.end();
        });
      }

      requests.push({ kind: 'unknown', method: req.method, path: url.pathname });
      send(res, 404, { error: { code: 'ResourceNotFound', message: 'Unknown path in the stand-in.' } });
    });
  })
  .listen(port, '127.0.0.1', () => {
    console.log('Stand-in for Microsoft listening on http://127.0.0.1:' + port);
  });
