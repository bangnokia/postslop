# YouTube

Postslop uploads **one video per post** to a YouTube channel, publicly. A vertical or square video up to three minutes becomes a Short by itself. The post's first line is the video's title (required, up to 100 characters) and the rest its description (up to 5,000); YouTube allows no `<` or `>` in either. Videos over the API's 20 MiB reach YouTube from the command line, by path, up to 100 MiB. YouTube is never a default destination: name it, or put it in a group. YouTube is experimental.

## Setup

Use a **Firefox profile only for Postslop**, because Google ends a session it sees used from two browsers at once: on 2026-12-05 a session that stayed in use in the Mac's Firefox was signed out on the server within half an hour.

1. In Firefox, open `about:profiles`, choose **Create a New Profile** (for example "Postslop YouTube"), and launch it.
2. In that profile, sign in at <https://www.youtube.com/> and switch to the channel you will post to.
3. Import it, with `--to` from the computer with the browser. The profile's folder is shown in `about:profiles` as its Root Directory:

```sh
postslop setup youtube --browser=firefox --profile="/path/to/the/profile" --youtube=CHANNEL_HANDLE --to=https://YOUR_SERVER
postslop accounts check youtube
```

4. **Quit that Firefox profile and do not open it again.** Do not sign out in it either: signing out ends the session the server now uses. Use your usual browser for YouTube.

The handle is the channel's `@handle`, without the `@`.

Chrome's YouTube session does not work on a server: Chrome binds Google's session cookies to its device, so on 2026-12-05 a copy used from the server was first asked "Verify it's you" before publishing, then signed out. A Firefox session worked, with no verification.

## How it works

YouTube runs in Postslop's own headless Firefox, like X, in a private profile per channel, `server/storage/browser/youtube/HANDLE/`. The worker is `server/browser-worker/youtube-worker.mjs`.

- **The session.** The imported cookies are loaded into the profile once, when a session is imported. Google renews its short-lived sign-in cookies (`__Secure-1PSIDTS`, `SIDCC`) through `accounts.youtube.com/RotateCookies` about 20 seconds after a YouTube page loads, so every check and upload waits on the channel page for that renewal, and the profile keeps the new cookies; without it they stayed as imported and Google signed the session out within hours (2026-12-12); sending the older imported ones again could look like a stolen session to Google, so nothing else ever uses them.
- **The check.** YouTube Studio must say it is signed in (`ytcfg` `LOGGED_IN`) and name the channel it opens (`CHANNEL_ID`); the channel page `https://www.youtube.com/@HANDLE` must name the same channel in its canonical link.
- **The upload.** In YouTube Studio's own upload dialog, as a person would: the video, the title and description, "No, it's not made for kids", then Next to the visibility step, Public, and Save once Studio has given the video its link and enabled the button. Studio's own page handles its tokens and bot checks; it needs a session token that only a real browser gets ([7x11x13/youtube-up](https://github.com/7x11x13/youtube-up/blob/HEAD/youtube_up/uploader.py) shows the same).
- **The outcome.** The video counts as published once Studio shows its "Video published" or "Video processing" dialog naming the title; its URL is `https://www.youtube.com/shorts/ID` (or `watch?v=ID`). Before Save, any failure leaves at most a private draft in Studio and the post fails with nothing published. After Save, an unclear or lost answer is `unknown`, and a journal in the profile means the same request is never submitted twice. If Google asks "Verify it's you", the post fails; Postslop never signs in or types anything.

YouTube Studio is not an API: Google can change its page or ask to verify the browser at any time, so treat YouTube as fragile. `php tests/youtube.php` checks Postslop's side against a stand-in worker; the worker itself was verified against YouTube Studio with private uploads on 2026-12-06.
