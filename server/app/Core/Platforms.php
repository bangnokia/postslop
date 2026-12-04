<?php

declare(strict_types=1);

namespace App\Core;

final class Platforms
{
    public const array IDS = ['x', 'bluesky', 'dev-null', 'linkedin', 'threads'];

    public const array LABELS = [
        'x' => 'X',
        'bluesky' => 'Bluesky',
        'dev-null' => 'dev-null.sh',
        'linkedin' => 'LinkedIn',
        'threads' => 'Threads',
    ];

    // Clients count characters with these; each publisher still enforces its site's own rule.
    public const array TEXT_LIMITS = [
        'x' => 280,
        'bluesky' => 300,
        'dev-null' => 4000,
        'linkedin' => 3000,
        'threads' => 500,
    ];

    // The largest image each site takes: its bytes, and where the site has one, its longest side or its pixel count.
    // Postslop shrinks a larger image to fit when it is sent (see ImageFit). The sources are in docs/api.md.
    public const array IMAGE_LIMITS = [
        'x' => ['bytes' => 5_000_000],
        'bluesky' => ['bytes' => 2_000_000],
        'dev-null' => ['bytes' => 10_485_760, 'side' => 6000],
        'linkedin' => ['bytes' => 5_000_000, 'pixels' => 36_152_319],
        'threads' => ['bytes' => 8_000_000],
    ];

    // The longest video each site takes from Postslop, in seconds. A site without an entry takes no videos yet.
    public const array VIDEO_SECONDS = [
        'x' => 140,
        'bluesky' => 180,
        'linkedin' => 600,
        'threads' => 300,
    ];

    // The shortest video a site takes, in seconds, where it has a minimum.
    public const array VIDEO_MIN_SECONDS = ['linkedin' => 3];

    /**
     * The longest video all of these sites take, or null when one of them takes no videos.
     *
     * @param list<string> $platforms
     */
    public static function videoSeconds(array $platforms): ?int
    {
        $limits = [];
        foreach ($platforms as $platform) {
            if (!array_key_exists($platform, self::VIDEO_SECONDS)) {
                return null;
            }
            $limits[] = self::VIDEO_SECONDS[$platform];
        }
        return $limits === [] ? null : min($limits);
    }

    public static function maxImages(array $platforms): int
    {
        return in_array('dev-null', $platforms, true) ? 3 : 4;
    }

    /**
     * An account's ID: its site and its handle, in lowercase, such as x:bangnokia. A site may hold several accounts.
     */
    public static function account(string $site, string $handle): string
    {
        return $site . ':' . strtolower(ltrim($handle, '@'));
    }

    /** Whether this is an account's ID, as account() makes it. */
    public static function isAccount(string $value): bool
    {
        [$site, $handle] = [...explode(':', $value, 2), ''];
        // A handle of only dots could name a parent folder where an account keeps files.
        return (
            in_array($site, self::IDS, true)
            && preg_match('/^[a-z0-9._-]{1,100}$/D', $handle) === 1
            && preg_match('/[a-z0-9]/', $handle) === 1
        );
    }

    /** The site of an account's ID, or of a bare site such as "x". */
    public static function site(string $destination): string
    {
        return explode(':', $destination, 2)[0];
    }

    /**
     * The sites of these destinations, each an account's ID or a bare site, in their order.
     *
     * @param list<string> $destinations
     * @return list<string>
     */
    public static function sites(array $destinations): array
    {
        return array_map(self::site(...), $destinations);
    }
}
