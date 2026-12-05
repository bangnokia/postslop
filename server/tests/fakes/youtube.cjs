// Synthetic youtube.com pages for the signed-in channel check. No real credentials or requests. Never deploy it.
let scenario = '';
let checks = 0;
const CHANNEL = 'UCfixtureChannel00000000';
const OTHER = 'UCanotherChannel00000000';
const page = (res, code, html, headers = {}) => {
  res.writeHead(code, { 'Content-Type': 'text/html', ...headers });
  res.end(html);
};
module.exports = async (req, res) => {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  const bytes = Buffer.concat(chunks);
  const path = new URL(req.url, 'http://fixture').pathname;
  if (req.method === 'POST' && path === '/__reset') {
    ({ scenario = '' } = bytes.length ? JSON.parse(bytes) : {});
    checks = 0;
    return page(res, 200, '{"reset":true}', { 'Content-Type': 'application/json' });
  }
  if (path === '/__stats') return page(res, 200, JSON.stringify({ checks }), { 'Content-Type': 'application/json' });
  const cookies = Object.fromEntries((req.headers.cookie || '').split('; ').map((part) => {
    const at = part.indexOf('='); return [part.slice(0, at), part.slice(at + 1)];
  }));
  if (cookies.foreign) return page(res, 400, 'Unrelated cookies forwarded');
  checks++;
  if (scenario === 'limited') return page(res, 429, '<html>Too many requests</html>');
  const signedIn = cookies.SID === 'fixture-sid' && cookies.LOGIN_INFO && scenario !== 'expired';
  // youtube.com/upload sends a signed-in browser to its channel in YouTube Studio, and anyone else to sign in.
  if (path === '/upload') {
    return page(res, 303, '', { Location: signedIn
      ? `https://studio.youtube.com/channel/${scenario === 'other-channel' ? OTHER : CHANNEL}/videos/upload?d=ud`
      : 'https://accounts.google.com/ServiceLogin?service=youtube&continue=https%3A%2F%2Fwww.youtube.com%2Fupload' });
  }
  const channel = { '/@tester': CHANNEL, '/@someone_else': OTHER }[path];
  if (!channel) return page(res, 404, '<html>This page isn\'t available.</html>');
  return page(res, 200, `<html><head><link rel="canonical" href="https://www.youtube.com/channel/${channel}"></head></html>`);
};
