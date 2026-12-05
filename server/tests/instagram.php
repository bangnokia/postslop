<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

use App\Core\Failure;
use App\Core\PostRequest;
use App\Core\Publishing;
use App\Social\InstagramPublisher;
use App\Social\SessionStore;
use Crab\Contracts\HttpClient\Client;
use Crab\Testing\Api;

// An assertion evaluates a boolean condition rather than selecting a behavior.
// @mago-expect lint:no-boolean-flag-parameter
function instagram_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir() . '/postslop-instagram-' . bin2hex(random_bytes(6));
$fake = proc_open(['node', __DIR__ . '/fakes/server.mjs', '--port=0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
instagram_check(is_resource($fake), 'Could not start fake sites');
stream_set_timeout($pipes[1], 10);
$line = fgets($pipes[1]);
try {
    instagram_check(
        is_string($line) && preg_match('~http://127\.0\.0\.1:([0-9]+)~', $line, $port) === 1,
        'Fake sites did not start',
    );
    $url = 'http://127.0.0.1:' . $port[1] . '/instagram';
    putenv('POSTSLOP_INSTAGRAM_URL=' . $url);
    putenv('POSTSLOP_TOKEN=instagram-test-token');
    $app = test_app($directory);
    $http = $app->container->get(Client::class);
    $sessions = $app->container->get(SessionStore::class);
    $cookie = static fn(string $name, string $value, string $domain = '.instagram.com'): array => [
        'name' => $name,
        'value' => $value,
        'domain' => $domain,
        'path' => '/',
        'expires' => -1,
    ];
    $session = ['cookies' => [
        $cookie('sessionid', 'fixture-instagram-session'),
        $cookie('csrftoken', 'fixture-instagram-csrf'),
        $cookie('ds_user_id', '12345'),
        $cookie('foreign', 'not-for-instagram', '.example.com'),
    ], 'origins' => []];
    $sessions->import(['instagram' => ['handle' => 'Tester', 'session' => $session]], 'test');
    $core = $app->container->get(Publishing::class);
    $publisher = new InstagramPublisher($http, $sessions, 'instagram:tester');
    $reset = static fn(string $scenario = '') => $http->post($url . '/__reset', json: ['scenario' => $scenario]);
    $stats = static fn(): array => $http->get($url . '/__stats')->json();

    // The session signs in as the intended account, and only instagram.com cookies are sent.
    $reset();
    $status = $publisher->status();
    instagram_check($status['available'] && $status['handle'] === 'tester', 'Instagram sign-in was not confirmed');
    foreach ([
        'expired' => 'signed out or expired',
        'checkpoint' => 'account check',
        'limited' => 'limiting requests',
        'wrong-handle' => 'does not match',
        'other-id' => 'another account',
    ] as $scenario => $reason) {
        $reset($scenario);
        $status = $publisher->status();
        instagram_check(
            !$status['available'] && str_contains($status['reason'], $reason) && is_string($status['detail'] ?? null),
            'Wrong Instagram status for ' . $scenario . ': ' . json_encode($status),
        );
        instagram_check(!str_contains(json_encode($status), 'fixture-instagram'), 'A status exposed a cookie');
    }

    // The account appears in the core, and a check over HTTP contacts only Instagram.
    $reset();
    $api = new Api($app)->withHeaders(['Host' => '127.0.0.1:8087'])->withToken('instagram-test-token');
    $api->post('/api/v1/accounts/instagram/check', [])
        ->assertStatus(200)
        ->assertJson('id', 'instagram:tester')
        ->assertJson('available', true)
        ->assertJson('maxImages', 0);
    instagram_check($stats()['checks'] === 1, 'The account check did not reach Instagram once');

    // Importing over HTTP, as setup --to sends it, checks the account signs in.
    $api->put('/api/v1/accounts/instagram', ['handle' => 'tester', 'session' => $session, 'source' => 'chrome'])
        ->assertStatus(200);
    instagram_check($sessions->summary('instagram:tester')['source'] === 'chrome', 'The pushed session was not saved');

    // Postslop cannot publish to Instagram yet: posts to it are refused before anything is saved or sent.
    $checks = $stats()['checks'];
    $refused = null;
    try {
        $core->create(PostRequest::fromApi(['text' => 'Not yet', 'accounts' => ['instagram:tester']]));
    } catch (Failure $error) {
        $refused = $error;
    }
    instagram_check(
        $refused?->kind === Failure::INVALID && str_contains($refused->getMessage(), 'Instagram'),
        'A post to Instagram was not refused',
    );
    instagram_check(!in_array('instagram:tester', $core->defaultAccounts(), true), 'Instagram was a default destination');
    instagram_check($stats()['checks'] === $checks, 'A refused post contacted Instagram');
    $api->post('/api/v1/posts', ['text' => 'Not yet', 'accounts' => ['instagram'], 'mode' => 'draft'])->assertStatus(422);

    echo "Instagram checks passed: signed-in account, expired, checked and limited sessions, account mismatches, private cookies, HTTP import, and refusing posts until Reels are supported.\n";
} finally {
    proc_terminate($fake);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    proc_close($fake);
    test_remove($directory);
}
