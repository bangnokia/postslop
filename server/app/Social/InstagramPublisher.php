<?php

declare(strict_types=1);

namespace App\Social;

use Crab\Contracts\HttpClient\Client;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * Instagram's web protocol, using only the imported instagram.com cookies and the headers instagram.com's own pages
 * send. It checks which account the session signs in as; Reels publishing is not built yet, so the core refuses
 * posts to Instagram before they reach here. See docs/instagram.md for the protocol sources.
 */
// Each answer Instagram can give to the account check is a guard with its own message.
// @mago-expect lint:cyclomatic-complexity,halstead
final readonly class InstagramPublisher implements Publisher
{
    private const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
    // The web client's app ID, from instagram.com's page.
    private const string APP_ID = '936619743392459';

    public function __construct(
        private Client $http,
        private SessionStore $sessions,
        private string $account,
    ) {}

    public function status(): array
    {
        $status = ['id' => 'instagram', 'label' => 'Instagram', 'available' => false];
        try {
            return [...$status, 'available' => true, 'handle' => $this->signedIn()];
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
        return [
            'platform' => 'instagram',
            'status' => 'failed',
            'error' => 'Postslop cannot publish to Instagram yet. Nothing was posted.',
        ];
    }

    /**
     * The handle the saved session signs in as, once Instagram confirms it is the intended account.
     */
    private function signedIn(): string
    {
        $state = $this->sessions->read($this->account);
        $cookies = $this->cookies($state);
        foreach (['sessionid', 'csrftoken', 'ds_user_id'] as $required) {
            if (($cookies[$required] ?? '') === '') {
                throw new RemoteSessionFailure('Import your signed-in instagram.com browser session to connect.');
            }
        }
        $expected = ltrim($this->sessions->expectedHandle($this->account) ?? '', '@');
        if (preg_match('/^[A-Za-z0-9._]{1,30}$/D', $expected) !== 1 || !ctype_digit($cookies['ds_user_id'])) {
            throw new RemoteSessionFailure('Import the intended Instagram account and its handle again.');
        }
        $url = $this->baseUrl();
        $agent = $state['userAgent'] ?? '';
        $response = $this->http->timeout(20)->get($url
        . '/api/v1/users/'
        . $cookies['ds_user_id']
        . '/info/', headers: [
            'Accept' => '*/*',
            'User-Agent' => is_string($agent) && preg_match('/^[\x20-\x7E]{1,300}$/D', $agent) === 1
                ? $agent
                : self::USER_AGENT,
            'Cookie' => implode('; ', array_map(
                static fn(string $name, string $value): string => $name . '=' . $value,
                array_keys($cookies),
                $cookies,
            )),
            'X-CSRFToken' => $cookies['csrftoken'],
            'X-IG-App-ID' => self::APP_ID,
            'X-ASBD-ID' => '359341',
            'X-IG-WWW-Claim' => '0',
            'X-Requested-With' => 'XMLHttpRequest',
            'Sec-Fetch-Site' => 'same-origin',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Dest' => 'empty',
            'Referer' => $url . '/',
        ]);
        $code = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);
        $body = is_array($body) ? $body : [];
        $message = is_string($body['message'] ?? null) ? $body['message'] : '';
        if ($message === 'checkpoint_required' || $message === 'challenge_required') {
            throw new RemoteSessionFailure(
                'Instagram asks for an account check. Open instagram.com in your browser, complete it, and import again.',
                'Instagram answered HTTP ' . $code . ' with ' . $message . '.',
            );
        }
        if ($code === 429) {
            throw new RemoteSessionFailure(
                'Instagram is limiting requests from this session. Try checking again later.',
                'Instagram answered HTTP 429.',
            );
        }
        if (
            in_array($code, [401, 403], true)
            || $message === 'login_required'
            || ($body['require_login'] ?? false) === true
        ) {
            throw new RemoteSessionFailure(
                'The saved Instagram session is signed out or expired. Import your signed-in session again.',
                'Instagram answered HTTP ' . $code . ($message === '' ? '.' : ' with ' . $message . '.'),
            );
        }
        $user = $body['user'] ?? null;
        if ($code !== 200 || !is_array($user) || !is_string($user['username'] ?? null)) {
            throw new RemoteSessionFailure(
                'Instagram did not say which account is signed in. Try checking again later.',
                'Instagram answered HTTP ' . $code . ' without the account.',
            );
        }
        if ((string) ($user['pk'] ?? $user['pk_id'] ?? '') !== $cookies['ds_user_id']) {
            throw new RemoteSessionFailure(
                'Instagram answered for another account than the saved session. Import it again.',
                'The account ID in the answer differs from the session cookie.',
            );
        }
        if (strcasecmp($user['username'], $expected) !== 0) {
            throw new RemoteSessionFailure(
                'The saved Instagram session does not match the intended account. Import the correct account again.',
                'Signed in as @' . $user['username'] . ', expected @' . $expected . '.',
            );
        }
        return $user['username'];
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
        $url = rtrim((string) config('postslop.instagram_url', 'https://www.instagram.com'), '/');
        if (
            $url !== 'https://www.instagram.com'
            && preg_match('~^http://(?:127\.0\.0\.1|localhost|\[::1\])(?::[0-9]+)?(?:/[a-z0-9_-]+)*$~iD', $url) !== 1
        ) {
            throw new RemoteSessionFailure('The Instagram server URL is invalid.');
        }
        return $url;
    }
}
