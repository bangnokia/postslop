<?php

declare(strict_types=1);

namespace App\Core;

use App\Social\ImageAttachment;
use App\Social\VideoAttachment;
use App\Social\YouTubePublisher;

// Keep validation at the input boundary, with explicit errors for each invalid shape.
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods,halstead
final readonly class PostRequest
{
    public const int MAX_IMAGES = 4;
    // Four images this size arrive as about 27 MiB of base64, within the server's body limit and a 128 MB PHP worker.
    // Each site still gets an image shrunk to its own limit when it is sent (see ImageFit).
    public const int MAX_IMAGE_BYTES = 5_242_880;
    // A video this size, sent as base64 in JSON and decoded, still fits a 128 MB PHP worker.
    public const int MAX_VIDEO_BYTES = 20_971_520;
    // A video file named by path on the command line never travels as JSON, so it may be larger, up to the site's own
    // limit (Platforms::VIDEO_BYTES).
    public const int MAX_VIDEO_FILE_BYTES = 104_857_600;
    public const array MODES = ['now', 'draft', 'schedule'];
    // A group's name, such as "personal" or "rebitplay".
    public const string GROUP_NAME = '/^[a-z0-9][a-z0-9-]{0,39}$/D';
    private const array VIDEO_TYPES = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov'];

    /**
     * @param list<string> $destinations Each an account's ID, such as "x:bangnokia", or a bare site, such as "x",
     *     which the core resolves to that site's account. Empty until the core expands the group.
     * @param list<ImageAttachment> $images
     * @param ?string $group A group whose accounts the post goes to; a bare site picks the group's account there.
     */
    // A validated post keeps every part a publisher needs together.
    // @mago-expect lint:excessive-parameter-list
    public function __construct(
        public string $requestId,
        public string $text,
        public array $destinations,
        public array $images,
        public string $fingerprint,
        public string $mode,
        public ?\DateTimeImmutable $scheduledAt,
        public ?VideoAttachment $video = null,
        public ?string $group = null,
    ) {}

    /**
     * The same post with another mode; the fingerprint does not include the mode, so it still matches.
     */
    public function as(string $mode): self
    {
        return new self(
            $this->requestId,
            $this->text,
            $this->destinations,
            $this->images,
            $this->fingerprint,
            $mode,
            $this->scheduledAt,
            $this->video,
            $this->group,
        );
    }

    /**
     * The same post going to these accounts, as the core resolved them, checked against their sites' limits.
     *
     * @param list<string> $destinations
     */
    public function to(array $destinations): self
    {
        if ($this->video === null) {
            self::needsVideo(Platforms::sites($destinations));
        }
        self::titleFor(Platforms::sites($destinations), $this->text);
        self::sitesTake(Platforms::sites($destinations), count($this->images), $this->video);
        sort($destinations);
        return new self(
            $this->requestId,
            $this->text,
            $destinations,
            $this->images,
            self::fingerprint($this->text, $destinations, $this->images, $this->video),
            $this->mode,
            $this->scheduledAt,
            $this->video,
        );
    }

    /**
     * Images and videos arrive as base64 data. A remote caller never names a file on this machine.
     */
    public static function fromApi(array $data): self
    {
        return self::from($data, self::decode(...));
    }

    /**
     * The local command line may also attach images and a video by path.
     */
    public static function fromCli(array $data): self
    {
        return self::from($data, static function (array $upload, string $kind): string {
            if (!is_string($upload['path'] ?? null)) {
                return self::decode($upload, $kind);
            }
            $path = $upload['path'];
            if (str_contains($path, "\0") || str_contains($path, '://') || !is_file($path) || !is_readable($path)) {
                throw Failure::invalid('Cannot read the ' . $kind . ' ' . $path . '.');
            }
            if (filesize($path) > ($kind === 'video' ? self::MAX_VIDEO_FILE_BYTES : self::MAX_IMAGE_BYTES)) {
                throw Failure::invalid(
                    $kind === 'video'
                        ? 'The video ' . basename($path) . ' exceeds 100 MiB.'
                        : 'The image ' . basename($path) . ' exceeds 5 MiB. Resize it first.',
                );
            }
            return (string) file_get_contents($path);
        });
    }

    private static function decode(array $upload, string $kind): string
    {
        $limit = $kind === 'video' ? '20 MiB' : '5 MiB';
        if (
            !is_string($upload['data'] ?? null)
            || strlen($upload['data']) > (4 * intdiv(self::maxBytes($kind) + 2, 3))
        ) {
            throw Failure::invalid(
                $kind === 'video' ? 'The video must be at most 20 MiB.' : 'Each image must be at most 5 MiB.',
            );
        }
        $bytes = base64_decode($upload['data'], true);
        if ($bytes === false) {
            throw Failure::invalid('The ' . $kind . ' data is invalid or exceeds ' . $limit . '.');
        }
        return $bytes;
    }

    private static function maxBytes(string $kind): int
    {
        return $kind === 'video' ? self::MAX_VIDEO_BYTES : self::MAX_IMAGE_BYTES;
    }

    /**
     * @param \Closure(array, string): string $read Reads an upload's bytes; the string says image or video.
     */
    private static function from(array $data, \Closure $read): self
    {
        $requestId = $data['requestId'] ?? self::uuid();
        $text = $data['text'] ?? '';
        $uploads = $data['images'] ?? [];
        $videoUpload = $data['video'] ?? null;
        // Agents fill an unused video field with empty data; that is no video, not a video beside images.
        if (
            is_array($videoUpload)
            && ($videoUpload['data'] ?? null) === ''
            && ($videoUpload['path'] ?? null) === null
        ) {
            $videoUpload = null;
        }
        $mode = $data['mode'] ?? (($data['scheduledAt'] ?? null) !== null ? 'schedule' : 'now');
        if (
            !is_string($requestId)
            || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $requestId) !== 1
        ) {
            throw Failure::invalid('A requestId UUID is required.');
        }
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > 3000) {
            throw Failure::invalid('Post text must contain at most 3,000 characters.');
        }
        $group = $data['group'] ?? null;
        if ($group !== null && (!is_string($group) || preg_match(self::GROUP_NAME, $group) !== 1)) {
            throw Failure::invalid('Name the group in lowercase letters, numbers and hyphens.');
        }
        $destinations = self::destinations($data);
        if ($destinations === [] && $group === null) {
            throw Failure::invalid('Select at least one destination.');
        }
        $sites = Platforms::sites($destinations);
        if (!in_array($mode, self::MODES, true)) {
            throw Failure::invalid('The mode must be now, draft, or schedule.');
        }
        $scheduledAt = self::scheduledAt($mode, $data['scheduledAt'] ?? null);
        if (!is_array($uploads) || !array_is_list($uploads)) {
            throw Failure::invalid('Send the images as a list.');
        }
        // A site that takes only a video says so before any count of images.
        if ($videoUpload === null) {
            self::needsVideo($sites);
        }
        self::titleFor($sites, $text);
        // Until a group is expanded its sites are unknown; their own limits are checked then.
        self::sitesTake($sites, count($uploads), null);
        if ($videoUpload !== null && !is_array($videoUpload)) {
            throw Failure::invalid('The video must be an object.');
        }
        if ($videoUpload !== null && $uploads !== []) {
            throw Failure::invalid('Attach images or one video, not both.');
        }
        if (trim($text) === '' && $uploads === [] && $videoUpload === null) {
            throw Failure::invalid('Write something or attach an image or a video.');
        }
        // Destinations are checked before the bytes are read, so a refused video costs nothing.
        if ($videoUpload !== null) {
            self::takeVideos($sites);
        }
        $images = [];
        foreach ($uploads as $upload) {
            if (!is_array($upload)) {
                throw Failure::invalid('Each image must be an object.');
            }
            $images[] = self::image($read($upload, 'image'), $upload, count($images) + 1);
        }
        $video = $videoUpload === null ? null : self::video($read, $videoUpload);
        self::sitesTake($sites, count($images), $video);
        sort($destinations);
        return new self(
            $requestId,
            $text,
            $destinations,
            $images,
            self::fingerprint($text, $destinations, $images, $video),
            $mode,
            $scheduledAt,
            $video,
            $group,
        );
    }

    /**
     * Where the post goes, as accounts or platforms lists it: accounts' IDs or bare sites, at most one per site. None
     * leaves it to a group.
     *
     * @return list<string>
     */
    private static function destinations(array $data): array
    {
        if (array_key_exists('accounts', $data) && array_key_exists('platforms', $data)) {
            throw Failure::invalid('Send the destinations as accounts or as platforms, not both.');
        }
        $destinations = $data['accounts'] ?? $data['platforms'] ?? [];
        if (!is_array($destinations) || !array_is_list($destinations)) {
            throw Failure::invalid('Select at least one destination.');
        }
        $normalized = [];
        foreach ($destinations as $destination) {
            if (!is_string($destination)) {
                throw Failure::invalid('Unknown publishing destination.');
            }
            // Sites and handles are named in any case.
            $destination = strtolower($destination);
            $site = Platforms::site($destination);
            $account = $destination === $site
                ? $site
                : Platforms::account($site, substr($destination, strlen($site) + 1));
            if (!in_array($account, Platforms::IDS, true) && !Platforms::isAccount($account)) {
                throw Failure::invalid(
                    'Unknown publishing destination. Name a site, such as x, or an account, such as x:yourname.',
                );
            }
            $normalized[] = $account;
        }
        if (count(array_unique(Platforms::sites($normalized))) !== count($normalized)) {
            throw Failure::invalid('Choose one account per site: a post goes to each site once.');
        }
        return $normalized;
    }

    /**
     * Checks these sites take this many images, or this video. No sites, while a group is not expanded, take any.
     *
     * @param list<string> $sites
     */
    private static function sitesTake(array $sites, int $images, ?VideoAttachment $video): void
    {
        $limit = $sites === [] ? self::MAX_IMAGES : Platforms::maxImages($sites);
        if ($images > $limit) {
            throw Failure::invalid('These destinations allow at most ' . $limit . ' images.');
        }
        if ($video === null || $sites === []) {
            return;
        }
        $seconds = self::takeVideos($sites);
        $bytes = Platforms::videoBytes($sites);
        if (strlen($video->bytes) > $bytes) {
            throw Failure::invalid(
                'These destinations take videos up to '
                . intdiv($bytes, 1_048_576)
                . ' MiB; this one is '
                . round(strlen($video->bytes) / 1_048_576, 1)
                . ' MiB.',
            );
        }
        $shortest = max([
            0,
            ...array_map(static fn(string $site): int => Platforms::VIDEO_MIN_SECONDS[$site] ?? 0, $sites),
        ]);
        if ($video->milliseconds < ($shortest * 1000)) {
            throw Failure::invalid(
                'These destinations take videos of at least ' . self::clock($shortest) . '; this one is shorter.',
            );
        }
        if ($video->milliseconds > ($seconds * 1000)) {
            throw Failure::invalid(
                'These destinations take videos up to '
                . self::clock($seconds)
                . '; this one runs '
                . self::clock(intdiv($video->milliseconds + 999, 1000))
                . '.',
            );
        }
    }

    /**
     * Refuses a post to YouTube whose first line, the video's title, or the rest, its description, YouTube would refuse.
     *
     * @param list<string> $sites
     */
    private static function titleFor(array $sites, string $text): void
    {
        if (!in_array('youtube', $sites, true)) {
            return;
        }
        $problem = YouTubePublisher::problem(...YouTubePublisher::split($text));
        if ($problem !== null) {
            throw Failure::invalid($problem);
        }
    }

    /**
     * Refuses a post without a video when one of these sites takes only a video.
     *
     * @param list<string> $sites
     */
    private static function needsVideo(array $sites): void
    {
        $only = array_values(array_unique(array_intersect($sites, Platforms::VIDEO_ONLY)));
        if ($only !== []) {
            throw Failure::invalid(
                implode(', ', array_map(static fn(string $site): string => Platforms::LABELS[$site], $only))
                . ' takes only one video, with no images. Attach a video or remove '
                . implode(', ', array_map(static fn(string $site): string => Platforms::LABELS[$site], $only))
                . ' from the destinations.',
            );
        }
    }

    /**
     * The longest video all these sites take, refusing when one of them takes none.
     *
     * @param list<string> $sites
     */
    private static function takeVideos(array $sites): int
    {
        if ($sites === []) {
            return PHP_INT_MAX;
        }
        $seconds = Platforms::videoSeconds($sites);
        if ($seconds === null) {
            $without = array_unique(array_filter(
                $sites,
                static fn(string $site): bool => !array_key_exists($site, Platforms::VIDEO_SECONDS),
            ));
            throw Failure::invalid(
                implode(', ', array_map(static fn(string $site): string => Platforms::LABELS[$site], $without))
                    . ' cannot take videos from Postslop yet. Remove the video or those destinations.',
            );
        }
        return $seconds;
    }

    /**
     * @param list<string> $destinations Sorted.
     * @param list<ImageAttachment> $images
     */
    private static function fingerprint(
        string $text,
        array $destinations,
        array $images,
        ?VideoAttachment $video,
    ): string {
        $parts = [
            $text,
            $destinations,
            array_map(static fn(ImageAttachment $image): array => [
                hash('sha256', $image->bytes),
                $image->alt,
            ], $images),
        ];
        // Only a post with a video gains this part, so posts saved before videos keep their fingerprints.
        if ($video !== null) {
            $parts[] = ['video', hash('sha256', $video->bytes), $video->alt];
        }
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    /**
     * @param \Closure(array, string): string $read
     */
    private static function video(\Closure $read, array $upload): VideoAttachment
    {
        $bytes = $read($upload, 'video');
        $alt = $upload['alt'] ?? '';
        if ($bytes === '' || strlen($bytes) > self::MAX_VIDEO_FILE_BYTES) {
            throw Failure::invalid('The video data is invalid or exceeds 100 MiB.');
        }
        if (!is_string($alt) || mb_strlen($alt) > 1000) {
            throw Failure::invalid('Video descriptions must contain at most 1,000 characters.');
        }
        $mime = new \finfo(FILEINFO_MIME_TYPE)->buffer($bytes);
        if (!array_key_exists($mime, self::VIDEO_TYPES)) {
            throw Failure::invalid('Attach an MP4 or MOV video.');
        }
        if (($upload['mimeType'] ?? $mime) !== $mime) {
            throw Failure::invalid('The video type does not match its contents.');
        }
        $info = VideoFile::inspect($bytes);
        if ($info === null) {
            throw Failure::invalid('Postslop could not read the video track. Export the video again as MP4.');
        }
        return new VideoAttachment(
            'postslop-video.' . self::VIDEO_TYPES[$mime],
            $mime,
            $bytes,
            $alt,
            $info['width'],
            $info['height'],
            $info['milliseconds'],
        );
    }

    private static function clock(int $seconds): string
    {
        return intdiv($seconds, 60) . ':' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    private static function image(string $bytes, array $upload, int $number): ImageAttachment
    {
        $alt = $upload['alt'] ?? '';
        if ($bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw Failure::invalid('The image data is invalid or exceeds 5 MiB.');
        }
        if (!is_string($alt) || mb_strlen($alt) > 1000) {
            throw Failure::invalid('Image descriptions must contain at most 1,000 characters.');
        }
        // File signatures are checked before asking the decoder to inspect dimensions.
        $mime = new \finfo(FILEINFO_MIME_TYPE)->buffer($bytes);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!array_key_exists($mime, $extensions)) {
            throw Failure::invalid('Attach a JPEG, PNG, or WebP image.');
        }
        // Malformed image data emits a PHP warning; the false result becomes a refusal below.
        // @mago-expect lint:no-error-control-operator
        $dimensions = @getimagesizefromstring($bytes);
        if (
            $dimensions === false
            || $dimensions[0] < 1
            || $dimensions[1] < 1
            || ($dimensions[0] * $dimensions[1]) > 40_000_000
        ) {
            throw Failure::invalid('The image is invalid or larger than 40 megapixels.');
        }
        if (($upload['mimeType'] ?? $mime) !== $mime) {
            throw Failure::invalid('The image type does not match its contents.');
        }
        $filename = 'postslop-' . $number . '.' . $extensions[$mime];
        return new ImageAttachment($filename, $mime, $bytes, $alt, $dimensions[0], $dimensions[1]);
    }

    private static function scheduledAt(string $mode, mixed $value): ?\DateTimeImmutable
    {
        if ($mode !== 'schedule') {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw Failure::invalid('Give a time to schedule the post for.');
        }
        try {
            $time = new \DateTimeImmutable($value)->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw Failure::invalid('The scheduled time is not a date and time.');
        }
        if ($time->getTimestamp() < (time() - 60)) {
            throw Failure::invalid('The scheduled time has already passed.');
        }
        return $time;
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
