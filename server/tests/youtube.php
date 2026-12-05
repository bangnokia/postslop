<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

use App\Core\Failure;
use App\Core\PostRequest;
use App\Core\Publishing;
use App\PrivateFiles;
use App\Social\SessionStore;
use App\Social\YouTubePublisher;
use Crab\Testing\Api;

// An assertion evaluates a boolean condition rather than selecting a behavior.
// @mago-expect lint:no-boolean-flag-parameter
function youtube_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * A dummy MP4: the boxes App\Core\VideoFile reads.
 */
function youtube_mp4(int $width, int $height, int $milliseconds): string
{
    $box = static fn(string $type, string $payload): string => pack('N', 8 + strlen($payload)) . $type . $payload;
    $matrix = pack('N9', 0x10000, 0, 0, 0, 0x10000, 0, 0, 0, 0x40000000);
    $mvhd = $box('mvhd', "\0\0\0\0" . pack('N4', 0, 0, 1000, $milliseconds) . str_repeat("\0", 80));
    $tkhd = $box('tkhd', "\0\0\0\x03" . pack('N5', 0, 0, 1, 0, $milliseconds) . str_repeat("\0", 16) . $matrix
        . pack('N2', $width << 16, $height << 16));
    $hdlr = $box('hdlr', str_repeat("\0", 8) . 'vide' . str_repeat("\0", 12) . "VideoHandler\0");
    return $box('ftyp', 'isom' . pack('N', 512) . 'isomiso2avc1mp41')
        . $box('moov', $mvhd . $box('trak', $tkhd . $box('mdia', $hdlr)))
        . $box('mdat', str_repeat("\x07", 256));
}

