<?php

declare(strict_types=1);

namespace App\Social;

use App\PrivateFiles;

/**
 * YouTube through Postslop's own headless browser: the channel check and the upload both run in YouTube Studio itself,
 * in the channel's private Firefox profile (browser-worker/youtube-worker.mjs). Studio's upload needs a session token
 * only a real browser gets, and the profile keeps the cookies Google rotates, so the imported cookies are loaded once
 * and never replayed. A post is one video: its first line is the title, the rest its description. See
 * docs/youtube.md.
 */
// Validate the worker's identity and outcomes at one publishing boundary.
// @mago-expect lint:cyclomatic-complexity
final readonly class YouTubePublisher implements Publisher
{
    private XBrowserProcess $checker;
    private XBrowserProcess $uploader;
    private string $profilePath;

    // Paths are explicit so the worker can only receive Postslop's imported session and the channel's own profile.
    // @mago-expect lint:excessive-parameter-list
    public function __construct(
        private SessionStore $sessions,
        private string $account,
        string $nodeBinary,
        string $workerPath,
        string $profiles,
        private string $visibility = 'public',
    ) {
        $this->profilePath = self::profile($profiles, $account);
        // A check may wait 45 seconds for a check already running, then has 60 seconds of its own.
        $this->checker = new XBrowserProcess($nodeBinary, $workerPath, 115);
        // The worker allows an upload 165 seconds; the queue reclaims a job only after 300.
        $this->uploader = new XBrowserProcess($nodeBinary, $workerPath, 170);
    }

    /** The folder where this channel's browser profile is kept, inside the folder of all YouTube profiles. */
    public static function profile(string $profiles, string $account): string
    {
        return rtrim($profiles, '/') . '/' . explode(':', $account, 2)[1];
    }

    public function status(): array
    {
        $status = ['id' => 'youtube', 'label' => 'YouTube', 'available' => false];
        try {
            $result = $this->checker->request($this->input('status'));
        } catch (\RuntimeException|\JsonException) {
            return [...$status, 'reason' => 'Postslop could not check YouTube in its background browser. Try again.'];
        }
        if (($result['id'] ?? null) !== 'youtube' || !is_bool($result['available'] ?? null)) {
            return [...$status, 'reason' => 'Postslop could not check YouTube in its background browser. Try again.'];
        }
        if (!$result['available']) {
            return [
                ...$status,
                'reason' => is_string($result['reason'] ?? null) ? $result['reason'] : 'YouTube is unavailable.',
            ];
        }
        return [...$status, 'available' => true, 'handle' => $this->handle()];
    }

    public function publish(string $requestId, string $text, array $images, ?VideoAttachment $video = null): array
    {
        if ($video === null || $images !== []) {
            return $this->result('failed', 'YouTube takes one video from Postslop. Nothing was posted.');
        }
        [$title, $description] = self::split($text);
        $problem = self::problem($title, $description);
        if ($problem !== null) {
            return $this->result('failed', $problem . ' Nothing was posted.');
        }
        $extension = $video->mimeType === 'video/quicktime' ? 'mov' : 'mp4';
        $path = $this->profilePath . '/postslop-upload-' . $requestId . '.' . $extension;
        try {
            PrivateFiles::write($path, $video->bytes);
            $result = $this->uploader->request([
                ...$this->input('publish'),
                'requestId' => $requestId,
                'title' => $title,
                'description' => $description,
                'visibility' => $this->visibility,
                'videoPath' => $path,
            ]);
        } catch (\RuntimeException|\JsonException) {
            return $this->result(
                'unknown',
                'Postslop lost the background YouTube upload. Check your channel before posting again; Postslop will not retry automatically.',
            );
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $status = $result['status'] ?? null;
        $url = $result['url'] ?? null;
        if (
            $status === 'published'
            && is_string($url)
            && preg_match('~^https://www\.youtube\.com/(?:shorts/|watch\?v=)[A-Za-z0-9_-]{11}$~D', $url) === 1
        ) {
            return ['platform' => 'youtube', 'url' => $url, 'status' => 'published'];
        }
        $error = is_string($result['error'] ?? null) ? $result['error'] : null;
        return $status === 'failed' && $error !== null
            ? $this->result('failed', $error)
            : $this->result(
                'unknown',
                $error
                ?? 'YouTube did not confirm the video. Check your channel before posting again; Postslop will not retry automatically.',
            );
    }

    /**
     * A post's first line is the video's title; the rest is its description.
     *
     * @return array{string, string}
     */
    public static function split(string $text): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", trim($text)), 2);
        return [trim($lines[0]), trim($lines[1] ?? '')];
    }

    /** Why YouTube would refuse this title or description, or null. */
    public static function problem(string $title, string $description): ?string
    {
        return match (true) {
            $title === '' => 'YouTube needs a title: write it on the post\'s first line.',
            preg_match_all('/\X/u', $title) > 100
                => 'YouTube titles are at most 100 characters: shorten the post\'s first line.',
            preg_match_all('/\X/u', $description) > 5000 => 'YouTube descriptions are at most 5,000 characters.',
            preg_match('/[<>]/', $title . $description) === 1
                => 'YouTube does not allow < or > in a title or description.',
            default => null,
        };
    }

    private function handle(): string
    {
        return explode(':', $this->account, 2)[1];
    }

    private function input(string $operation): array
    {
        return [
            'operation' => $operation,
            'handle' => $this->handle(),
            'session' => $this->sessions->read($this->account),
            'profilePath' => $this->profilePath,
        ];
    }

    private function result(string $status, string $error): array
    {
        return ['platform' => 'youtube', 'status' => $status, 'error' => $error];
    }
}
