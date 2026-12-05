// Synthetic instagram.com: the pages that show the signed-in account, the video upload, and configure_to_clips as the
// web composer sends it. No real credentials or requests. Never deploy it.
const { createHash } = require('node:crypto');
let scenario = '';
let checks = 0;
let uploads = new Map();
let configures = 0;
let posts = [];
const DTSG = 'fixture-dtsg-token';
const LSD = 'fixture-lsd-token';
const send = (res, code, value, headers = {}) => {
  res.writeHead(code, { 'Content-Type': 'application/json', ...headers });
  res.end(typeof value === 'string' ? value : JSON.stringify(value));
};
const page = (res, code, html, headers = {}) => {
  res.writeHead(code, { 'Content-Type': 'text/html', ...headers });
  res.end(html);
};
// The page definitions instagram.com's composer reads its form parameters from.
const composer = () => [
  `["DTSGInitialData",[],{"token":"${DTSG}"},258]`,
  `["LSD",[],{"token":"${LSD}"},323]`,
  '["SprinkleConfig",[],{"param_name":"jazoest","version":2,"should_randomize":false},2111]',
  '["CurrentUserInitialData",[],{"ACCOUNT_ID":"17841400000000000","USER_ID":"0","NAME":"Tester"},270]',
  '["SiteData",[],{"client_revision":1029000000,"haste_session":"20430.HYP:instagram_web_pkg.2.1...0","hsi":"7580000000000000000","comet_env":1,"wbloks_env":false,"spin":4,"__spin_r":1029000000,"__spin_b":"trunk","__spin_t":1764900000},317]',
  '["InstagramWebPushInfo",[],{"rollout_hash":"1029000000"},2]',
].join(',');
module.exports = async (req, res) => {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  const bytes = Buffer.concat(chunks);
  const path = new URL(req.url, 'http://fixture').pathname;
  if (req.method === 'POST' && path === '/__reset') {
    ({ scenario = '' } = bytes.length ? JSON.parse(bytes) : {});
    checks = 0; uploads = new Map(); configures = 0; posts = [];
    return send(res, 200, { reset: true });
  }
  if (path === '/__stats') return send(res, 200, { checks, uploads: [...uploads.values()], configures, posts });
  const cookies = Object.fromEntries((req.headers.cookie || '').split('; ').map((part) => {
    const at = part.indexOf('='); return [part.slice(0, at), part.slice(at + 1)];
  }));
  if (cookies.foreign) return send(res, 400, { message: 'Unrelated cookies forwarded' });
  const signedIn = cookies.sessionid === 'fixture-instagram-session' && scenario !== 'expired';

  if (req.method === 'POST' && path.startsWith('/rupload_igvideo/')) {
    const params = JSON.parse(req.headers['x-instagram-rupload-params'] || '{}');
    const entity = `fb_uploader_${params.upload_id}`;
    if (!signedIn || req.headers['x-csrftoken'] !== cookies.csrftoken || req.headers['x-ig-app-id'] !== '936619743392459'
      || path !== `/rupload_igvideo/${entity}` || req.headers['x-entity-name'] !== entity
      || Number(req.headers['x-entity-length']) !== bytes.length || req.headers.offset !== '0'
      || params.is_clips_video !== '1' || params.media_type !== 2 || params.extract_cover_frame !== '1'
      || !params.upload_media_width || !params.upload_media_height || !params.upload_media_duration_ms
      || !['video/mp4', 'video/quicktime'].includes(req.headers['content-type']) || scenario === 'upload-failed') {
      return send(res, 400, { status: 'fail', message: 'Upload not accepted' });
    }
    uploads.set(params.upload_id, { id: params.upload_id, sha256: createHash('sha256').update(bytes).digest('hex'), width: params.upload_media_width, height: params.upload_media_height, durationMs: params.upload_media_duration_ms });
    return send(res, 200, { status: 'ok', upload_id: params.upload_id });
  }

  if (req.method === 'POST' && path === '/api/v1/media/configure_to_clips/') {
    configures++;
    const form = Object.fromEntries(new URLSearchParams(bytes.toString()));
    const numeric = `2${[...DTSG].reduce((sum, char) => sum + char.charCodeAt(0), 0)}`;
    const { signed_body: signed, ...rest } = form;
    const fields = Object.fromEntries(Object.entries(rest).filter(([key]) => !key.startsWith('__') && !['fb_dtsg', 'lsd', 'jazoest'].includes(key)));
    if (!signedIn || form.fb_dtsg !== DTSG || form.lsd !== LSD || form.jazoest !== numeric || req.headers['x-fb-lsd'] !== LSD
      || req.headers['x-instagram-ajax'] !== '1029000000' || req.headers['x-ig-d'] !== 'www' || form.__user !== '0'
      || form.__a !== '1' || form.__comet_req !== '1' || signed !== `SIGNATURE.${JSON.stringify(fields)}`
      || !uploads.has(form.upload_id) || form.clips_share_preview_to_feed !== '1' || form.source_type !== 'library') {
      return send(res, 200, 'for (;;);{"__ar":1,"error":1357004,"errorSummary":"Sorry, something went wrong"}');
    }
    if (scenario === 'empty') return page(res, 200, '');
    if (scenario === 'refused') return send(res, 200, 'for (;;);{"__ar":1,"payload":{"status":"fail","statusCode":400,"message":"Not accepted"}}');
    // The web composer repeats the same request while Instagram processes the video.
    if ((scenario === '' && configures === 1) || scenario === 'processing') return send(res, 200, 'for (;;);{"__ar":1,"payload":{"statusCode":202}}');
    const code = `DFix${posts.length}Reel`;
    posts.push({ code, caption: form.caption, upload: form.upload_id });
    // Media IDs are larger than 2^53, as Instagram's are.
    return send(res, 200, `for (;;);{"__ar":1,"payload":{"media":{"pk":3790000000000000000${posts.length},"id":"3790000000000000000${posts.length}_${cookies.ds_user_id}","code":"${code}","media_type":2,"product_type":"clips","user":{"pk":"${scenario === 'other-owner' ? '99999' : cookies.ds_user_id}","username":"tester"},"caption":{"text":${JSON.stringify(form.caption)}}},"status":"ok"}}`);
  }

  if (req.method !== 'GET') return send(res, 404, { message: 'Unknown fixture route', status: 'fail' });
  checks++;
  if (scenario === 'limited') return page(res, 429, '<html>Please wait a few minutes before you try again.</html>');
  if (scenario === 'checkpoint') return page(res, 302, '', { Location: 'https://www.instagram.com/challenge/?next=/' });
  // Signed out, instagram.com shows its login page; signed in, its pages name the viewer's ID.
  if (!signedIn) return page(res, 302, '', { Location: 'https://www.instagram.com/accounts/login/?next=%2F' });
  const viewer = `<script>{"viewer":{"user":{"id":"${cookies.ds_user_id}"}},"NON_FACEBOOK_USER_ID":"17841400000000000"}</script>`;
  if (path === '/') {
    return page(res, 200, `<html>${viewer}<script>${scenario === 'no-composer' ? '' : composer()}</script><div>Followed by tester</div></html>`);
  }
  // The profile page names its account's ID; someone_else is another account.
  const profile = { '/tester/': '12345', '/someone_else/': '99999' }[path];
  if (!profile) return page(res, 404, '<html>Sorry, this page isn\'t available.</html>');
  const ids = scenario === 'two-ids' ? `"profile_id":"${profile}","profile_id":"55555"` : `"profile_id":"${profile}"`;
  return page(res, 200, `<html>${viewer}<script>{${ids},"username":"${path.slice(1, -1)}"}</script></html>`);
};
