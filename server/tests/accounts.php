<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

use App\Core\Failure;
use App\Core\Platforms;
use App\Core\PostRequest;
use App\Core\Publishing;
use App\Social\DevNullPublisher;
use App\Social\SessionStore;
use App\Social\VideoAttachment;
use Crab\Contracts\Cache\Cache;
use Crab\Contracts\HttpClient\Client;
use Crab\Queue\Consumer;
use Crab\Testing\Api;

function account_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// A dummy video: the boxes the core reads (ftyp, moov/mvhd, trak/tkhd, mdia/hdlr "vide") and a little media data.
function account_mp4(int $width = 640, int $height = 360, int $milliseconds = 3000): string
{
    $box = static fn(string $type, string $payload): string => pack('N', 8 + strlen($payload)) . $type . $payload;
    $identity = pack('N9', 0x10000, 0, 0, 0, 0x10000, 0, 0, 0, 0x40000000);
    $mvhd = $box('mvhd', "\0\0\0\0" . pack('NNNN', 0, 0, 1000, $milliseconds) . pack('Nn', 0x10000, 0x100)
        . str_repeat("\0", 10) . $identity . str_repeat("\0", 24) . pack('N', 2));
    $tkhd = $box('tkhd', "\0\0\0\x03" . pack('NNNNN', 0, 0, 1, 0, $milliseconds) . str_repeat("\0", 8)
        . pack('nnnn', 0, 0, 0, 0) . $identity . pack('NN', $width << 16, $height << 16));
    $hdlr = $box('hdlr', "\0\0\0\0" . pack('N', 0) . 'vide' . str_repeat("\0", 12) . "VideoHandler\0");
    return $box('ftyp', 'isom' . pack('N', 512) . 'isomiso2avc1mp41')
        . $box('moov', $mvhd . $box('trak', $tkhd . $box('mdia', $hdlr)))
        . $box('mdat', str_repeat("\0", 64));
}

