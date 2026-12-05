<?php

declare(strict_types=1);

namespace App\Social;

use Crab\Contracts\HttpClient\Client;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * YouTube's website, using only the imported youtube.com cookies. It checks which channel the session signs in as;
 * uploading a Short is not built yet, so a post to YouTube fails before anything is sent. See docs/youtube.md.
 */
// Each answer the channel check can get is a guard with its own message.
// @mago-expect lint:cyclomatic-complexity,halstead
final readonly class YouTubePublisher implements Publisher
{
    private const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    public function __construct(
        private Client $http,
        private SessionStore $sessions,
        private string $account,
    ) {}

    public function status(): array
    {
        $status = ['id' => 'youtube', 'label' => 'YouTube', 'available' => false];
        try {
            return [...$status, 'available' => true, 'handle' => $this->connect()];
        } catch (RemoteSessionFailure $error) {
            return [...$status, 'reason' => $error->getMessage(), 'detail' => $error->detail];
        } catch (ClientExceptionInterface) {
            return [...$status, 'reason' => 'YouTube could not be reached. Try checking the connection again.'];
        } catch (\RuntimeException) {
            return [...$status, 'reason' => 'Import your signed-in YouTube browser session again.'];
        }
    }

    public function publish(string $requestId, string $text, array $images, ?VideoAttachment $video = null): array
    {
        return [
            'platform' => 'youtube',
            'status' => 'failed',
            'error' => 'Postslop cannot upload to YouTube yet. Nothing was posted.',
        ];
    }

    /**
     * The handle of the channel the saved session signs in as, once YouTube's own pages show it is the intended one:
     * youtube.com/upload sends a signed-in browser to its channel in YouTube Studio, and the handle's page names its
     * channel.
     */
    private function connect(): string
    {
        $state = $this->sessions->read($this->account);
        $cookies = $this->cookies($state);
        foreach (['SID', 'SAPISID', 'LOGIN_INFO'] as $required) {
            if (($cookies[$required] ?? '') === '') {
                throw new RemoteSessionFailure('Import your signed-in youtube.com browser session to connect.');
            }
        }
        // YouTube handles are case-insensitive.
        $handle = strtolower(ltrim($this->sessions->expectedHandle($this->account) ?? '', '@'));
        if (preg_match('/^[a-z0-9._-]{3,30}$/D', $handle) !== 1) {
            throw new RemoteSessionFailure('Import the intended YouTube channel and its handle again.');
        }
        $url = $this->baseUrl();
        $agent = $state['userAgent'] ?? '';
        $headers = [
            'Accept' => 'text/html,application/xhtml+xml',
            'Accept-Language' => 'en-US,en;q=0.9',
            'User-Agent' => is_string($agent) && preg_match('/^[\x20-\x7E]{1,300}$/D', $agent) === 1
                ? $agent
                : self::USER_AGENT,
            'Cookie' => implode('; ', array_map(
                static fn(string $name, string $value): string => $name . '=' . $value,
                array_keys($cookies),
                $cookies,
            )),
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Dest' => 'document',
        ];
        // Redirects are not followed: the cookies never travel to another address.
        $client = $this->http->timeout(30)->retry(0);
        $upload = $client->get($url . '/upload', headers: $headers);
        $location = $upload->getHeaderLine('Location');
        if ($upload->getStatusCode() === 429) {
            throw new RemoteSessionFailure(
                'YouTube is limiting requests from this session. Try checking again later.',
                'YouTube answered HTTP 429.',
            );
        }
        if (
            preg_match('~^https://studio\.youtube\.com/channel/(UC[A-Za-z0-9_-]{22})(?:/|$)~', $location, $signedIn)
            !== 1
        ) {
            $host = parse_url($location, PHP_URL_HOST);
            throw new RemoteSessionFailure(
                'The saved YouTube session is signed out or expired. Import your signed-in session again.',
                'youtube.com/upload answered HTTP '
                . $upload->getStatusCode()
                . (is_string($host) ? ' and redirected to ' . $host . '.' : ' without sending it to YouTube Studio.'),
            );
        }
        $page = $client->get($url . '/@' . rawurlencode($handle), headers: $headers);
        if ($page->getStatusCode() === 404) {
            throw new RemoteSessionFailure(
                'There is no YouTube channel @' . $handle . '. Import it again with its handle.',
                'Its channel page answered HTTP 404.',
            );
        }
        $html = (string) $page->getBody();
        if (
            $page->getStatusCode() !== 200
            || preg_match(
                '~<link rel="canonical" href="https://www\.youtube\.com/channel/(UC[A-Za-z0-9_-]{22})"~',
                $html,
                $channel,
            ) !== 1
        ) {
            throw new RemoteSessionFailure(
                'YouTube did not say which channel @' . $handle . ' is. Try checking again later.',
                'The channel page answered HTTP ' . $page->getStatusCode() . ' without its channel ID.',
            );
        }
        if ($channel[1] !== $signedIn[1]) {
            throw new RemoteSessionFailure(
                'The saved YouTube session is signed in to another channel than @'
                . $handle
                . '. Switch to it in your browser and import again.',
                'YouTube Studio opened a different channel than @' . $handle . '\'s.',
            );
        }
        return $handle;
    }

    /** @return array<string, string> The session's youtube.com cookies, by name. */
    private function cookies(array $state): array
    {
        $cookies = [];
        foreach ($state['cookies'] ?? [] as $cookie) {
            if (
                !in_array(
                    $cookie['domain'] ?? '',
                    ['youtube.com', '.youtube.com', 'www.youtube.com', '.www.youtube.com'],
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
                    'The YouTube session contains conflicting cookies. Import a profile with one signed-in account.',
                );
            }
            $cookies[$cookie['name']] = $cookie['value'];
        }
        return $cookies;
    }

    /** YouTube's own address, or a loopback one for tests: the session is never sent elsewhere. */
    private function baseUrl(): string
    {
        $url = rtrim((string) config('postslop.youtube_url', 'https://www.youtube.com'), '/');
        if (
            $url !== 'https://www.youtube.com'
            && preg_match('~^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]+)?(?:/[a-z0-9_-]+)*$~iD', $url) !== 1
        ) {
            throw new RemoteSessionFailure('The YouTube server URL is invalid.');
        }
        return $url;
    }
}
