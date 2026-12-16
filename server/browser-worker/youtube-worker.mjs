// Postslop's background YouTube worker: checks the channel in YouTube Studio and uploads one video through Studio's own
// upload dialog, in the account's private headless Firefox profile. One JSON request on stdin, one JSON result on
// stdout. See docs/youtube.md.
import { firefox } from 'playwright';
import { createHash } from 'node:crypto';
import { chmod, mkdir, open, readFile, rename, rm, stat, writeFile } from 'node:fs/promises';
import { dirname, isAbsolute, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

process.umask(0o077);

const appRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const maximumInputBytes = 256 * 1024;
const domains = ['.youtube.com', 'youtube.com', 'www.youtube.com'];
// An upload takes longer than a check; both end before Postslop's own deadline for the worker.
const operationDeadline = (input) => input?.operation === 'publish' ? 165000 : 60000;

class WorkerError extends Error {
  constructor(message, code = 'unavailable') {
    super(message);
    this.name = 'WorkerError';
    this.code = code;
  }
}

/**
 * One operation at a time per profile; a lock left by a process that died is taken over. A check waits until the
 * given time for the run before it, as the web client may check an account that is already being checked.
 */
async function lockProfile(profilePath, waitUntil = 0) {
  const path = join(profilePath, 'postslop.lock');
  try {
    const handle = await open(path, 'wx', 0o600);
    await handle.writeFile(String(process.pid));
    await handle.close();
    return () => rm(path, { force: true });
  } catch (error) {
    if (error.code !== 'EEXIST') throw error;
    let owner;
    try { owner = await readFile(path, 'utf8'); }
    catch (error) { if (error.code === 'ENOENT') return lockProfile(profilePath, waitUntil); throw error; }
    const pid = Number(owner);
    let alive = true;
    try { if (Number.isInteger(pid) && pid > 0) process.kill(pid, 0); }
    catch (error) { if (error.code === 'ESRCH') alive = false; }
    if (!alive || ((!Number.isInteger(pid) || pid < 1) && Date.now() - (await stat(path)).mtimeMs > 90000)) {
      await rm(path);
      return lockProfile(profilePath, waitUntil);
    }
    if (Date.now() < waitUntil) {
      await new Promise((done) => setTimeout(done, 1000));
      return lockProfile(profilePath, waitUntil);
    }
    throw new WorkerError('Postslop is already checking or uploading to this YouTube channel. Try again shortly.', 'busy');
  }
}

async function readJson(path) {
  try {
    return JSON.parse(await readFile(path, 'utf8'));
  } catch (error) {
    if (error.code === 'ENOENT') return null;
    throw new WorkerError('Postslop could not read its private YouTube state.');
  }
}

async function privateJson(path, value) {
  await mkdir(dirname(path), { recursive: true, mode: 0o700 });
  const temporary = `${path}.${process.pid}.tmp`;
  await writeFile(temporary, JSON.stringify(value), { mode: 0o600 });
  await rename(temporary, path);
  await chmod(path, 0o600);
}

function validateInput(input) {
  if (!input || !['status', 'publish'].includes(input.operation)) throw new WorkerError('Choose a valid YouTube worker operation.');
  if (!/^[a-z0-9._-]{3,30}$/.test(input.handle ?? '')) throw new WorkerError('The YouTube channel handle is missing.');
  if (!isAbsolute(input.profilePath ?? '')) throw new WorkerError('The YouTube worker requires an absolute private profile path.');
  const testing = process.env.POSTSLOP_TEST_MODE === '1';
  // Each YouTube channel has its own profile, named after its handle.
  if (!testing && resolve(input.profilePath) !== join(appRoot, 'storage/browser/youtube', input.handle)) {
    throw new WorkerError('The YouTube worker only uses Postslop’s private YouTube browser profile.');
  }
  const origin = (value, production) => {
    if (value === undefined || value === production) return production;
    const url = new URL(value);
    if (!testing || url.protocol !== 'http:' || !['127.0.0.1', 'localhost'].includes(url.hostname) || url.search || url.hash) {
      throw new WorkerError('A custom YouTube origin is only allowed for local worker tests.');
    }
    return `${url.origin}${url.pathname.replace(/\/$/, '')}`;
  };
  const studio = origin(input.studioUrl, 'https://studio.youtube.com');
  const youtube = origin(input.youtubeUrl, 'https://www.youtube.com');
  if (input.operation === 'status') return { ...input, studio, youtube };
  if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(input.requestId ?? '')) {
    throw new WorkerError('A YouTube upload requires a unique request ID.');
  }
  if (typeof input.title !== 'string' || input.title.trim() === '' || [...input.title].length > 100 || /[<>]/.test(input.title)) {
    throw new WorkerError('A YouTube title is required: up to 100 characters, without < or >.');
  }
  if (typeof input.description !== 'string' || [...input.description].length > 5000 || /[<>]/.test(input.description)) {
    throw new WorkerError('A YouTube description is up to 5,000 characters, without < or >.');
  }
  if (!['public', 'unlisted', 'private'].includes(input.visibility)) throw new WorkerError('Choose public, unlisted or private.');
  // The video is a file Postslop wrote into this account's profile for this upload.
  if (!isAbsolute(input.videoPath ?? '') || dirname(resolve(input.videoPath)) !== resolve(input.profilePath)) {
    throw new WorkerError('The YouTube video must be in the account’s private profile.');
  }
  return { ...input, studio, youtube };
}

