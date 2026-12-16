<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

use App\Core\Failure;
use App\Core\PostRequest;
use App\Core\Publishing;
use App\Social\InstagramPublisher;
use App\Social\SessionStore;
use Crab\Contracts\HttpClient\Client;
use Crab\Queue\Consumer;
use Crab\Testing\Api;

// An assertion evaluates a boolean condition rather than selecting a behavior.
// @mago-expect lint:no-boolean-flag-parameter
function instagram_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * A dummy MP4: the boxes App\Core\VideoFile reads, then $padding bytes of media data.
 */
function instagram_mp4(int $width, int $height, int $milliseconds, int $padding = 256): string
{
    $box = static fn(string $type, string $payload): string => pack('N', 8 + strlen($payload)) . $type . $payload;
    $matrix = pack('N9', 0x10000, 0, 0, 0, 0x10000, 0, 0, 0, 0x40000000);
    $mvhd = $box('mvhd', "\0\0\0\0" . pack('N4', 0, 0, 1000, $milliseconds) . str_repeat("\0", 80));
    $tkhd = $box('tkhd', "\0\0\0\x03" . pack('N5', 0, 0, 1, 0, $milliseconds) . str_repeat("\0", 16) . $matrix
        . pack('N2', $width << 16, $height << 16));
    $hdlr = $box('hdlr', str_repeat("\0", 8) . 'vide' . str_repeat("\0", 12) . "VideoHandler\0");
    return $box('ftyp', 'isom' . pack('N', 512) . 'isomiso2avc1mp41')
        . $box('moov', $mvhd . $box('trak', $tkhd . $box('mdia', $hdlr)))
        . $box('mdat', str_repeat("\x07", $padding));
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
    putenv('POSTSLOP_INSTAGRAM_UPLOAD_URL=' . $url);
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
        'two-ids' => 'did not say which account',
    ] as $scenario => $reason) {
        $reset($scenario);
        $status = $publisher->status();
        instagram_check(
            !$status['available'] && str_contains($status['reason'], $reason) && is_string($status['detail'] ?? null),
            'Wrong Instagram status for ' . $scenario . ': ' . json_encode($status),
        );
        instagram_check(!str_contains(json_encode($status), 'fixture-instagram'), 'A status exposed a cookie');
    }

    // A session signed in as another account than the handle given, or a handle with no account, is refused.
    $reset();
    $sessions->import(['instagram' => ['handle' => 'someone_else', 'session' => $session]], 'test');
    $other = new InstagramPublisher($http, $sessions, 'instagram:someone_else')->status();
    instagram_check(!$other['available'] && str_contains($other['reason'], 'another account'), 'Another account was accepted');
    $sessions->import(['instagram' => ['handle' => 'nobody', 'session' => $session]], 'test');
    $nobody = new InstagramPublisher($http, $sessions, 'instagram:nobody')->status();
    instagram_check(!$nobody['available'] && str_contains($nobody['reason'], 'no Instagram account'), 'A missing handle was accepted');
    $sessions->remove('instagram:someone_else');
    $sessions->remove('instagram:nobody');

    // The account appears in the core, and a check over HTTP contacts only Instagram.
    $reset();
    $api = new Api($app)->withHeaders(['Host' => '127.0.0.1:8087'])->withToken('instagram-test-token');
    $api->post('/api/v1/accounts/instagram/check', [])
        ->assertStatus(200)
        ->assertJson('id', 'instagram:tester')
        ->assertJson('checking', true)
        ->assertJson('maxImages', 0);
    $consumer = $app->container->get(Consumer::class);
    instagram_check($consumer->runNext(['instagram']), 'The account check was not queued on Instagram\'s queue');
    $api->get('/api/v1/accounts')->assertStatus(200)->assertJson('accounts.0.id', 'instagram:tester')->assertJson('accounts.0.available', true);
    instagram_check($stats()['checks'] === 2, 'The account check did not load the home and profile pages once each');

    // Importing over HTTP, as setup --to sends it, checks the account signs in.
    $api->put('/api/v1/accounts/instagram', ['handle' => 'tester', 'session' => $session, 'source' => 'chrome'])
        ->assertStatus(200);
    instagram_check($sessions->summary('instagram:tester')['source'] === 'chrome', 'The pushed session was not saved');

    // A Reel: one video, posted as instagram.com's composer posts it. Text alone or images are refused up front.
    $core = test_publishing($app, [
        'instagram' => static fn(string $account): InstagramPublisher => new InstagramPublisher(
            $http,
            $sessions,
            $account,
            [0, 0, 0],
        ),
        'x' => static fn(string $account): InstagramPublisher => throw new LogicException('X is never sent to here'),
    ], $directory);
    $refusal = static function (array $data) use ($core): ?Failure {
        try {
            $core->create(PostRequest::fromApi(['text' => 'A Reel', 'accounts' => ['instagram:tester'], ...$data]));
        } catch (Failure $error) {
            return $error;
        }
        return null;
    };
    $png = (static function (): string {
        ob_start();
        imagepng(imagecreatetruecolor(8, 8));
        return (string) ob_get_clean();
    })();
    $reset();
    instagram_check(str_contains((string) $refusal([])?->getMessage(), 'takes only one video'), 'A text-only Instagram post was taken');
    // An image beside Instagram is refused saying why, not as an image count.
    instagram_check(
        str_contains(
            (string) $refusal(['images' => [['data' => base64_encode($png), 'alt' => '']]])?->getMessage(),
            'Instagram takes only one video, with no images',
        ),
        'Images were taken for Instagram, or refused unclearly',
    );
    instagram_check($stats()['configures'] === 0 && $stats()['uploads'] === [], 'A refused post reached Instagram');
    instagram_check(!in_array('instagram:tester', $core->defaultAccounts(), true), 'Instagram was a default destination');

    $clip = instagram_mp4(1080, 1920, 28_000);
    $reel = static fn(string $caption): PostRequest => PostRequest::fromApi([
        'text' => $caption,
        'accounts' => ['instagram:tester'],
        'video' => ['data' => base64_encode($clip), 'mimeType' => 'video/mp4'],
    ]);
    $request = $reel("The world double battle 🎮\n#rebitplay");
    $post = $core->create($request);
    $seen = $stats();
    instagram_check(
        $post['status'] === 'published'
        && $post['results'][0]['url'] === 'https://www.instagram.com/reel/DFix0Reel/'
        && $post['results'][0]['account'] === 'instagram:tester',
        'The Reel was not published: ' . json_encode($post['results']),
    );
    instagram_check(
        count($seen['uploads']) === 1
        && $seen['uploads'][0]['sha256'] === hash('sha256', $clip)
        && $seen['uploads'][0]['width'] === 1080
        && $seen['uploads'][0]['durationMs'] === 28_000
        && $seen['configures'] === 2
        && $seen['posts'][0]['caption'] === "The world double battle 🎮\n#rebitplay",
        'The Reel was not uploaded once and configured after processing',
    );
    $core->create($request);
    instagram_check($stats()['configures'] === 2, 'A repeated request posted the Reel again');

    // Each way the Reel can go wrong: before configure nothing is posted; after it, an unclear answer stays unknown.
    foreach ([
        'upload-failed' => ['failed', 0],
        'no-composer' => ['failed', 0],
        'refused' => ['failed', 1],
        'empty' => ['unknown', 1],
        'processing' => ['unknown', 4],
        'other-owner' => ['unknown', 1],
    ] as $scenario => [$expected, $configures]) {
        $reset($scenario);
        $failed = $core->create($reel('A Reel ' . $scenario));
        instagram_check(
            $failed['status'] === $expected && $stats()['configures'] === $configures,
            'Wrong Reel outcome for ' . $scenario . ': ' . json_encode($failed['results']) . ' ' . json_encode($stats()),
        );
        instagram_check(!str_contains(json_encode($failed), 'fixture-'), 'A Reel result exposed a token or cookie');
    }

    // A video file by path may be larger than the API's 20 MiB, up to each site's own limit.
    $large = $directory . '/large.mp4';
    file_put_contents($large, instagram_mp4(1080, 1920, 20_000, 25 * 1_048_576));
    $file = PostRequest::fromCli(['text' => 'Big', 'accounts' => ['instagram:tester'], 'video' => ['path' => $large]]);
    instagram_check(strlen($file->video?->bytes ?? '') > 25 * 1_048_576, 'A large video file was refused for Instagram');
    $sessions->import(['x' => ['handle' => 'tester', 'session' => ['cookies' => [], 'origins' => []]]], 'test');
    $tooLarge = null;
    try {
        PostRequest::fromCli(['text' => 'Big', 'accounts' => ['instagram:tester', 'x'], 'video' => ['path' => $large]]);
    } catch (Failure $error) {
        $tooLarge = $error;
    }
    instagram_check(str_contains((string) $tooLarge?->getMessage(), '20 MiB'), 'A large video was taken for X');

    echo "Instagram checks passed: signed-in account, expired, checked and limited sessions, account mismatches, private cookies, HTTP import, Reels with processing waits, safe failures and uncertain answers, no repeats, and large video files.\n";
} finally {
    proc_terminate($fake);
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    proc_close($fake);
    test_remove($directory);
}