$directory = sys_get_temp_dir() . '/postslop-accounts-' . bin2hex(random_bytes(6));
$fake = proc_open(['node', __DIR__ . '/fakes/server.mjs', '--port=0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
account_check(is_resource($fake), 'Could not start fake sites');
stream_set_timeout($pipes[1], 10);
$line = fgets($pipes[1]);
try {
    account_check(is_string($line) && preg_match('~http://127\.0\.0\.1:([0-9]+)~', $line, $port) === 1, 'Fake sites did not start');
    $base = 'http://127.0.0.1:' . $port[1];
    $url = $base . '/dev-null';
    putenv('POSTSLOP_DEV_NULL_URL=' . $url);
    putenv('POSTSLOP_THREADS_URL=' . $base . '/threads');
    putenv('POSTSLOP_TOKEN=accounts-test-token');
    $app = test_app($directory);
    $http = $app->container->get(Client::class);
    $sessions = $app->container->get(SessionStore::class);
    $sessions->import(['dev-null' => ['handle' => 'tester', 'session' => ['cookies' => [[
        'name' => 'dev_null_session', 'value' => 'fixture-session', 'domain' => '127.0.0.1', 'path' => '/', 'expires' => -1,
    ]], 'origins' => []]], 'threads' => ['handle' => 'tester', 'session' => ['cookies' => array_map(static fn(array $pair): array => [
        'name' => $pair[0], 'value' => $pair[1], 'domain' => '.threads.com', 'path' => '/', 'expires' => -1,
    ], [['sessionid', 'fixture-threads-session'], ['csrftoken', 'fixture-threads-csrf'], ['ds_user_id', '12345']]), 'origins' => []]]], 'test');
    $core = $app->container->get(Publishing::class);
    $publisher = new DevNullPublisher($http, $sessions, 'dev-null:tester');
    $reset = static fn(string $scenario = '') => $http->post($url . '/__reset', json: ['scenario' => $scenario]);
    $stats = static fn(): array => $http->get($url . '/__stats')->json();
    $api = new Api($app)->withToken('accounts-test-token');

    $consumer = $app->container->get(Consumer::class);
    $find = static fn(array $listing, string $id): array => array_column($listing['accounts'], null, 'id')[$id];

    // A check answers at once and runs on its site's own queue. It must not touch another site, even with a cold
    // cache.
    $reset();
    $api->post('/api/v1/accounts/threads/check', [])->assertStatus(200)->assertJson('checking', true);
    account_check($consumer->runNext(['threads']) && !$consumer->runNext(Platforms::IDS), 'A check was not queued once, on its site\'s queue');
    account_check($stats()['checks'] === 0, 'Checking Threads also contacted dev-null');
    $account = $api->post('/api/v1/accounts/dev-null/check', [])->assertStatus(200)->assertJson('checking', true)->json();
    account_check(!$account['available'] && $account['checkedAt'] === null && $stats()['checks'] === 0, 'A check waited on the site');
    // Asking again, or listing, while the check waits queues no second one.
    $api->post('/api/v1/accounts/dev-null/check', [])->assertStatus(200)->assertJson('checking', true);
    account_check($find($api->get('/api/v1/accounts')->json(), 'dev-null:tester')['checking'], 'A waiting check was not listed');
    account_check($consumer->runNext(['dev-null']) && !$consumer->runNext(Platforms::IDS), 'A waiting check was queued twice');
    account_check($stats()['checks'] === 1, 'The queue did not check the account');
    $account = $find($api->get('/api/v1/accounts')->assertStatus(200)->json(), 'dev-null:tester');
    account_check($account['available'] && !$account['checking'], 'The check\'s result was not listed');
    account_check($account['handle'] === 'tester' && strtotime($account['checkedAt']) !== false, 'Account context missing');
    account_check(!$consumer->runNext(Platforms::IDS), 'Listing a freshly checked account queued another check');
    $core->accounts();
    account_check($stats()['checks'] === 1, 'Reading accounts ignored the individual check cache');
    // Past the 30 seconds a waiting caller trusts, a listing still shows a recent check instead of queuing another,
    // so a page that polls while a site's slow checks run one after another is not answered with endless checks.
    $app->container->get(Cache::class)->delete('postslop.accounts.dev-null.tester');
    account_check(!$find($api->get('/api/v1/accounts')->json(), 'dev-null:tester')['checking'], 'A recent check was not shown');
    account_check(!$consumer->runNext(Platforms::IDS), 'Listing an account checked minutes ago queued another check');
    $api->post('/api/v1/accounts/threads/check', [])->assertStatus(200);
    $consumer->runNext(['threads']);
    account_check($stats()['checks'] === 1, 'Checking Threads refreshed another cached site');
    $app->container->get(Cache::class)->clear();
    $api->post('/api/v1/accounts/threads/check', [])->assertStatus(200);
    $consumer->runNext(['threads']);
    account_check($stats()['checks'] === 1, 'Checking Threads refreshed another uncached site');
    // Checking again shows the last check until the new one is done.
    $api->post('/api/v1/accounts/dev-null/check', [])->assertStatus(200);
    $consumer->runNext(['dev-null']);
    $api->post('/api/v1/accounts/dev-null/check', [])->assertStatus(200)->assertJson('checking', true)->assertJson('available', true);
    $consumer->runNext(['dev-null']);
    account_check($stats()['checks'] === 3, 'Checking again did not check the account');
    new Api($app)->post('/api/v1/accounts/dev-null/check', [])->assertStatus(401);
    $api->post('/api/v1/accounts/mastodon/check', [])->assertStatus(404);
    account_check(!$consumer->runNext(Platforms::IDS) && $stats()['checks'] === 3, 'Unauthorized or invalid checks contacted a site');

    foreach (['', 'legacy'] as $scenario) {
        $reset($scenario);
        account_check($publisher->status()['available'], 'dev-null handle was not recognized');
        $post = $core->create(PostRequest::fromApi(['text' => 'Fixture account check', 'platforms' => ['dev-null']]));
        account_check($post['status'] === 'published' && count($stats()['posts']) === 1, 'dev-null post identity was not verified');
    }
    foreach (['missing-handle', 'missing-user', 'wrong-handle', 'blocked'] as $scenario) {
        $reset($scenario);
        $status = $publisher->status();
        account_check(!$status['available'] && is_string($status['detail'] ?? null), 'Missing diagnostic for ' . $scenario);
        account_check(str_contains($status['reason'], 'does not match') === ($scenario === 'wrong-handle'), 'Missing identity was mislabeled a mismatch');
        account_check(!str_contains(json_encode($status), 'fixture-session'), 'Diagnostics exposed private response data');
        $post = $core->create(PostRequest::fromApi(['text' => 'Do not submit this fixture', 'platforms' => ['dev-null']]));
        account_check($post['status'] === 'failed' && $stats()['posts'] === [], 'Unverified account submitted a post');
    }
    $reset('wrong-author');
    $post = $core->create(PostRequest::fromApi(['text' => 'Uncertain author fixture', 'platforms' => ['dev-null']]));
    account_check($post['status'] === 'unknown', 'A different author was accepted as confirmed publication');

    // dev-null.sh's post form takes text and images only: the core refuses a video up front, and the publisher refuses
    // one it is handed before any request, so the site sees neither a profile check nor a post.
    $reset();
    $dummy = account_mp4();
    $refusal = $publisher->publish(PostRequest::uuid(), 'A video post', [], new VideoAttachment('postslop-video.mp4', 'video/mp4', $dummy, '', 640, 360, 3000));
    account_check($refusal['status'] === 'failed' && str_contains($refusal['error'], 'cannot take videos'), 'dev-null accepted a video');
    $refused = false;
    try {
        $core->create(PostRequest::fromApi(['text' => 'A video post', 'platforms' => ['dev-null'], 'video' => ['data' => base64_encode($dummy), 'mimeType' => 'video/mp4']]));
    } catch (Failure $error) {
        $refused = $error->kind === Failure::INVALID && str_contains($error->getMessage(), 'dev-null.sh');
    }
    account_check($refused, 'The core did not refuse a dev-null video up front');
    account_check($stats()['posts'] === [] && $stats()['checks'] === 0, 'A refused dev-null video reached the site');
    $reset();
    $core->setEnabled('dev-null', false);
    $before = $stats()['checks'];
    $off = $api->post('/api/v1/accounts/dev-null/check', [])->assertStatus(200)->json();
    account_check(!$off['enabled'] && !$off['checking'] && $off['checkedAt'] === null, 'Disabled account said it was checked');
    account_check(!$consumer->runNext(Platforms::IDS) && $stats()['checks'] === $before, 'Disabled account was checked');
    echo "Account checks passed: individual refresh on each site's queue, caching, authorization, check context, dev-null handle changes, identity refusals, post verification, and dev-null video refusals.\n";
} finally {
    proc_terminate($fake);
    foreach ($pipes as $pipe) { fclose($pipe); }
    proc_close($fake);
    test_remove($directory);
}