/**
 * Loads the imported session into the profile only when it is a new import. The profile keeps the cookies Google
 * rotates as it browses; loading the older imported ones again would look like a replayed session.
 */
async function importSession(context, input) {
  const state = input.session;
  if (!Array.isArray(state?.cookies)) throw new WorkerError('Import your signed-in YouTube session into Postslop first.', 'session_missing');
  const cookies = state.cookies.filter((cookie) => cookie && domains.includes(cookie.domain)
    && typeof cookie.name === 'string' && typeof cookie.value === 'string'
    && (cookie.expires === -1 || (Number.isFinite(cookie.expires) && cookie.expires > Date.now() / 1000)))
    .map(({ name, value, domain, path, expires, httpOnly, secure, sameSite }) => ({
      name, value, domain, path: typeof path === 'string' ? path : '/', expires,
      httpOnly: Boolean(httpOnly), secure: Boolean(secure),
      sameSite: ['Strict', 'Lax', 'None'].includes(sameSite) ? sameSite : 'Lax',
    }));
  if (!['SID', 'SAPISID', 'LOGIN_INFO'].every((name) => cookies.some((cookie) => cookie.name === name && cookie.value))) {
    throw new WorkerError('The imported YouTube session is missing its sign-in cookies. Import it again.', 'session_missing');
  }
  // Every cookie counts: Google keeps SID and LOGIN_INFO for months, so a fresh import may differ only in the
  // short-lived ones (__Secure-1PSIDTS, SIDCC) that bring a signed-out profile back.
  const fingerprint = createHash('sha256').update(JSON.stringify(cookies
    .map(({ name, domain, value }) => [name, domain, value]).sort())).digest('hex');
  const metadataPath = join(input.profilePath, 'postslop-session.json');
  const previous = await readJson(metadataPath);
  if (previous?.sourceAuthentication !== fingerprint) {
    await context.clearCookies({ domain: /(^|\.)youtube\.com$/ });
    await context.addCookies(cookies);
    await privateJson(metadataPath, { sourceAuthentication: fingerprint });
  }
}

