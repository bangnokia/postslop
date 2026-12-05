<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

use App\Core\Failure;
use App\Core\PostRequest;
use App\Social\SessionStore;
use App\Social\YouTubePublisher;
use Crab\Contracts\HttpClient\Client;
use Crab\Testing\Api;

// An assertion evaluates a boolean condition rather than selecting a behavior.
// @mago-expect lint:no-boolean-flag-parameter
function youtube_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir() . '/postslop-youtube-' . bin2hex(random_bytes(6));
$fake = proc_open(['node', __DIR__ . '/fakes/server.mjs', '--port=0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
youtube_check(is_resource($fake), 'Could not start fake sites');
stream_set_timeout($pipes[1], 10);
$line = fgets($pipes[1]);
try {
    youtube_check(
        is_string($line) && preg_match('~http://127\.0\.0\.1:([0-9]+)~', $line, $port) === 1,
        'Fake sites did not start',
    );
    $url = 'http://127.0.0.1:' . $port[1] . '/youtube';
    putenv('POSTSLOP_YOUTUBE_URL=' . $url);
    putenv('POSTSLOP_TOKEN=youtube-test-token');
    $app = test_app($directory);
    $http = $app->container->get(Client::class);
    $sessions = $app->container->get(SessionStore::class);
    $cookie = static fn(string $name, string $value, string $domain = '.youtube.com'): array => [
        'name' => $name,
        'value' => $value,
        'domain' => $domain,
        'path' => '/',
        'expires' => -1,
    ];
    $session = ['cookies' => [
        $cookie('SID', 'fixture-sid'),
        $cookie('SAPISID', 'fixture-sapisid'),
        $cookie('LOGIN_INFO', 'fixture-login-info'),
        $cookie('foreign', 'not-for-youtube', '.example.com'),
    ], 'origins' => []];
    $sessions->import(['youtube' => ['handle' => '@Tester', 'session' => $session]], 'test');
    $publisher = new YouTubePublisher($http, $sessions, 'youtube:tester');
    $reset = static fn(string $scenario = '') => $http->post($url . '/__reset', json: ['scenario' => $scenario]);
    $stats = static fn(): array => $http->get($url . '/__stats')->json();

    // The session opens the intended channel in YouTube Studio, and only youtube.com cookies are sent.
    $reset();
    $status = $publisher->status();
    youtube_check($status['available'] && $status['handle'] === 'tester', 'The YouTube channel was not confirmed: ' . json_encode($status));
    foreach ([
        'expired' => 'signed out or expired',
        'limited' => 'limiting requests',
        'other-channel' => 'another channel',
    ] as $scenario => $reason) {
        $reset($scenario);
        $status = $publisher->status();
        youtube_check(
            !$status['available'] && str_contains($status['reason'], $reason) && is_string($status['detail'] ?? null),
            'Wrong YouTube status for ' . $scenario . ': ' . json_encode($status),
        );
        youtube_check(!str_contains(json_encode($status), 'fixture-'), 'A status exposed a cookie');
    }
    $reset();
    $sessions->import(['youtube' => ['handle' => 'nobody', 'session' => $session]], 'test');
    $nobody = new YouTubePublisher($http, $sessions, 'youtube:nobody')->status();
    youtube_check(!$nobody['available'] && str_contains($nobody['reason'], 'no YouTube channel'), 'A missing handle was accepted');
    $sessions->remove('youtube:nobody');

    // A check over HTTP contacts only YouTube, and the push from setup --to saves the session.
    $reset();
    $api = new Api($app)->withHeaders(['Host' => '127.0.0.1:8087'])->withToken('youtube-test-token');
    $api->post('/api/v1/accounts/youtube/check', [])
        ->assertStatus(200)
        ->assertJson('id', 'youtube:tester')
        ->assertJson('available', true)
        ->assertJson('maxVideoSeconds', 180);
    youtube_check($stats()['checks'] === 2, 'The check did not load the upload and channel pages once each');
    $api->put('/api/v1/accounts/youtube', ['handle' => 'tester', 'session' => $session, 'source' => 'chrome'])
        ->assertStatus(200);
    youtube_check($sessions->summary('youtube:tester')['source'] === 'chrome', 'The pushed session was not saved');

    // YouTube takes only a video, and is never a default destination; uploading is not built yet.
    $core = $app->container->get(App\Core\Publishing::class);
    $refused = null;
    try {
        $core->create(PostRequest::fromApi(['text' => 'A Short', 'accounts' => ['youtube:tester']]));
    } catch (Failure $error) {
        $refused = $error;
    }
    youtube_check(str_contains((string) $refused?->getMessage(), 'YouTube takes only one video'), 'A text-only YouTube post was taken');
    youtube_check(!in_array('youtube:tester', $core->defaultAccounts(), true), 'YouTube was a default destination');
    youtube_check(
        $publisher->publish(PostRequest::uuid(), 'A Short', [])['status'] === 'failed',
        'An upload was attempted before it is built',
    );

    echo "YouTube checks passed: signed-in channel, expired and limited sessions, another channel, unknown handles, private cookies, HTTP import, and video-only posts.\n";
} finally {
    proc_terminate($fake);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    proc_close($fake);
    test_remove($directory);
}
