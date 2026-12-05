<?php

declare(strict_types=1);

return [
    'sessions_file' => env('POSTSLOP_SESSIONS_FILE', storage_path('sessions.json')),
    'lock_file' => env('POSTSLOP_LOCK_FILE', storage_path('publishing.lock')),
    'media_path' => env('POSTSLOP_MEDIA_PATH', storage_path('media')),
    // The access token, the web client's password; see AccessToken.
    'token' => (string) env('POSTSLOP_TOKEN', ''),
    'x_transport' => env('POSTSLOP_X_TRANSPORT', 'browser'),
    'node_binary' => env(
        'POSTSLOP_NODE_BINARY',
        is_executable('/opt/homebrew/bin/node') ? '/opt/homebrew/bin/node' : 'node',
    ),
    'x_browser_worker' => dirname(__DIR__) . '/browser-worker/x-worker.mjs',
    'x_browser_profile' => env('POSTSLOP_X_BROWSER_PROFILE', storage_path('browser/x')),
    'x_url' => env('POSTSLOP_X_URL', 'https://x.com'),
    'x_bundle_url' => env('POSTSLOP_X_BUNDLE_URL', ''),
    'x_upload_url' => env('POSTSLOP_X_UPLOAD_URL', 'https://upload.x.com'),
    'bluesky_url' => env('POSTSLOP_BLUESKY_URL', ''),
    // Bluesky's video service, which processes videos before they are posted.
    'bluesky_video_url' => env('POSTSLOP_BLUESKY_VIDEO_URL', 'https://video.bsky.app'),
    'dev_null_url' => env('POSTSLOP_DEV_NULL_URL', 'https://dev-null.sh'),
    'linkedin_url' => env('POSTSLOP_LINKEDIN_URL', 'https://www.linkedin.com'),
    'threads_url' => env('POSTSLOP_THREADS_URL', 'https://www.threads.com'),
    'instagram_url' => env('POSTSLOP_INSTAGRAM_URL', 'https://www.instagram.com'),
    // YouTube runs in its own background browser worker, with a private profile per channel.
    'youtube_browser_worker' => dirname(__DIR__) . '/browser-worker/youtube-worker.mjs',
    'youtube_browser_profile' => env('POSTSLOP_YOUTUBE_BROWSER_PROFILE', storage_path('browser/youtube')),
    // Instagram's upload service, which takes a Reel's video before it is posted.
    'instagram_upload_url' => env('POSTSLOP_INSTAGRAM_UPLOAD_URL', 'https://i.instagram.com'),
];