/** The channel YouTube Studio opens, once it is the one the handle names. */
async function signedInChannel(page, input) {
  await page.goto(`${input.studio}/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  await page.waitForFunction(() => window.ytcfg?.get?.('CHANNEL_ID') || /accounts\.google\.com/.test(location.host), null, { timeout: 30000 })
    .catch(() => {});
  const studio = await page.evaluate(() => ({ loggedIn: window.ytcfg?.get?.('LOGGED_IN'), channel: window.ytcfg?.get?.('CHANNEL_ID') }))
    .catch(() => ({}));
  if (studio.loggedIn !== true || !/^UC[A-Za-z0-9_-]{22}$/.test(studio.channel ?? '')) {
    throw new WorkerError('The saved YouTube session is signed out or expired. Import your signed-in session again.', 'signed_out');
  }
  // A YouTube page renews Google's short-lived sign-in cookies (__Secure-1PSIDTS, SIDCC) about 20 seconds after it
  // loads; a session whose cookies are never renewed is signed out within hours, so the worker waits for it.
  const rotated = page.waitForResponse((answer) => /^https:\/\/accounts\.youtube\.com\/RotateCookies$/.test(answer.url().split('?')[0]), { timeout: 30000 })
    .catch(() => null);
  const response = await page.goto(`${input.youtube}/@${input.handle}`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  if (response?.status() === 404) throw new WorkerError(`There is no YouTube channel @${input.handle}. Import it again with its handle.`, 'no_channel');
  await rotated;
  const canonical = await page.locator('link[rel="canonical"]').getAttribute('href', { timeout: 10000 }).catch(() => null);
  const named = /\/channel\/(UC[A-Za-z0-9_-]{22})$/.exec(canonical ?? '')?.[1];
  if (!named) throw new WorkerError(`YouTube did not say which channel @${input.handle} is. Try again later.`, 'unavailable');
  if (named !== studio.channel) {
    throw new WorkerError(`The saved YouTube session is signed in to another channel than @${input.handle}. Switch to it in your browser and import again.`, 'account_mismatch');
  }
  return studio.channel;
}

async function verifyPrompt(page) {
  return page.getByText('Verify it\'s you').isVisible().catch(() => false);
}

async function replaceText(page, box, text) {
  await box.click();
  await page.keyboard.press('Control+A');
  await page.keyboard.press('Delete');
  if (text !== '') await page.keyboard.insertText(text);
}

async function publish(page, input, channel, submit, diagnostic) {
  diagnostic.stage = 'upload';
  await page.goto(`${input.studio}/channel/${channel}/videos/upload?d=ud`, { waitUntil: 'domcontentloaded', timeout: 45000 });
  const picker = page.locator('input[type=file]');
  await picker.waitFor({ state: 'attached', timeout: 45000 });
  await picker.setInputFiles(input.videoPath);
  const title = page.locator('#title-textarea #textbox');
  await title.waitFor({ timeout: 60000 });
  if (await verifyPrompt(page)) {
    throw new WorkerError('Google asks to verify this browser before it uploads. Nothing was published; the upload stays a private draft in YouTube Studio.', 'challenge');
  }
  diagnostic.stage = 'details';
  await replaceText(page, title, input.title);
  await replaceText(page, page.locator('#description-textarea #textbox'), input.description);
  await page.locator('tp-yt-paper-radio-button[name="VIDEO_MADE_FOR_KIDS_NOT_MFK"]').click();
  diagnostic.stage = 'visibility';
  const choice = page.locator(`tp-yt-paper-radio-button[name="${input.visibility.toUpperCase()}"]`);
  for (let step = 0; step < 4 && !(await choice.isVisible().catch(() => false)); step++) {
    await page.locator('#next-button').click();
    await page.waitForTimeout(1500);
  }
  await choice.click();
  const done = page.locator('#done-button');
  // Studio enables its Done button once the upload has finished.
  await page.waitForFunction(() => {
    const button = document.querySelector('#done-button');
    return button && button.getAttribute('aria-disabled') !== 'true' && !button.hasAttribute('disabled');
  }, null, { timeout: 90000 });
  // The address YouTube gives the video once it has one, such as https://youtube.com/shorts/ID.
  const link = await page.waitForFunction(() => [...document.querySelectorAll('ytcp-uploads-dialog a[href]')]
    .map((anchor) => anchor.href).find((href) => /youtu\.?be(?:\.com)?\/(?:shorts\/|watch\?v=)?[A-Za-z0-9_-]{11}/.test(href)) ?? null,
  null, { timeout: 60000, polling: 1000 }).then((handle) => handle.jsonValue()).catch(() => null);
  const id = /(?:shorts\/|youtu\.be\/|[?&]v=)([A-Za-z0-9_-]{11})/.exec(link ?? '')?.[1];
  if (!id) throw new WorkerError('YouTube Studio did not give the video an address. Nothing was published; the upload stays a private draft.', 'upload_failed');
  if (await verifyPrompt(page)) {
    throw new WorkerError('Google asks to verify this browser before it publishes. Nothing was published; the upload stays a private draft in YouTube Studio.', 'challenge');
  }
  diagnostic.stage = 'submit';
  await submit();
  await done.click();
  // While its copyright and policy checks run, Studio asks again before publishing ("We're still checking your
  // content"). The explicit publish already decided, so its "Publish anyway" button is clicked when it appears.
  await page.getByRole('button', { name: 'Publish anyway' }).click({ timeout: 8000 }).catch(() => {});
  // Studio confirms with a dialog naming the video: "Video published" with its share options, or "Video processing"
  // ("Your … video is still processing") while YouTube finishes it. Either means it is saved as chosen.
  const confirmed = await page.waitForFunction((title) => {
    const text = (document.body?.innerText ?? '').replace(/\s+/g, ' ');
    return /Video published|Video processing|is still processing/.test(text) && text.includes(title.replace(/\s+/g, ' '));
  }, input.title, { timeout: 45000, polling: 500 }).then(() => true).catch(() => false);
  await page.screenshot({ path: join(input.profilePath, 'last-publish.png'), timeout: 3000 }).catch(() => {});
  if (!confirmed) return { platform: 'youtube', status: 'unknown', code: 'unknown', error: 'YouTube Studio did not confirm the video. Check your channel before trying again; this request will not be resubmitted.' };
  return { platform: 'youtube', status: 'published', url: link.includes('/shorts/') ? `https://www.youtube.com/shorts/${id}` : `https://www.youtube.com/watch?v=${id}` };
}

export async function runWorker(rawInput) {
  let input;
  let context;
  let unlock;
  let submitted = false;
  let journalPath;
  let deadline;
  const diagnostic = { stage: 'start' };
  const failure = (message, code) => rawInput?.operation === 'status'
    ? { id: 'youtube', label: 'YouTube', available: false, code, reason: message }
    : { platform: 'youtube', status: submitted ? 'unknown' : 'failed', code: submitted ? 'unknown' : code, error: message };
  try {
    try { input = validateInput(rawInput); }
    catch (error) { if (error instanceof WorkerError) error.code = 'invalid_request'; throw error; }
    await mkdir(input.profilePath, { recursive: true, mode: 0o700 });
    await chmod(input.profilePath, 0o700);
    unlock = await lockProfile(input.profilePath, input.operation === 'status' ? Date.now() + 45000 : 0);
    if (input.operation === 'publish') {
      journalPath = join(input.profilePath, 'postslop-requests', `${input.requestId}.json`);
      const previous = await readJson(journalPath);
      if (previous?.result) return previous.result;
      if (previous?.submitted) return { platform: 'youtube', status: 'unknown', code: 'unknown', error: 'This request was already submitted to YouTube without a confirmed outcome. Check your channel; Postslop will not submit it twice.' };
    }
    const work = async () => {
      context = await firefox.launchPersistentContext(join(input.profilePath, 'firefox'), {
        headless: true,
        viewport: { width: 1400, height: 1000 },
        acceptDownloads: false,
        // The browser presents as the one the session came from, where that was Firefox.
        ...(typeof input.session?.userAgent === 'string' && input.session.userAgent.includes('Firefox/') && /^[\x20-\x7E]{1,300}$/.test(input.session.userAgent)
          ? { userAgent: input.session.userAgent } : {}),
      });
      context.setDefaultTimeout(20000);
      diagnostic.stage = 'account';
      await importSession(context, input);
      const page = context.pages()[0] ?? await context.newPage();
      diagnostic.page = page;
      const channel = await signedInChannel(page, input);
      if (input.operation === 'status') return { id: 'youtube', label: 'YouTube', available: true, handle: input.handle };
      return publish(page, input, channel, async () => {
        await privateJson(journalPath, { submitted: true, at: new Date().toISOString() });
        submitted = true;
      }, diagnostic);
    };
    const timeout = new Promise((_, reject) => {
      deadline = setTimeout(() => reject(new WorkerError(submitted
        ? 'Postslop timed out after publishing to YouTube. Check your channel before trying again; this request will not be resubmitted.'
        : 'Postslop’s background YouTube operation timed out. Nothing was published.')), operationDeadline(input));
    });
    const result = await Promise.race([work(), timeout]);
    if (submitted) await privateJson(journalPath, { submitted: true, result });
    return result;
  } catch (error) {
    const code = error instanceof WorkerError ? error.code : diagnostic.stage === 'account' ? 'unavailable' : 'upload_failed';
    if (input && unlock) {
      await diagnostic.page?.screenshot({ path: join(input.profilePath, 'last-error.png'), timeout: 3000 }).catch(() => {});
      await privateJson(join(input.profilePath, 'last-error.json'), {
        stage: diagnostic.stage, code, submitted, at: new Date().toISOString(),
        errorName: ['WorkerError', 'Error', 'TimeoutError'].includes(error?.name) ? error.name : 'Error',
        // The browser's own words, kept in the private profile to find the cause of an unexpected failure.
        detail: error instanceof WorkerError ? undefined : String(error?.message ?? error).slice(0, 500),
      }).catch(() => {});
    }
    const message = error instanceof WorkerError ? error.message : submitted
      ? 'Postslop lost confirmation after publishing to YouTube. Check your channel before trying again; this request will not be resubmitted.'
      : diagnostic.stage === 'account' || input?.operation === 'status'
        ? 'Postslop could not check YouTube in its background browser. Check the connection or import the session again.'
        : 'YouTube Studio did not take the upload as expected. Nothing was published; check Studio for a private draft.';
    if (!(error instanceof WorkerError)) process.stderr.write(`YouTube worker stopped (${error?.name ?? 'Error'}) at ${diagnostic.stage}.\n`);
    return failure(message, code);
  } finally {
    clearTimeout(deadline);
    if (context) await context.close().catch(() => {});
    if (unlock) await unlock();
  }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  let raw = '';
  let responded = false;
  const respond = (result) => {
    if (responded) return;
    responded = true;
    process.stdout.write(`${JSON.stringify(result)}\n`, () => process.exit(0));
  };
  try {
    process.stdin.setEncoding('utf8');
    for await (const chunk of process.stdin) {
      raw += chunk;
      if (Buffer.byteLength(raw) > maximumInputBytes) throw new WorkerError('The YouTube request is too large.');
    }
    respond(await runWorker(JSON.parse(raw)));
  } catch {
    respond({ platform: 'youtube', status: 'failed', code: 'invalid_request', error: 'Postslop received an invalid YouTube worker request.' });
  }
}
