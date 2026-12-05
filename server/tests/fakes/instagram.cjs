// Synthetic Instagram web protocol: the signed-in account check. No real credentials or requests. Never deploy it.
let scenario = '';
let checks = 0;
const send = (res, code, value) => {
  res.writeHead(code, { 'Content-Type': 'application/json' });
  res.end(JSON.stringify(value));
};
module.exports = async (req, res) => {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  const bytes = Buffer.concat(chunks);
  const path = new URL(req.url, 'http://fixture').pathname;
  if (req.method === 'POST' && path === '/__reset') {
    ({ scenario = '' } = bytes.length ? JSON.parse(bytes) : {});
    checks = 0;
    return send(res, 200, { reset: true });
  }
  if (path === '/__stats') return send(res, 200, { checks });
  const cookies = Object.fromEntries((req.headers.cookie || '').split('; ').map((part) => {
    const at = part.indexOf('='); return [part.slice(0, at), part.slice(at + 1)];
  }));
  if (cookies.foreign) return send(res, 400, { message: 'Unrelated cookies forwarded' });
  const info = path.match(/^\/api\/v1\/users\/([0-9]+)\/info\/$/);
  if (req.method !== 'GET' || !info) return send(res, 404, { message: 'Unknown fixture route', status: 'fail' });
  checks++;
  // The web client's headers, as instagram.com's own pages send them.
  if (req.headers['x-ig-app-id'] !== '936619743392459' || req.headers['x-csrftoken'] !== cookies.csrftoken) {
    return send(res, 400, { message: 'useragent mismatch', status: 'fail' });
  }
  if (cookies.sessionid !== 'fixture-instagram-session' || scenario === 'expired') {
    return send(res, 401, { message: 'login_required', require_login: true, status: 'fail' });
  }
  if (scenario === 'checkpoint') return send(res, 400, { message: 'checkpoint_required', status: 'fail' });
  if (scenario === 'limited') return send(res, 429, { message: 'Please wait a few minutes before you try again.', status: 'fail' });
  const pk = scenario === 'other-id' ? '99999' : info[1];
  return send(res, 200, { user: { pk, pk_id: pk, username: scenario === 'wrong-handle' ? 'someone_else' : 'tester' }, status: 'ok' });
};
