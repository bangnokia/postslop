<?php

declare(strict_types=1);

namespace App\Social;

use App\Core\Platforms;
use Crab\Contracts\HttpClient\Client;
use Crab\Contracts\HttpClient\Response;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * Instagram's website, using only the imported instagram.com cookies. It checks which account the session signs in
 * as, and posts one video as a Reel the way instagram.com's own composer does: the video goes to rupload_igvideo, then
 * configure_to_clips is sent once as the page's "comet" form, repeated only while Instagram says it is still
 * processing the video. See docs/instagram.md for the protocol sources.
 */
// Account checks, the upload and the uncertain-write boundary stay visible together.
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods,halstead
final readonly class InstagramPublisher implements Publisher
{
    private const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
    // The web client's app ID and ASBD ID, from instagram.com's page.
    private const string APP_ID = '936619743392459';
    private const string ASBD_ID = '359341';
    // Seconds to wait before asking again while Instagram processes the video; together under the queue's 300 seconds.
    private const array PROCESSING_WAITS = [3, 6, 12, 24, 40, 60];

    /**
     * @param list<int> $processingWaits Seconds between configure requests while the video is processing.
     */
    public function __construct(
        private Client $http,
        private SessionStore $sessions,
        private string $account,
        private array $processingWaits = self::PROCESSING_WAITS,
    ) {}

    public function status(): array
    {
        $status = ['id' => 'instagram', 'label' => 'Instagram', 'available' => false];
        try {
            return [...$status, 'available' => true, 'handle' => $this->connect()['handle']];
        } catch (RemoteSessionFailure $error) {
            return [...$status, 'reason' => $error->getMessage(), 'detail' => $error->detail];
        } catch (ClientExceptionInterface) {
            return [...$status, 'reason' => 'Instagram could not be reached. Try checking the connection again.'];
        } catch (\RuntimeException) {
            return [...$status, 'reason' => 'Import your signed-in Instagram browser session again.'];
        }
    }

    public function publish(string $requestId, string $text, array $images, ?VideoAttachment $video = null): array
    {
        if ($video === null || $images !== []) {
            return $this->result(
                'failed',
                'Instagram takes one video from Postslop, posted as a Reel. Nothing was posted.',
            );
        }
        if (
            $video->milliseconds > (Platforms::VIDEO_SECONDS['instagram'] * 1000)
            || strlen($video->bytes) > Platforms::VIDEO_BYTES['instagram']
        ) {
            return $this->result('failed', 'Use a video up to three minutes and 100 MiB. Nothing was posted.');
        }
        if (preg_match_all('/\X/u', $text) > Platforms::TEXT_LIMITS['instagram']) {
            return $this->result('failed', 'Instagram captions are at most 2,200 characters. Nothing was posted.');
        }
        // Everything before configure_to_clips is sent can fail safely: no Reel exists yet.
        try {
            $session = $this->connect();
            $form = $this->form($session['home']);
            $uploadId = (string) (int) (microtime(true) * 1000);
            $this->upload($session, $uploadId, $video);
        } catch (RemoteSessionFailure $error) {
            return $this->result('failed', $error->getMessage() . ' Nothing was posted.');
        } catch (ClientExceptionInterface) {
            return $this->result('failed', 'Instagram could not be reached before posting. Nothing was posted.');
        } catch (\RuntimeException) {
            return $this->result(
                'failed',
                'Import your signed-in Instagram browser session again. Nothing was posted.',
            );
        }
        return $this->configure($session, $form, $uploadId, $text);
    }

    /**
     * The saved session, once Instagram's own pages show it signed in as the intended account: its cookies, the
     * headers instagram.com's requests carry, and the signed-in home page.
     *
     * @return array{handle: string, url: string, client: Client, home: string, userId: string, headers: array<string, string>}
     */
    private function connect(): array
    {
        $state = $this->sessions->read($this->account);
        $cookies = $this->cookies($state);
        foreach (['sessionid', 'csrftoken', 'ds_user_id'] as $required) {
            if (($cookies[$required] ?? '') === '') {
                throw new RemoteSessionFailure('Import your signed-in instagram.com browser session to connect.');
            }
        }
        // Instagram handles are lowercase; a handle given in another case names the same account.
        $expected = strtolower(ltrim($this->sessions->expectedHandle($this->account) ?? '', '@'));
        if (preg_match('/^[A-Za-z0-9._]{1,30}$/D', $expected) !== 1 || !ctype_digit($cookies['ds_user_id'])) {
            throw new RemoteSessionFailure('Import the intended Instagram account and its handle again.');
        }
        $url = $this->baseUrl();
        $agent = $state['userAgent'] ?? '';
        $headers = [
            'Accept-Language' => 'en-US,en;q=0.9',
            'User-Agent' => is_string($agent) && preg_match('/^[\x20-\x7E]{1,300}$/D', $agent) === 1
                ? $agent
                : self::USER_AGENT,
            'Cookie' => implode('; ', array_map(
                static fn(string $name, string $value): string => $name . '=' . $value,
                array_keys($cookies),
                $cookies,
            )),
        ];
        // Redirects are not followed and nothing is retried: a lost answer is never sent twice.
        $client = $this->http->timeout(120)->retry(0);
        $page = [
            ...$headers,
            'Accept' => 'text/html,application/xhtml+xml',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Dest' => 'document',
        ];
        // instagram.com's JSON endpoints refuse requests from a server; its pages, signed in, name the viewer.
        $home = $this->page($client, $url . '/', $page);
        if (!str_contains($home, '"id":"' . $cookies['ds_user_id'] . '"')) {
            throw new RemoteSessionFailure(
                'The saved Instagram session is signed out or expired. Import your signed-in session again.',
                'instagram.com did not show the session\'s account as signed in.',
            );
        }
        // A profile page names its account's ID; the intended handle's must be the session's.
        $profile = $this->page($client, $url . '/' . rawurlencode($expected) . '/', $page, $expected);
        preg_match_all('/"profile_id":"([0-9]+)"/', $profile, $ids);
        $ids = array_values(array_unique($ids[1]));
        if (count($ids) !== 1) {
            throw new RemoteSessionFailure(
                'Instagram did not say which account @' . $expected . ' is. Try checking again later.',
                'The profile page named ' . count($ids) . ' account IDs.',
            );
        }
        if ($ids[0] !== $cookies['ds_user_id']) {
            throw new RemoteSessionFailure(
                'The saved Instagram session is signed in as another account than @'
                . $expected
                . '. Switch to it in your browser and import again.',
                'The session\'s account ID differs from @' . $expected . '\'s.',
            );
        }
        return [
            'handle' => $expected,
            'url' => $url,
            'client' => $client,
            'home' => $home,
            'userId' => $cookies['ds_user_id'],
            // The headers instagram.com's own requests carry.
            'headers' => [
                ...$headers,
                'Accept' => '*/*',
                'X-CSRFToken' => $cookies['csrftoken'],
                'X-IG-App-ID' => self::APP_ID,
                'X-ASBD-ID' => self::ASBD_ID,
                'X-IG-WWW-Claim' => '0',
                'X-Requested-With' => 'XMLHttpRequest',
                'Origin' => 'https://www.instagram.com',
                'Referer' => 'https://www.instagram.com/',
                'Sec-Fetch-Mode' => 'cors',
                'Sec-Fetch-Dest' => 'empty',
            ],
        ];
    }

    /** A signed-in instagram.com page's HTML, or why there is none. */
    private function page(Client $client, string $address, array $headers, ?string $handle = null): string
    {
        $response = $client->get($address, headers: $headers);
        $code = $response->getStatusCode();
        $location = $response->getHeaderLine('Location');
        if (str_contains($location, '/challenge/') || str_contains($location, '/checkpoint/')) {
            throw new RemoteSessionFailure(
                'Instagram asks for an account check. Open instagram.com in your browser, complete it, and import again.',
                'instagram.com redirected to its account check.',
            );
        }
        if ($code === 429) {
            throw new RemoteSessionFailure(
                'Instagram is limiting requests from this session. Try checking again later.',
                'Instagram answered HTTP 429.',
            );
        }
        if ($code >= 300 && $code < 400) {
            throw new RemoteSessionFailure(
                'The saved Instagram session is signed out or expired. Import your signed-in session again.',
                'instagram.com redirected to ' . (parse_url($location, PHP_URL_PATH) ?? 'another page') . '.',
            );
        }
        if ($code === 404 && $handle !== null) {
            throw new RemoteSessionFailure(
                'There is no Instagram account @' . $handle . '. Import it again with its handle.',
                'Its profile page answered HTTP 404.',
            );
        }
        if ($code !== 200) {
            throw new RemoteSessionFailure(
                'Instagram could not be checked. Try checking again later.',
                'instagram.com answered HTTP ' . $code . '.',
            );
        }
        return (string) $response->getBody();
    }

    /**
     * The page parameters instagram.com's composer adds to its "comet" form, read from the signed-in home page. Every
     * one must be there: a form with a guessed or missing value is never sent.
     *
     * @return array{fields: array<string, string>, headers: array<string, string>}
     */
    private function form(string $home): array
    {
        $dtsg = self::define($home, 'DTSGInitialData')['token'] ?? null;
        $lsd = self::define($home, 'LSD')['token'] ?? null;
        $sprinkle = self::define($home, 'SprinkleConfig') ?? [];
        $user = self::define($home, 'CurrentUserInitialData') ?? [];
        $site = self::define($home, 'SiteData') ?? [];
        $rollout = self::define($home, 'InstagramWebPushInfo')['rollout_hash'] ?? null;
        $text = static fn(mixed $value): string => is_string($value) || is_int($value) ? (string) $value : '';
        $missing = array_keys(array_filter([
            'DTSGInitialData' => $text($dtsg) === '',
            'LSD' => $text($lsd) === '',
            'SprinkleConfig' => $text($sprinkle['param_name'] ?? null) === '',
            'CurrentUserInitialData' => !array_key_exists('USER_ID', $user),
            'SiteData' =>
                $text($site['client_revision'] ?? null) === ''
                    || $text($site['haste_session'] ?? null) === ''
                    || $text($site['hsi'] ?? null) === '',
            'InstagramWebPushInfo' => $text($rollout) === '',
        ]));
        if ($missing !== []) {
            throw new RemoteSessionFailure(
                'instagram.com did not offer its composer. Try again later.',
                'The home page lacked ' . implode(', ', $missing) . '.',
            );
        }
        // DTSGUtils: the sum of the token's characters, after the config's version unless it randomizes.
        $sum = array_sum(array_map(ord(...), str_split($text($dtsg))));
        $numeric = ($sprinkle['should_randomize'] ?? false) === true
            ? (string) $sum
            : (string) ($sprinkle['version'] ?? 2) . $sum;
        $session = implode(':', array_map(static fn(): string => str_pad(
            base_convert((string) random_int(0, 36 ** 6 - 1), 10, 36),
            6,
            '0',
            STR_PAD_LEFT,
        ), [1, 2, 3]));
        $fields = [
            '__d' => 'www',
            '__user' => $text($user['USER_ID']),
            '__a' => '1',
            '__req' => '1',
            '__hs' => $text($site['haste_session']),
            '__rev' => $text($site['client_revision']),
            '__s' => $session,
            '__hsi' => $text($site['hsi']),
            ...(
                ($site['wbloks_env'] ?? false) !== true
                && is_int($site['comet_env'] ?? null)
                && $site['comet_env'] !== 0
                    ? ['__comet_req' => (string) $site['comet_env']]
                    : []
            ),
            'fb_dtsg' => $text($dtsg),
            $text($sprinkle['param_name']) => $numeric,
            'lsd' => $text($lsd),
            ...(
                array_key_exists('__spin_r', $site)
                    ? [
                        '__spin_r' => $text($site['__spin_r']),
                        '__spin_b' => $text($site['__spin_b'] ?? ''),
                        '__spin_t' => $text($site['__spin_t'] ?? ''),
                    ]
                    : []
            ),
        ];
        return [
            'fields' => $fields,
            'headers' => [
                'X-FB-LSD' => $text($lsd),
                'X-IG-D' => 'www',
                'X-Instagram-AJAX' => $text($rollout),
                'X-Web-Session-ID' => $session,
            ],
        ];
    }

    /** Sends the video to Instagram's upload service; nothing is posted until configure. */
    private function upload(array $session, string $uploadId, VideoAttachment $video): void
    {
        $name = 'fb_uploader_' . $uploadId;
        $response = $session['client']->request(
            'POST',
            $this->uploadUrl() . '/rupload_igvideo/' . $name,
            headers: [
                ...$session['headers'],
                'Sec-Fetch-Site' => 'same-site',
                'Content-Type' => $video->mimeType,
                'X-Entity-Type' => $video->mimeType,
                'X-Entity-Name' => $name,
                'X-Entity-Length' => (string) strlen($video->bytes),
                'Offset' => '0',
                'X-Instagram-Rupload-Params' => self::encode([
                    'client-passthrough' => '1',
                    'is_clips_video' => '1',
                    'is_sidecar' => '0',
                    'is_unified_video' => '0',
                    'media_type' => 2,
                    'for_album' => false,
                    'video_format' => '',
                    'upload_id' => $uploadId,
                    'upload_media_duration_ms' => $video->milliseconds,
                    'upload_media_height' => $video->height,
                    'upload_media_width' => $video->width,
                    'video_transform' => null,
                    // Instagram picks the cover frame itself.
                    'extract_cover_frame' => '1',
                ]),
            ],
            body: $video->bytes,
        );
        $body = self::json($response);
        if ($response->getStatusCode() !== 200 || ($body['status'] ?? null) !== 'ok') {
            throw new RemoteSessionFailure(
                'Instagram did not accept the video upload.',
                'rupload_igvideo answered HTTP ' . $response->getStatusCode() . '.',
            );
        }
    }

    /**
     * Posts the uploaded video as a Reel. From here a lost or unclear answer may mean the Reel exists, so it is
     * unknown and never sent again; only "still processing" repeats the same request.
     */
    private function configure(array $session, array $form, string $uploadId, string $text): array
    {
        $fields = [
            'source_type' => 'library',
            'disable_comments' => '0',
            'like_and_view_counts_disabled' => '0',
            'igtv_share_preview_to_feed' => '1',
            'is_unified_video' => '1',
            'video_subtitles_enabled' => '0',
            'is_meta_only_post' => '0',
            'media_share_flow' => 'creation_flow',
            'share_to_threads' => 'false',
            'caption' => $text,
            'upload_id' => $uploadId,
            'clips_share_preview_to_feed' => '1',
            'archive_only' => 'false',
            'disable_oa_reuse' => 'false',
        ];
        $request = [
            ...$fields,
            'signed_body' => 'SIGNATURE.' . self::encode($fields),
            ...$form['fields'],
        ];
        foreach ([0, ...$this->processingWaits] as $wait) {
            if ($wait > 0) {
                usleep($wait * 1_000_000);
            }
            try {
                $response = $session['client']->post(
                    $session['url'] . '/api/v1/media/configure_to_clips/',
                    headers: [...$session['headers'], 'Sec-Fetch-Site' => 'same-origin', ...$form['headers']],
                    form: $request,
                );
            } catch (ClientExceptionInterface) {
                return $this->unknown();
            }
            $answer = self::comet($response);
            if ($answer === null) {
                return $this->unknown();
            }
            $payload = $answer['payload'] ?? null;
            $media = is_array($payload) && is_array($payload['media'] ?? null) ? $payload['media'] : null;
            if ($media !== null) {
                return $this->confirmed($media, $session, $text);
            }
            // Only an explicit "still processing" repeats the same request.
            if (is_array($payload) && ($payload['statusCode'] ?? null) === 202 && !array_key_exists('error', $answer)) {
                continue;
            }
            if (self::refused($answer)) {
                return $this->result(
                    'failed',
                    'Instagram refused the Reel. Check the account in the app before trying again.',
                );
            }
            return $this->unknown();
        }
        return $this->result(
            'unknown',
            'Instagram was still processing the video when Postslop stopped waiting. Check your profile before posting again; Postslop will not retry automatically.',
        );
    }

    /** A Reel counts as published only when Instagram returns it as this account's video, with its address. */
    private function confirmed(array $media, array $session, string $text): array
    {
        $owner = (string) ($media['user']['pk'] ?? $media['user']['id'] ?? $media['owner']['id'] ?? $session['userId']);
        $code = $media['code'] ?? null;
        $caption = $media['caption']['text'] ?? $text;
        if (
            $owner !== $session['userId']
            || !is_string($code)
            || preg_match('/^[A-Za-z0-9_-]{5,40}$/D', $code) !== 1
            || (int) ($media['media_type'] ?? 2) !== 2
            || $caption !== $text
        ) {
            return $this->unknown();
        }
        return [
            'platform' => 'instagram',
            'url' => 'https://www.instagram.com/reel/' . $code . '/',
            'status' => 'published',
        ];
    }

    /**
     * A comet answer: `for (;;);` and an envelope with a payload or an error. Null when it is anything else, an empty
     * body included: then the Reel may or may not exist.
     */
    private static function comet(Response $response): ?array
    {
        if ($response->getStatusCode() !== 200) {
            return null;
        }
        $raw = trim((string) $response->getBody());
        // Media IDs exceed PHP's integers: decode them as strings.
        $answer = json_decode(preg_replace('/^for ?\(;;\);/', '', $raw) ?? '', true, flags: JSON_BIGINT_AS_STRING);
        return is_array($answer) && (array_key_exists('payload', $answer) || array_key_exists('error', $answer))
            ? $answer
            : null;
    }

    /** Whether Instagram explicitly said it did not take the Reel. */
    private static function refused(array $answer): bool
    {
        $payload = is_array($answer['payload'] ?? null) ? $answer['payload'] : [];
        return (
            ($payload['status'] ?? null) === 'fail'
            || is_int($payload['statusCode'] ?? null)
            && $payload['statusCode'] >= 400
            && $payload['statusCode'] < 500
            || ($payload['spam'] ?? false) === true
            || ($payload['require_login'] ?? $answer['require_login'] ?? false) === true
        );
    }

    /**
     * Reads the object of a `["Name",[],{...},123]` definition in the page by balanced braces. Nothing in the page
     * is run.
     */
    private static function define(string $html, string $name): ?array
    {
        $marker = '["' . $name . '",[],';
        $from = 0;
        while (($at = strpos($html, $marker, $from)) !== false) {
            $start = $at + strlen($marker);
            $from = $start;
            if (($html[$start] ?? '') !== '{') {
                continue;
            }
            $depth = 0;
            $quoted = false;
            $limit = min(strlen($html), $start + 200_000);
            for ($i = $start; $i < $limit; $i++) {
                $char = $html[$i];
                if ($quoted) {
                    // An escaped character is skipped; a quote ends the string.
                    $i += $char === '\\' ? 1 : 0;
                    $quoted = $char === '\\' || $char !== '"';
                    continue;
                }
                $quoted = $char === '"';
                $depth += match ($char) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };
                if ($char !== '}' || $depth !== 0) {
                    continue;
                }
                $value = json_decode(substr($html, $start, $i - $start + 1), true);
                return is_array($value) ? $value : null;
            }
        }
        return null;
    }

    /** @return array<string, string> The session's instagram.com cookies, by name. */
    private function cookies(array $state): array
    {
        $cookies = [];
        foreach ($state['cookies'] ?? [] as $cookie) {
            if (
                !in_array(
                    $cookie['domain'] ?? '',
                    ['instagram.com', '.instagram.com', 'www.instagram.com', '.www.instagram.com'],
                    true,
                )
                || ($cookie['path'] ?? '/') !== '/'
                || !is_string($cookie['name'] ?? null)
                || preg_match('/^[A-Za-z0-9_-]+$/D', $cookie['name']) !== 1
                || !is_string($cookie['value'] ?? null)
                || preg_match('/^[\x21-\x3A\x3C-\x7E]*$/D', $cookie['value']) !== 1
                || ($cookie['expires'] ?? 0) !== -1
                && (!is_numeric($cookie['expires'] ?? null) || $cookie['expires'] <= time())
            ) {
                continue;
            }
            if (array_key_exists($cookie['name'], $cookies) && $cookies[$cookie['name']] !== $cookie['value']) {
                throw new RemoteSessionFailure(
                    'The Instagram session contains conflicting cookies. Import a profile with one signed-in account.',
                );
            }
            $cookies[$cookie['name']] = $cookie['value'];
        }
        return $cookies;
    }

    private function baseUrl(): string
    {
        return self::checkedUrl(
            (string) config('postslop.instagram_url', 'https://www.instagram.com'),
            'https://www.instagram.com',
        );
    }

    private function uploadUrl(): string
    {
        return self::checkedUrl(
            (string) config('postslop.instagram_upload_url', 'https://i.instagram.com'),
            'https://i.instagram.com',
        );
    }

    /** Instagram's own address, or a loopback one for tests: the session is never sent elsewhere. */
    private static function checkedUrl(string $url, string $production): string
    {
        $url = rtrim($url, '/');
        if (
            $url !== $production
            && preg_match('~^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]+)?(?:/[a-z0-9_-]+)*$~iD', $url) !== 1
        ) {
            throw new RemoteSessionFailure('The Instagram server URL is invalid.');
        }
        return $url;
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function json(Response $response): array
    {
        $body = json_decode((string) $response->getBody(), true);
        return is_array($body) ? $body : [];
    }

    private function unknown(): array
    {
        return $this->result(
            'unknown',
            'Instagram did not confirm the Reel. Check your profile before posting again; Postslop will not retry automatically.',
        );
    }

    private function result(string $status, string $error): array
    {
        return ['platform' => 'instagram', 'status' => $status, 'error' => $error];
    }
}
