# Instagram

Instagram is an experimental destination: Postslop posts **one video as a Reel**, with the post's text as its caption (up to 2,200 characters). A post to Instagram needs a video, up to three minutes and 100 MiB, and no images. Videos over the API's 20 MiB reach Instagram from the command line, by path (`postslop post "Caption" --to=instagram:HANDLE --video=clip.mp4`). Instagram is never a default destination: name it, or put it in a group. Automated checks use a local fake site.

## Setup

Sign in at <https://www.instagram.com/> in Chrome (macOS) or Firefox, check which account is signed in, then import it, from another computer with `--to`:

```sh
postslop setup instagram --instagram=YOUR_HANDLE
postslop setup instagram --instagram=YOUR_HANDLE --to=https://YOUR_SERVER   # from the computer with the browser
postslop accounts check instagram
```

The importer needs the `sessionid`, `csrftoken` and `ds_user_id` cookies of one signed-in account. To add a second Instagram account, sign in to it in a separate browser profile and pass `--profile`; signing out usually ends the session already saved.

## How the account is checked

Postslop sends only the session's instagram.com cookies, as a browser loading the pages would. instagram.com's JSON endpoints refuse requests from a server (HTTP 429, 403 or a redirect, tried on 2026-12-05), so the check reads two pages instead: the home page must name the session's `ds_user_id` as the signed-in viewer, and the profile page `https://www.instagram.com/HANDLE/` must name that same ID as its `profile_id`. A session signed in as another account than the handle you gave is refused, as are an expired session (a redirect to the login page), an account check (a redirect to `/challenge/`), rate limiting and an unknown handle, each with its own reason.

## How a Reel is posted

As instagram.com's own composer does, from the signed-in pages' tokens and nothing else:

1. The home page and profile page check the account, as above, and the home page's definitions give the composer's form parameters (`DTSGInitialData`, `LSD`, `SprinkleConfig`, `CurrentUserInitialData`, `SiteData`, `InstagramWebPushInfo`). If any is missing, nothing is sent.
2. The video goes to `https://i.instagram.com/rupload_igvideo/fb_uploader_<upload_id>` with `is_clips_video` and `extract_cover_frame`, so Instagram picks the cover. A refused upload fails the post with nothing posted.
3. `https://www.instagram.com/api/v1/media/configure_to_clips/` is sent once as the "comet" form: the caption and Reel fields, `signed_body`, and the page parameters (`fb_dtsg`, `lsd`, `jazoest`, ...), with `X-FB-LSD`, `X-IG-D` and `X-Instagram-AJAX`. While Instagram answers `statusCode 202` (still processing), the same request repeats after 3, 6, 12, 24, 40 and 60 seconds.
4. The Reel counts as published only when the answer returns it as this account's video, with its caption and code; its URL is `https://www.instagram.com/reel/CODE/`. An explicit refusal fails; an empty, unclear or lost answer, or processing that outlasts the waits, is `unknown` and never sent again.

Instagram's website and web API are undocumented and Instagram watches for automation, so treat it, like LinkedIn, as fragile. The upload and publishing endpoints Reels will need come from the public capture of instagram.com's web client in [proyecto26/instagram-ai-plugin's endpoint notes](https://github.com/proyecto26/instagram-ai-plugin/blob/main/skills/instagram/references/endpoints.md) (read on 2026-11-03 and 2026-11-12); they are a protocol reference, not a runtime dependency.

Run `php tests/instagram.php` from `server/`. `POSTSLOP_INSTAGRAM_URL` can target a loopback fake site for testing; production requests go only to `https://www.instagram.com`.
