<?php

declare(strict_types=1);

namespace App;

use App\Core\Publishing;
use App\Jobs\PublishDuePosts;
use App\Social\BlueskyPublisher;
use App\Social\DevNullPublisher;
use App\Social\InstagramPublisher;
use App\Social\LinkedInPublisher;
use App\Social\Publisher;
use App\Social\SessionStore;
use App\Social\ThreadsPublisher;
use App\Social\XBrowserPublisher;
use App\Social\XPublisher;
use App\Social\YouTubePublisher;
use Crab\Contracts\Cache\Cache;
use Crab\Contracts\Container\Container;
use Crab\Contracts\Database\Database;
use Crab\Contracts\HttpClient\Client;
use Crab\Contracts\Plugin;
use Crab\Contracts\Queue\Queue;
use Crab\Contracts\Schedule\Schedule;

/**
 * Where the application's own services are bound.
 */
final class Setup implements Plugin
{
    public function register(Container $container): void
    {
        $container->singleton(
            AccessToken::class,
            static fn(): AccessToken => new AccessToken(config('postslop.token')),
        );
        $container->singleton(
            SessionStore::class,
            static fn(): SessionStore => new SessionStore(config('postslop.sessions_file')),
        );
        $container->singleton(Publishing::class, static function (Container $container): Publishing {
            $http = $container->get(Client::class);
            $sessions = $container->get(SessionStore::class);
            $x = match (config('postslop.x_transport')) {
                'browser' => static fn(string $account): Publisher => new XBrowserPublisher(
                    $sessions,
                    $account,
                    config('postslop.node_binary'),
                    config('postslop.x_browser_worker'),
                    config('postslop.x_browser_profile'),
                    baseUrl: config('postslop.x_url'),
                ),
                'http' => static fn(string $account): Publisher => new XPublisher($http, $sessions, $account),
                default => throw new \LogicException('POSTSLOP_X_TRANSPORT must be browser or http.'),
            };
            // Each site makes a publisher for one of its accounts when that account is checked or sent from.
            return new Publishing(
                [
                    'x' => $x,
                    'bluesky' => static fn(string $account): Publisher => new BlueskyPublisher(
                        $http,
                        $sessions,
                        $account,
                    ),
                    'dev-null' => static fn(string $account): Publisher => new DevNullPublisher(
                        $http,
                        $sessions,
                        $account,
                    ),
                    'linkedin' => static fn(string $account): Publisher => new LinkedInPublisher(
                        $http,
                        $sessions,
                        $account,
                    ),
                    'instagram' => static fn(string $account): Publisher => new InstagramPublisher(
                        $http,
                        $sessions,
                        $account,
                    ),
                    'youtube' => static fn(string $account): Publisher => new YouTubePublisher(
                        $sessions,
                        $account,
                        config('postslop.node_binary'),
                        config('postslop.youtube_browser_worker'),
                        config('postslop.youtube_browser_profile'),
                    ),
                    'threads' => static fn(string $account): Publisher => new ThreadsPublisher(
                        $http,
                        $sessions,
                        $account,
                    ),
                ],
                $container->get(Database::class),
                $container->get(Cache::class),
                $container->get(Queue::class),
                config('postslop.lock_file'),
                config('postslop.media_path'),
                $sessions,
                [
                    'x' => static fn(string $account): string => XBrowserPublisher::profile(
                        config('postslop.x_browser_profile'),
                        $account,
                    ),
                    'youtube' => static fn(string $account): string => YouTubePublisher::profile(
                        config('postslop.youtube_browser_profile'),
                        $account,
                    ),
                ],
            );
        });
        // `start` runs the schedule and the queue beside HTTP, as app.php lists their plugins.
        $container->get(Schedule::class)->job(PublishDuePosts::class);
    }
}
