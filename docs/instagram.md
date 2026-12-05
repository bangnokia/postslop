# Instagram

Instagram is an experimental account in Postslop: it imports and checks your signed-in instagram.com session, but **cannot publish yet**. Reels are next. Until then the composers leave Instagram out, and the core refuses posts to it before anything is saved or sent. Automated checks use a local fake site.

## Setup

Sign in at <https://www.instagram.com/> in Chrome (macOS) or Firefox, check which account is signed in, then import it, from another computer with `--to`:

```sh
postslop setup instagram --instagram=YOUR_HANDLE
postslop setup instagram --instagram=YOUR_HANDLE --to=https://YOUR_SERVER   # from the computer with the browser
postslop accounts check instagram
```

The importer needs the `sessionid`, `csrftoken` and `ds_user_id` cookies of one signed-in account. To add a second Instagram account, sign in to it in a separate browser profile and pass `--profile`; signing out usually ends the session already saved.

## How the account is checked

Postslop sends only the session's instagram.com cookies with the headers instagram.com's own pages send (`X-IG-App-ID: 936619743392459`, `X-ASBD-ID`, `X-CSRFToken` from the `csrftoken` cookie, `X-IG-WWW-Claim`), and asks `GET https://www.instagram.com/api/v1/users/{ds_user_id}/info/` which account it is. The account counts as available only when the answer's ID is the session's `ds_user_id` and its username is the handle you gave. An expired session, an account check (checkpoint) and rate limiting each get their own reason.

Instagram's web API is undocumented and Instagram watches for automation, so treat it, like LinkedIn, as fragile. The endpoints and headers come from the public capture of instagram.com's web client in [proyecto26/instagram-ai-plugin's endpoint notes](https://github.com/proyecto26/instagram-ai-plugin/blob/main/skills/instagram/references/endpoints.md) (read on 2026-11-03 and 2026-11-12); they are a protocol reference, not a runtime dependency.

Run `php tests/instagram.php` from `server/`. `POSTSLOP_INSTAGRAM_URL` can target a loopback fake site for testing; production requests go only to `https://www.instagram.com`.
