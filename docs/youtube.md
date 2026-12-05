# YouTube

YouTube is an experimental account in Postslop: it imports and checks your signed-in youtube.com session, but **cannot upload yet**. Shorts are next. A post to YouTube needs one video, as on Instagram; until uploading is built, it fails with nothing sent. YouTube is never a default destination, so it is used only when named. Automated checks use a local fake site.

A Short is an ordinary YouTube upload: YouTube files a vertical or square video up to three minutes under Shorts by itself. The post's first line will be the video's title (up to 100 characters) and the rest its description.

## Setup

Sign in at <https://www.youtube.com/> in Chrome (macOS) or Firefox, switch to the channel you will post to, then import it, with `--to` from the computer with the browser:

```sh
postslop setup youtube --youtube=CHANNEL_HANDLE --to=https://YOUR_SERVER
postslop accounts check youtube
```

The handle is the channel's `@handle`, without the `@`. The importer needs the `SID`, `SAPISID` and `LOGIN_INFO` youtube.com cookies of one signed-in account.

## How the channel is checked

Postslop sends only the session's youtube.com cookies, as a browser loading the pages would, and follows no redirect. A signed-in browser opening `https://www.youtube.com/upload` is sent to its channel in YouTube Studio, `https://studio.youtube.com/channel/UC…`; the channel page `https://www.youtube.com/@HANDLE` names its own `UC…` ID in its canonical link. The two must match. A signed-out session (sent to accounts.google.com), rate limiting, another channel and an unknown handle each get their own reason.

## Why uploads need the background browser

YouTube Studio's own upload is two requests: the video to `upload.youtube.com/upload/studio`, then `studio.youtube.com/youtubei/v1/upload/createvideo`. The second needs a session token that YouTube hands only to a real browser, behind its bot protection (the `ars/grst` request); see [7x11x13/youtube-up](https://github.com/7x11x13/youtube-up/blob/HEAD/youtube_up/uploader.py), which loads YouTube in a headless browser for it. So Postslop will upload through its own headless browser, as it posts to X. YouTube's web API is undocumented and Google watches sessions closely, so treat YouTube, like LinkedIn and Instagram, as fragile.

Run `php tests/youtube.php` from `server/`. `POSTSLOP_YOUTUBE_URL` can target a loopback fake site for testing; production requests go only to `https://www.youtube.com`.
