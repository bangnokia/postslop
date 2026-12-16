# HTTP API

The web client talks to the core through this API. The command line (`bin/postslop`) runs the same core directly; both follow the same rules.

Base URL: `SERVER_ADDRESS` from `server/.env` (`http://127.0.0.1:8087` by default). When `POSTSLOP_TOKEN` is set in `server/.env`, every `/api/` request requires `Authorization: Bearer <POSTSLOP_TOKEN>`, from any host; when it is empty, the API is open to anyone who can reach it. The token is private and must not appear in examples, logs or shared files. `POST` and `PUT` bodies must be `Content-Type: application/json`. Responses are not cached.

## Posts and their lifecycle

```
draft ──▶ scheduled ──▶ publishing ──▶ published | partial | failed | unknown
  └─────────────────────────▲   (publish now)
```

Publishing never makes a request wait on the sites. `mode: "now"` and `POST …/publish` answer at once with the post `publishing` and each result `queued`. Every site has its own queue and worker in `postslop start`, so the sites are sent at the same time, each one post after another. A result goes `queued`, then `sending`, then its outcome. Poll `GET /api/v1/posts/{id}` until the status is no longer `queued` or `publishing`. A post on its way can no longer be edited or deleted. A result still `queued` after 15 minutes was never sent and becomes `failed`; one left `sending` by a crash becomes `unknown`. (`queued` as a post's status comes only from earlier versions.)

A post is one piece of content for one or more destinations. Each destination has its own result: `published`, `failed` or `unknown`. The post's status adds them up: `published` when every destination published, `partial` when some did, `unknown` when any outcome is unknown, otherwise `failed`.

```json
{
  "id": "00000000-0000-4000-8000-000000000001",
  "status": "partial",
  "text": "A short post",
  "platforms": ["bluesky", "dev-null", "x"],
  "accounts": ["bluesky:example.test", "dev-null:example", "x:example"],
  "images": [{"id": "…", "mimeType": "image/jpeg", "width": 1200, "height": 800, "alt": "A useful description"}],
  "video": null,
  "results": [
    {"platform": "bluesky", "account": "bluesky:example.test", "status": "failed", "error": "Refresh this session and try again."},
    {"platform": "dev-null", "account": "dev-null:example", "status": "unknown", "error": "dev-null.sh did not confirm the post. Check your profile before posting again."},
    {"platform": "x", "account": "x:example", "status": "published", "url": "https://x.com/example/status/123"}
  ],
  "scheduledAt": null,
  "publishedAt": "2026-10-20T09:00:04Z",
  "createdAt": "2026-10-20T09:00:00Z",
  "updatedAt": "2026-10-20T09:00:04Z"
}
```

`platforms` lists the post's sites and `accounts` the account it goes to on each, in the same order. A post goes to each site once, from one account. An entry of `accounts` is a bare site, such as `"x"`, when the post was written while that site held one account or none; it is sent from the site's only account. Before a site gains a second account, every post naming only that site is made to name its existing account, so nothing is left to guess. Each result names its `account` once it is known.

Times are UTC. A URL identifies an existing post on that site; it is never an instruction to send again. A dev-null.sh post that is saved counts as published, even while it awaits moderation. `results` is empty until the post is sent.

### Rules against posting twice

- The post's `id` is the client's request ID. Sending the same ID again returns what was recorded and never sends it again. Different content under an existing ID is refused with 409.
- Before contacting a site, the core moves that destination from `queued` to `sending` in one write, so only one worker ever sends it. A crash leaves it `unknown`; a destination never picked up within 15 minutes becomes `failed`.
- `unknown` is never retried, automatically or by `/retry`: the post may already be live. Check the account first.
- Each site sends one post at a time; different sites send at the same time. Publishing a post already on its way returns it unchanged.

## Accounts — `GET /api/v1/accounts`

A site may hold several accounts, such as your own X account and a product's. An account's `id` is its site and its handle in lowercase, `site:handle`, such as `x:example`. The endpoint answers at once: sign-in checks run in the background, on each site's own queue, because a site such as YouTube takes up to a minute to check. An account not checked in the last ten minutes, or every account with `?refresh=1`, is checked again; until its check is done it has `"checking": true` and shows its last check, if any. Ask again every few seconds until no account is checking. Bluesky may refresh an expired access token with its saved refresh token. X is checked through the private background browser, which opens no window; each X account has its own browser profile.

```json
{
  "accounts": [
    {"id": "x:example", "platform": "x", "label": "X", "available": true, "handle": "example", "enabled": true, "connected": true, "importedAt": "2026-10-20T17:29:06Z", "source": "firefox", "checkedAt": "2026-10-20T17:30:00Z", "maxImages": 4, "textLimit": 280, "maxVideoSeconds": 140},
    {"id": "x:exampleapp", "platform": "x", "label": "X", "available": true, "handle": "exampleapp", "enabled": true, "connected": true, "importedAt": "2026-12-04T08:00:00Z", "source": "firefox", "checkedAt": "2026-12-04T08:00:05Z", "maxImages": 4, "textLimit": 280, "maxVideoSeconds": 140},
    {"id": "bluesky:example.test", "platform": "bluesky", "label": "Bluesky", "available": false, "handle": "example.test", "reason": "Turned off in Postslop.", "enabled": false, "connected": true, "importedAt": "2026-10-20T17:29:06Z", "source": "chrome", "checkedAt": null, "maxImages": 4, "textLimit": 300, "maxVideoSeconds": 180}
  ],
  "platforms": [
    {"id": "x", "label": "X", "accounts": ["x:example", "x:exampleapp"], "maxImages": 4, "textLimit": 280, "maxVideoSeconds": 140, "...": "and the status of x:exampleapp, imported last"},
    {"id": "dev-null", "label": "dev-null.sh", "accounts": [], "available": false, "handle": null, "reason": "Not connected. Run: postslop setup dev-null", "enabled": true, "connected": false, "importedAt": null, "source": null, "checkedAt": null, "maxImages": 3, "textLimit": 4000, "maxVideoSeconds": null}
  ],
  "groups": [
    {"name": "example-app", "accounts": ["x:exampleapp", "bluesky:example.test"]},
    {"name": "personal", "accounts": ["x:example"]}
  ],
  "limits": {"maxImages": 4, "maxImageBytes": 5242880, "maxVideoBytes": 20971520},
  "publishingEnabled": true
}
```

`accounts` lists every account, by site and then by handle. Handles have no leading `@`. An account can be unavailable even when session data exists; show `reason` and let the user pick other destinations. An optional `detail` holds technical information for diagnosing it, such as the background browser's own error, with secrets removed. `textLimit` is for counters; each publisher enforces its site's exact rule. `maxVideoSeconds` is the longest video the site takes from Postslop, or `null` when it takes none.

`platforms` lists every site, `x`, `bluesky`, `dev-null`, `linkedin` and `threads`, with its limits and its accounts' IDs. A site without accounts says how to add one. For clients written when a site held one account, a site also carries the status fields of its most recently imported account.

`groups` lists the groups of accounts by name: a named set, at most one account per site, that a post can go to together.

`connected` says a session is saved. `enabled` is false for an account turned off in Postslop: it keeps its session, is not checked, and a post still addressed to it fails for that site with nothing sent. Offer only accounts that are connected and enabled.

`checkedAt` is the UTC time that account's check completed; it is unchanged when answering from cache, and null for missing or disabled accounts and for an account whose first check is still running. `checking` is true while a check of the account waits on, or runs in, its site's queue. `importedAt` and `source` describe the saved browser session, not proof that it is still accepted.

`POST /api/v1/accounts/{account}/check` checks that account again in the background and answers at once with the single account object, checking; list the accounts for the result. It never checks other accounts, even when their caches are empty or expired. It uses the same access token as the other API endpoints. Disabled accounts are reported without contacting their sites.

Each of these answers at once with the accounts, as `GET /api/v1/accounts` does, with the changed account checked again in the background:

- `PATCH /api/v1/accounts/{account}` with `{"enabled": false}` turns an account off, `true` back on.
- `DELETE /api/v1/accounts/{account}` forgets the account: its session, its place in any group and, for X, its background browser profile. Its posts stay.
- `PUT /api/v1/accounts/{site}` with `{"handle": "example", "session": {"cookies": [...], "origins": [...]}, "source": "firefox"}` saves the account signed in on that site, turned on, and checks it signs in; `postslop setup --to=URL` waits for that check. An account with another handle is added beside the site's others; the same handle replaces that account's session. `postslop setup --to=URL` sends this from the machine with the browser; clients do not build sessions themselves. Its new account's ID is `site:handle` in lowercase.

`{account}` is an account's ID, such as `x:example` (`x%3Aexample` when encoded), or a bare site, `x`, `bluesky`, `dev-null`, `linkedin` or `threads`, while that site holds one account; a bare site holding several is refused with 422, and an unknown account answers `404`. `{site}` is one of those sites.

## Groups

- `PUT /api/v1/groups/{name}` with `{"accounts": ["x:exampleapp", "bluesky:example.test"]}` creates the group or replaces its accounts, and answers `{"groups": [...]}`. A name is lowercase letters, numbers and hyphens, up to 40 characters, starting with a letter or number. A group holds one to five accounts, at most one per site; each must exist.
- `DELETE /api/v1/groups/{name}` deletes the group and answers `{"groups": [...]}`. Its accounts and their posts stay.

Removing an account takes it out of its groups.

## Write a post — `POST /api/v1/posts`

```json
{
  "requestId": "00000000-0000-4000-8000-000000000001",
  "text": "A short post",
  "accounts": ["x:example", "bluesky:example.test", "dev-null:example"],
  "images": [{"mimeType": "image/jpeg", "data": "BASE64_IMAGE_BYTES", "alt": "A useful description"}],
  "mode": "now",
  "scheduledAt": null
}
```

- `requestId`: lowercase UUID, optional (one is made when left out). Reuse it when recovering from a lost response.
- `text`: UTF-8, at most 3,000 characters; may be empty when images or a video are attached.
- `accounts`: where the post goes, at most one per site: accounts' IDs, such as `x:example`, or bare sites, such as `x`. A bare site means that site's only account; when the site holds several, the request is refused with 422 and names them. A bare site without any account is kept for a draft, and sent from the site's only account once it has one. `platforms` is the older name of this field and takes the same values; send one of the two.
- `group`: optional, a group's name. With no `accounts`, the post goes to every account of the group; with `accounts`, a bare site means the group's account on that site. The post records the accounts, not the group, so changing the group later leaves it as it was.
- `images`: at most four, three with dev-null.sh. Each JPEG, PNG or WebP is at most 5 MiB and 40 megapixels, and its declared type must match its bytes. Alt text is optional, at most 1,000 characters. Send images as they are: when a post is sent, Postslop shrinks an image that exceeds a site's own limit to a JPEG that fits that site (transparent backgrounds become white) and sends every other image unchanged. The stored post keeps the original. The limits, in `server/app/Core/Platforms.php`:

  | Site | Largest image | Source |
  | --- | --- | --- |
  | X | 5 MB | [X API media best practices](https://docs.x.com/x-api/media/quickstart/best-practices) |
  | Bluesky | 2,000,000 bytes | [`app.bsky.embed.images` lexicon](https://github.com/bluesky-social/bsky/blob/main/lexicons/app/bsky/embed/images.json) (`maxSize`, formerly 1 MB) |
  | dev-null.sh | 10 MiB, 6,000 px on either side | the site's own web composer (10,485,760 bytes); Postslop's dev-null.sh publisher refuses larger sides |
  | LinkedIn | 5 MB, under 36,152,320 pixels | [Share photos on LinkedIn](https://www.linkedin.com/help/linkedin/answer/a527229), [Images API](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/images-api) |
  | Threads | 8 MB | [Threads API media specifications](https://developers.facebook.com/docs/threads/overview) |
- `video`: one MP4 or MOV video instead of images, as `{"data": "BASE64_VIDEO_BYTES", "mimeType": "video/mp4", "alt": "…"}`, at most 20 MiB; its declared type must match its bytes. X (up to 2:20), Bluesky (up to 3:00), Threads (up to 5:00), and LinkedIn (0:03 to 10:00) take videos; any other destination, or a video too long or short for one of them, is refused with 422. Posts return it as `video: {id, mimeType, width, height, alt}`, or `null`, and its bytes come from `GET /api/v1/media/{id}`.
- `mode`: `now` publishes, `draft` saves, `schedule` saves for `scheduledAt` (an ISO 8601 time in the future). Defaults to `schedule` when `scheduledAt` is given, otherwise `now`.

Returns the post. A publication that partly or wholly failed is still a 200: read its results.

## Read posts

- `GET /api/v1/posts?status=failed,unknown&limit=20&before=…` lists posts newest first: `{"posts": [...], "next": "…"}`. Pass `next` as `before` for the following page; it is `null` on the last. `account=x:example` keeps posts to that account, and `group=NAME` posts to any account of that group; together, either. A post naming only a site matches no account until that site gains a second account and the post is made to name the first.
- `GET /api/v1/posts?from=…&to=…` lists the posts on a calendar between two times, soonest first: `{"posts": [...]}`. A post sits at its published time, else its scheduled time, else when it was last tried; drafts are left out. At most 62 days at a time.
- `GET /api/v1/posts/{id}` returns one post.
- `GET /api/v1/media/{id}` returns an attached image's bytes.

## Change a post

These work on drafts and scheduled posts only; a sent post's history cannot change (409).

- `PUT /api/v1/posts/{id}` replaces the content, in the same shape as creating it. `mode` decides what happens next.
- `POST /api/v1/posts/{id}/schedule` with `{"scheduledAt": "…"}` schedules or moves it, and with `null` returns it to the drafts.
- `POST /api/v1/posts/{id}/publish` hands it to the sites' queues and returns it as `publishing`. On a post already on its way or sent, it returns the post unchanged.
- `DELETE /api/v1/posts/{id}` deletes it (204).

## Retry — `POST /api/v1/posts/{id}/retry`

Sends again to the destinations that `failed`, with the stored text and images, under the same post. Like publishing, it answers at once with the post `publishing` and those results `queued`; poll for the outcome. Unknown destinations are left alone. 422 when nothing failed or the post is still publishing.

## Errors

`{"error": {"code": "…", "message": "…"}}`

| Status | Code | Meaning |
| --- | --- | --- |
| 401 | | Missing or invalid access token, when one is set |
| 404 | `not_found` | Unknown post, image or route |
| 409 | `conflict` | The request ID belongs to other content, or the post was already sent (also when it was sent while you edited it) |
| 413 | | Body larger than the server's 7 MiB limit |
| 415 | | A `POST` or `PUT` without JSON |
| 422 | `invalid` | Invalid input; the message says what to fix |

Account checks and reads never create posts. Request bodies, image bytes, cookies and tokens are never logged.