$node = getenv('POSTSLOP_NODE_BINARY') ?: 'node';
$directory = sys_get_temp_dir() . '/postslop-youtube-' . bin2hex(random_bytes(6));
putenv('POSTSLOP_TOKEN=youtube-test-token');
try {
    // A stand-in for browser-worker/youtube-worker.mjs: it records what Postslop sends and answers as the scenario says.
    PrivateFiles::directory($directory);
    $worker = $directory . '/fixture-worker.mjs';
    file_put_contents($worker, <<<'JS'
        import { readFileSync, writeFileSync, existsSync, statSync } from 'node:fs';
        import { dirname, join } from 'node:path';
        import { fileURLToPath } from 'node:url';
        const here = dirname(fileURLToPath(import.meta.url));
        let raw = '';
        for await (const chunk of process.stdin) raw += chunk;
        const input = JSON.parse(raw);
        const scenario = existsSync(join(here, 'scenario')) ? readFileSync(join(here, 'scenario'), 'utf8') : '';
        writeFileSync(join(here, 'received.json'), JSON.stringify({
          ...input,
          session: input.session?.cookies?.length ?? null,
          videoBytes: input.videoPath && existsSync(input.videoPath) ? statSync(input.videoPath).size : null,
        }));
        const answers = {
          status: { id: 'youtube', label: 'YouTube', available: true, handle: input.handle },
          'status-out': { id: 'youtube', label: 'YouTube', available: false, code: 'signed_out', reason: 'The saved YouTube session is signed out or expired. Import your signed-in session again.' },
          published: { platform: 'youtube', status: 'published', url: 'https://www.youtube.com/shorts/AbCdEfGhIj0' },
          failed: { platform: 'youtube', status: 'failed', code: 'challenge', error: 'Google asks to verify this browser before it uploads. Nothing was published.' },
          unknown: { platform: 'youtube', status: 'unknown', code: 'unknown', error: 'YouTube Studio did not confirm the video.' },
          'bad-url': { platform: 'youtube', status: 'published', url: 'https://example.com/shorts/AbCdEfGhIj0' },
        };
        const key = input.operation === 'status' ? (scenario === 'status-out' ? 'status-out' : 'status') : (scenario || 'published');
        process.stdout.write(JSON.stringify(answers[key]) + '\n');
        JS);
    $received = static fn(): array => json_decode((string) file_get_contents($directory . '/received.json'), true);
    $scenario = static fn(string $name) => file_put_contents($directory . '/scenario', $name);
    putenv('POSTSLOP_TEST_MODE=1');

    $app = test_app($directory . '/app');
    $sessions = $app->container->get(SessionStore::class);
    $profiles = $directory . '/profiles';
    // The core sends to YouTube only through the fixture worker, never the real one.
    $app->container->singleton(Publishing::class, static fn(): Publishing => test_publishing($app, [
        'youtube' => static fn(string $account): YouTubePublisher => new YouTubePublisher(
            $sessions,
            $account,
            $node,
            $worker,
            $profiles,
        ),
    ], $directory . '/app'));
    $session = ['cookies' => [
        ['name' => 'SID', 'value' => 'fixture-sid', 'domain' => '.youtube.com', 'path' => '/', 'expires' => -1],
        ['name' => 'SAPISID', 'value' => 'fixture-sapisid', 'domain' => '.youtube.com', 'path' => '/', 'expires' => -1],
        ['name' => 'LOGIN_INFO', 'value' => 'fixture-login', 'domain' => '.youtube.com', 'path' => '/', 'expires' => -1],
    ], 'origins' => []];
    $sessions->import(['youtube' => ['handle' => '@Tester', 'session' => $session]], 'test');
    $publisher = new YouTubePublisher($sessions, 'youtube:tester', $node, $worker, $profiles);

    // The channel is checked in the background browser, which receives the session and the channel's own profile.
    $scenario('');
    $status = $publisher->status();
    youtube_check($status['available'] && $status['handle'] === 'tester', 'The YouTube channel was not confirmed: ' . json_encode($status));
    $seen = $received();
    youtube_check(
        $seen['operation'] === 'status' && $seen['handle'] === 'tester' && $seen['session'] === 3
        && $seen['profilePath'] === $profiles . '/tester',
        'The worker did not get the channel, session and profile',
    );
    $scenario('status-out');
    $out = $publisher->status();
    youtube_check(!$out['available'] && str_contains($out['reason'], 'signed out'), 'A signed-out channel was not reported');

    // An upload: the first line is the title and the rest the description; the video goes through the profile folder
    // and is gone afterwards.
    $clip = youtube_mp4(1080, 1920, 28_000);
    $video = new App\Social\VideoAttachment('postslop-video.mp4', 'video/mp4', $clip, '', 1080, 1920, 28_000);
    $requestId = PostRequest::uuid();
    $scenario('published');
    $result = $publisher->publish($requestId, "The World: double battle\n\nPlay together on Rebit. #shorts", [], $video);
    $seen = $received();
    youtube_check(
        $result === ['platform' => 'youtube', 'url' => 'https://www.youtube.com/shorts/AbCdEfGhIj0', 'status' => 'published'],
        'The Short was not published: ' . json_encode($result),
    );
    youtube_check(
        $seen['title'] === 'The World: double battle'
        && $seen['description'] === 'Play together on Rebit. #shorts'
        && $seen['visibility'] === 'public'
        && $seen['requestId'] === $requestId
        && $seen['videoBytes'] === strlen($clip)
        && dirname($seen['videoPath']) === $profiles . '/tester'
        && !is_file($seen['videoPath']),
        'The worker did not get the title, description and video, or the video was left behind: ' . json_encode($seen),
    );
    foreach (['failed' => 'failed', 'unknown' => 'unknown', 'bad-url' => 'unknown'] as $name => $expected) {
        $scenario($name);
        $outcome = $publisher->publish(PostRequest::uuid(), 'A Short', [], $video);
        youtube_check($outcome['status'] === $expected, 'Wrong outcome for ' . $name . ': ' . json_encode($outcome));
    }
    $missing = new YouTubePublisher($sessions, 'youtube:tester', $directory . '/missing-node', $worker, $profiles);
    youtube_check($missing->publish(PostRequest::uuid(), 'A Short', [], $video)['status'] === 'unknown', 'A lost worker was not unknown');
    youtube_check(
        $publisher->publish(PostRequest::uuid(), '', [], $video)['status'] === 'failed'
        && $publisher->publish(PostRequest::uuid(), 'A Short', [], null)['status'] === 'failed',
        'A post without a title or video reached the worker',
    );

    // The core refuses what YouTube would, before anything is saved, and never picks YouTube by default.
    $core = $app->container->get(Publishing::class);
    $refusal = static function (string $text, bool $video = true) use ($core, $clip): string {
        try {
            $core->create(PostRequest::fromApi([
                'text' => $text,
                'accounts' => ['youtube:tester'],
                'mode' => 'draft',
                ...($video ? ['video' => ['data' => base64_encode($clip), 'mimeType' => 'video/mp4']] : []),
            ]));
        } catch (Failure $error) {
            return $error->getMessage();
        }
        return '';
    };
    youtube_check(str_contains($refusal('A Short', false), 'YouTube takes only one video'), 'A text-only YouTube post was taken');
    youtube_check(str_contains($refusal(str_repeat('a', 101)), 'at most 100 characters'), 'A long title was taken');
    youtube_check(str_contains($refusal("Title\n<b>bold</b>"), '< or >'), 'An angle bracket was taken');
    youtube_check($refusal("Title\nDescription") === '', 'A valid YouTube draft was refused');
    youtube_check(!in_array('youtube:tester', $core->defaultAccounts(), true), 'YouTube was a default destination');

    // Importing over HTTP, as setup --to sends it, saves the session.
    $api = new Api($app)->withHeaders(['Host' => '127.0.0.1:8087'])->withToken('youtube-test-token');
    $api->put('/api/v1/accounts/youtube', ['handle' => 'tester', 'session' => $session, 'source' => 'firefox'])->assertStatus(200);
    youtube_check($sessions->summary('youtube:tester')['source'] === 'firefox', 'The pushed session was not saved');

    echo "YouTube checks passed: channel checks in the background browser, titles and descriptions, uploads through the profile folder, failed and uncertain outcomes, core refusals, and HTTP import.\n";
} finally {
    test_remove($directory);
}
