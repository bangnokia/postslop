<?php

declare(strict_types=1);

namespace App\Core;

use App\Jobs\CheckAccount;
use App\Jobs\PublishDelivery;
use App\PrivateFiles;
use App\Social\ImageAttachment;
use App\Social\Publisher;
use App\Social\SessionStore;
use App\Social\VideoAttachment;
use Crab\Contracts\Cache\Cache;
use Crab\Contracts\Database\Connection;
use Crab\Contracts\Database\Database;
use Crab\Contracts\Queue\Queue;
use Crab\Database\DatabaseException;

/**
 * Posts and their deliveries. Every front door, the CLI and the HTTP API,
 * goes through here, so the rules against publishing twice live in one place.
 */
// Keep durable before/after side-effect writes together so retry behavior is visible.
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods
final readonly class Publishing
{
    private const string ACCOUNTS = 'postslop.accounts';
    // An account's last check, kept to show while the next one runs.
    private const string CHECKED = 'postslop.checked';
    private const int CHECKED_SECONDS = 30 * 86400;
    // A listing that answers at once shows a check this recent instead of queuing another: checks on one site run
    // one after another, and a round of slow ones takes longer than the 30 seconds a waiting caller trusts.
    private const int RECENT_SECONDS = 600;
    // Marks a check waiting on, or running in, its site's queue. A check that never ran is forgotten after this.
    private const string CHECKING = 'postslop.checking';
    private const int CHECKING_SECONDS = 300;
    private const array EDITABLE = ['draft', 'scheduled'];
    // A delivery waiting longer than this was never picked up, so it is failed: nothing was sent.
    private const int STALE_SECONDS = 900;
    private const array EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
    ];

    /**
     * @param array<string, \Closure(string): Publisher> $publishers Each site's publisher for one of its accounts,
     *     by the account's ID.
     * @param array<string, \Closure(string): string> $localData The folder an account of a site keeps besides its
     *     session, such as an X account's browser profile, removed with it.
     */
    // The core is built once, from every service it uses.
    // @mago-expect lint:excessive-parameter-list
    public function __construct(
        private array $publishers,
        private Database $db,
        private Cache $cache,
        private Queue $queue,
        private string $lockFile,
        private string $mediaDirectory,
        private SessionStore $sessions,
        private array $localData = [],
    ) {}

    /**
     * Checks every session again instead of answering from the last 30 seconds.
     */
    public function refreshAccounts(): array
    {
        foreach ($this->sessions->ids() as $account) {
            $this->cache->delete(self::cacheKey($account));
        }
        return $this->accounts();
    }

    /** Checks only this account's session, even when no other account has been cached. */
    public function refreshAccount(string $account): array
    {
        $account = $this->accountId($account);
        $this->cache->delete(self::cacheKey($account));
        return $this->account($account);
    }

    /**
     * Every account and its status; each site with its limits; and the groups. A site also carries the status of its
     * most recently imported account, as clients written when a site held one account read it.
     */
    public function accounts(): array
    {
        return $this->listing(array_map($this->account(...), $this->checkable()));
    }

    /**
     * As accounts(), without waiting on any site, for a caller that must answer at once, such as the HTTP API. An
     * account not checked in the last 30 seconds, or every account with $refresh, is checked on its site's queue;
     * meanwhile it says checking, with its last check, if any. Ask again for the result.
     *
     * Without $refresh, an account checked in the last ten minutes is not checked again.
     */
    public function accountsQueued(bool $refresh = false): array
    {
        return $this->listing(array_map(fn(string $id): array => $this->accountQueued(
            $id,
            $refresh,
        ), $this->checkable()));
    }

    /**
     * As refreshAccount(), on the account's site's queue: answers at once with the account checking.
     */
    public function checkQueued(string $account): array
    {
        return $this->accountQueued($this->accountId($account), true);
    }

    /**
     * Checks one account again, as its site's queue runs CheckAccount, and stops it saying checking. An account
     * removed meanwhile is not checked.
     */
    public function checkAccount(string $account): void
    {
        try {
            if (in_array($account, $this->sessions->ids(), true)) {
                $this->cache->delete(self::cacheKey($account));
                $this->account($account);
            }
        } finally {
            $this->cache->delete(self::checkingKey($account));
        }
    }

    /** @return list<string> */
    private function checkable(): array
    {
        return array_values(array_filter($this->sessions->ids(), fn(string $id): bool => array_key_exists(
            Platforms::site($id),
            $this->publishers,
        )));
    }

    private function accountQueued(string $id, bool $refresh): array
    {
        $summary = $this->sessions->summary($id);
        // An account without a session, or turned off, is not checked, so it is known at once.
        if (!$summary['connected'] || !$summary['enabled']) {
            return [...$this->account($id), 'checking' => false];
        }
        $last = $this->cache->get(self::checkedKey($id));
        $last = is_array($last)
            ? [
                ...$last,
                'enabled' => $summary['enabled'],
                'connected' => $summary['connected'],
                'importedAt' => $summary['importedAt'],
                'source' => $summary['source'],
            ] : null;
        if (!$this->cache->has(self::checkingKey($id))) {
            $checkedAt = strtotime((string) ($last['checkedAt'] ?? ''));
            if (!$refresh && $last !== null && $checkedAt !== false && $checkedAt > (time() - self::RECENT_SECONDS)) {
                return [...$last, 'checking' => false];
            }
            // Of several callers at once, one hands the check to the queue.
            if ($this->cache->add(self::checkingKey($id), true, self::CHECKING_SECONDS)) {
                $this->queue->on(Platforms::site($id))->push(CheckAccount::class, account: $id);
            }
        }
        if ($last !== null) {
            return [...$last, 'checking' => true];
        }
        $site = Platforms::site($id);
        return [
            'id' => $id,
            'platform' => $site,
            'label' => Platforms::LABELS[$site],
            'available' => false,
            'handle' => $summary['handle'],
            'reason' => 'Checking this session…',
            'enabled' => $summary['enabled'],
            'connected' => $summary['connected'],
            'importedAt' => $summary['importedAt'],
            'source' => $summary['source'],
            'checkedAt' => null,
            ...self::limits($site),
            'checking' => true,
        ];
    }

    /** @param list<array> $accounts */
    private function listing(array $accounts): array
    {
        return [
            'accounts' => $accounts,
            'platforms' => array_map(static fn(string $site): array => self::site(
                $site,
                $accounts,
            ), array_keys($this->publishers)),
            'groups' => $this->groups(),
            'limits' => [
                'maxImages' => PostRequest::MAX_IMAGES,
                'maxImageBytes' => PostRequest::MAX_IMAGE_BYTES,
                'maxVideoBytes' => PostRequest::MAX_VIDEO_BYTES,
            ],
            'publishingEnabled' => true,
        ];
    }

    private function account(string $id): array
    {
        // A command line run is its own process, so the check is shared through the cache.
        return $this->cache->remember(self::cacheKey($id), 30, function () use ($id): array {
            $site = Platforms::site($id);
            $publisher = $this->publishers[$site] ?? throw Failure::notFound('This account is not supported.');
            $account = $this->sessions->summary($id);
            $identity = ['id' => $id, 'platform' => $site, 'label' => Platforms::LABELS[$site]];
            $extra = [
                'enabled' => $account['enabled'],
                'connected' => $account['connected'],
                'importedAt' => $account['importedAt'],
                'source' => $account['source'],
                'checkedAt' => null,
                ...self::limits($site),
            ];
            // An account without a session, or turned off, is not checked: it is not used as it is.
            if (!$account['connected'] || !$account['enabled']) {
                return [
                    ...$identity,
                    'available' => false,
                    'handle' => $account['handle'],
                    'reason' => $account['connected']
                        ? 'Turned off in Postslop.'
                        : 'Not connected. Run: postslop setup ' . $site,
                    ...$extra,
                ];
            }
            try {
                $status = $publisher($id)->status();
            } catch (\Throwable) {
                $status = [
                    'available' => false,
                    'reason' => 'Could not verify this session. Reimport it and try again.',
                ];
            }
            // A session that cannot sign in still shows the handle it was imported for.
            $status['handle'] = is_string($status['handle'] ?? null)
                ? ltrim($status['handle'], '@')
                : $account['handle'];
            $checked = [...$status, ...$identity, ...$extra, 'checkedAt' => self::now()];
            $this->cache->set(self::checkedKey($id), $checked, self::CHECKED_SECONDS);
            return $checked;
        });
    }

    /**
     * A site: its limits, its accounts, and the status of the one imported last, or why it has none.
     *
     * @param list<array> $accounts
     */
    private static function site(string $site, array $accounts): array
    {
        $own = array_values(array_filter($accounts, static fn(array $account): bool => $account['platform'] === $site));
        usort($own, static fn(array $a, array $b): int => strcmp((string) $b['importedAt'], (string) $a['importedAt']));
        return [
            ...(
                $own[0] ?? [
                    'available' => false,
                    'handle' => null,
                    'reason' => 'Not connected. Run: postslop setup ' . $site,
                    'enabled' => true,
                    'connected' => false,
                    'importedAt' => null,
                    'source' => null,
                    'checkedAt' => null,
                ]
            ),
            'id' => $site,
            'label' => Platforms::LABELS[$site],
            'accounts' => array_column($own, 'id'),
            ...self::limits($site),
        ];
    }

    /** @return array{maxImages: int, textLimit: ?int, maxVideoSeconds: ?int, maxVideoBytes: int} */
    private static function limits(string $site): array
    {
        return [
            'maxImages' => Platforms::maxImages([$site]),
            'textLimit' => Platforms::TEXT_LIMITS[$site] ?? null,
            // Null when the site takes no videos from Postslop.
            'maxVideoSeconds' => Platforms::VIDEO_SECONDS[$site] ?? null,
            // A video larger than the API's maxVideoBytes reaches a site that takes it only from the command line.
            'maxVideoBytes' => Platforms::videoBytes([$site]),
        ];
    }

    /**
     * The accounts a post goes to when none are named: every account with a saved session that is turned on, while no
     * site has more than one. Nothing remote is checked, so it is quick.
     *
     * @return list<string>
     */
    public function defaultAccounts(): array
    {
        $ids = array_values(array_filter($this->sessions->ids(), function (string $id): bool {
            $account = $this->sessions->summary($id);
            return $account['connected']
            && $account['enabled']
            // A site that takes only a video is named, never assumed.
            && !in_array(Platforms::site($id), Platforms::VIDEO_ONLY, true);
        }));
        $sites = Platforms::sites($ids);
        $shared = array_unique(array_diff_assoc($sites, array_unique($sites)));
        if ($shared !== []) {
            throw Failure::invalid(
                'You have several '
                . implode(' and ', array_map(static fn(string $site): string => Platforms::LABELS[$site], $shared))
                . ' accounts. Name the accounts, such as '
                . implode(', ', array_filter($ids, static fn(string $id): bool => in_array(
                    Platforms::site($id),
                    $shared,
                    true,
                )))
                . ', or a group.',
            );
        }
        return $ids;
    }

    /**
     * Turns an account on or off. A turned-off account keeps its session, is left out of the composer, and any post
     * still addressed to it fails for that site without sending anything. Without $wait, answers as
     * accountsQueued() does.
     */
    public function setEnabled(string $account, bool $enabled, bool $wait = true): array
    {
        $account = $this->accountId($account);
        $this->sessions->setEnabled($account, $enabled);
        return $this->changed($account, $wait);
    }

    /**
     * Forgets an account: its session, its place in any group, and anything it kept on disk. Its posts stay in the
     * history. Without $wait, answers as accountsQueued() does.
     */
    public function removeAccount(string $account, bool $wait = true): array
    {
        $account = $this->accountId($account);
        $this->sessions->remove($account);
        $this->db->transaction(static function (Connection $tx) use ($account): void {
            foreach ($tx->table('account_groups')->get() as $group) {
                $members = json_decode($group['accounts'], true, flags: JSON_THROW_ON_ERROR);
                if (in_array($account, $members, true)) {
                    $tx
                        ->table('account_groups')
                        ->where('name', $group['name'])
                        ->update([
                            'accounts' => self::encode(array_values(array_diff($members, [$account]))),
                            'updated_at' => self::now(),
                        ]);
                }
            }
        });
        $folder = ($this->localData[Platforms::site($account)] ?? null)?->__invoke($account);
        if ($folder !== null) {
            self::removeTree($folder);
        }
        return $this->changed($account, $wait);
    }

    /**
     * Saves one account's handle and browser session, as `postslop setup` imports it or as another machine sends
     * it, beside the site's other accounts, then checks it signs in as that handle. Without $wait, the check runs
     * on the site's queue, and this answers as accountsQueued() does.
     */
    public function importAccount(
        string $platform,
        mixed $handle,
        mixed $session,
        string $source,
        bool $wait = true,
    ): array {
        self::platform($platform);
        $handle = is_string($handle) ? ltrim(trim($handle), '@') : '';
        if (
            preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $handle) !== 1
            || !Platforms::isAccount(Platforms::account($platform, $handle))
        ) {
            throw Failure::invalid('Give the account’s handle: letters, numbers, dots, underscores or hyphens.');
        }
        if (
            !is_array($session)
            || !array_is_list($session['cookies'] ?? null)
            || !array_is_list($session['origins'] ?? [])
        ) {
            throw Failure::invalid(
                'The session must hold the browser’s cookies and origins, as postslop setup reads them.',
            );
        }
        $userAgent = $session['userAgent'] ?? null;
        $this->importSessions(
            [
                $platform => [
                    'handle' => $handle,
                    'session' => [
                        'cookies' => $session['cookies'],
                        'origins' => $session['origins'] ?? [],
                        // The browser's own User-Agent, for a site that checks a session comes from the same browser.
                        ...(
                            is_string($userAgent) && preg_match('/^[\x20-\x7E]{1,300}$/D', $userAgent) === 1
                                ? ['userAgent' => $userAgent]
                                : []
                        ),
                    ],
                ],
            ],
            $source,
        );
        return $this->changed(Platforms::account($platform, $handle), $wait);
    }

    /**
     * The accounts after one of them changed: every account checked again, or, without $wait, that account checked
     * on its site's queue, with its earlier checks forgotten, and the others as accountsQueued() gives them.
     */
    private function changed(string $account, bool $wait): array
    {
        if ($wait) {
            return $this->refreshAccounts();
        }
        // A check already on the queue may read the session as it was, so another one is queued.
        $this->cache->delete(self::cacheKey($account));
        $this->cache->delete(self::checkedKey($account));
        $this->cache->delete(self::checkingKey($account));
        return $this->accountsQueued();
    }

    /**
     * Saves the accounts signed in on these sites, as postslop setup reads them, beside each site's other accounts.
     * Posts written while a site held one account may name only the site; before it can gain another, they are
     * made to name that account, which they were sent or will be sent from, so nothing is left to guess.
     *
     * @param array<string, array{handle: string, session: array}> $imported Keyed by site.
     * @return list<string> The imported accounts' IDs.
     */
    public function importSessions(array $imported, string $source): array
    {
        $ids = $this->sessions->ids();
        foreach (array_keys($imported) as $site) {
            $own = array_values(array_filter($ids, static fn(string $id): bool => Platforms::site($id) === $site));
            if (count($own) === 1) {
                $this->pin((string) $site, $own[0]);
            }
        }
        return $this->sessions->import($imported, $source);
    }

    /** Makes every post that names only this site name this account instead. */
    private function pin(string $site, string $account): void
    {
        $this->db->transaction(static function (Connection $tx) use ($site, $account): void {
            $rows = $tx
                ->table('posts')
                ->whereRaw('EXISTS (SELECT 1 FROM json_each(posts.platforms) WHERE json_each.value = ?)', [$site])
                ->get();
            foreach ($rows as $row) {
                $destinations = json_decode($row['platforms'], true, flags: JSON_THROW_ON_ERROR);
                $tx
                    ->table('posts')
                    ->where('id', $row['id'])
                    ->update(['platforms' => self::encode(array_map(
                        static fn(string $destination): string => $destination === $site ? $account : $destination,
                        $destinations,
                    ))]);
            }
        });
    }

    /**
     * The ID of the account a caller names: its ID, or a bare site that holds only that account.
     */
    private function accountId(string $name): string
    {
        $name = strtolower($name);
        $ids = $this->sessions->ids();
        if (in_array($name, Platforms::IDS, true)) {
            $own = array_values(array_filter($ids, static fn(string $id): bool => Platforms::site($id) === $name));
            if (count($own) > 1) {
                throw Failure::invalid(
                    'There are '
                    . count($own)
                    . ' '
                    . Platforms::LABELS[$name]
                    . ' accounts. Name one: '
                    . implode(', ', $own)
                    . '.',
                );
            }
            return $own[0] ?? throw Failure::notFound(
                'There is no ' . Platforms::LABELS[$name] . ' account. Run: postslop setup ' . $name,
            );
        }
        $site = Platforms::site($name);
        $id = str_contains($name, ':') ? Platforms::account($site, substr($name, strlen($site) + 1)) : $name;
        if (!in_array($id, $ids, true)) {
            throw Failure::notFound(
                'There is no ' . $name . ' account. Name a site, such as x, or an account, such as x:yourname.',
            );
        }
        return $id;
    }

    /**
     * @return list<array{name: string, accounts: list<string>}>
     */
    public function groups(): array
    {
        return array_map(static fn(array $row): array => [
            'name' => $row['name'],
            'accounts' => json_decode($row['accounts'], true, flags: JSON_THROW_ON_ERROR),
        ], $this->db->table('account_groups')->orderBy('name')->get());
    }

    /**
     * Creates a group or replaces its accounts. Like a post, a group holds at most one account per site.
     *
     * @param mixed $accounts Accounts' IDs, or bare sites that hold one account.
     * @return array{groups: list<array{name: string, accounts: list<string>}>}
     */
    public function saveGroup(string $name, mixed $accounts): array
    {
        if (preg_match(PostRequest::GROUP_NAME, $name) !== 1) {
            throw Failure::invalid('Name the group in lowercase letters, numbers and hyphens, up to 40 characters.');
        }
        if (
            !is_array($accounts)
            || !array_is_list($accounts)
            || $accounts === []
            || count($accounts) > count(Platforms::IDS)
            || array_filter($accounts, is_string(...)) !== $accounts
        ) {
            throw Failure::invalid('Give the group at least one account, such as x:yourname.');
        }
        $ids = array_values(array_unique(array_map($this->accountId(...), $accounts)));
        $sites = Platforms::sites($ids);
        if (count(array_unique($sites)) !== count($sites)) {
            throw Failure::invalid('A group holds one account per site, as a post goes to each site once.');
        }
        $this->db->transaction(static function (Connection $tx) use ($name, $ids): void {
            $now = self::now();
            $saved = $tx->table('account_groups')->where('name', $name)->first() !== null;
            $saved
                ? $tx
                    ->table('account_groups')
                    ->where('name', $name)
                    ->update(['accounts' => self::encode($ids), 'updated_at' => $now])
                : $tx->table('account_groups')->insert([
                    'name' => $name,
                    'accounts' => self::encode($ids),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
        });
        return ['groups' => $this->groups()];
    }

    /**
     * Deletes a group. Its accounts and the posts sent to them stay.
     *
     * @return array{groups: list<array{name: string, accounts: list<string>}>}
     */
    public function removeGroup(string $name): array
    {
        if ($this->db->table('account_groups')->where('name', $name)->delete() === 0) {
            throw Failure::notFound('There is no group ' . $name . '.');
        }
        return ['groups' => $this->groups()];
    }

    /**
     * Where a post goes, as accounts' IDs: the group's accounts when only a group is named; a bare site becomes
     * the group's account there, or else the site's only account. A bare site without any account stays bare, so a
     * draft may be written before its account is imported; it is sent from the site's only account then.
     *
     * @param list<string> $taken The destinations of the post this request repeats: a bare site means its account
     *     there first.
     */
    public function resolve(PostRequest $request, array $taken = []): PostRequest
    {
        $group = null;
        if ($request->group !== null) {
            $row = $this->db
                ->table('account_groups')
                ->where('name', $request->group)
                ->first() ?? throw Failure::notFound('There is no group ' . $request->group . '.');
            $group = json_decode($row['accounts'], true, flags: JSON_THROW_ON_ERROR);
        }
        $ids = $this->sessions->ids();
        $resolved = [];
        foreach ($request->destinations === [] ? $group ?? [] : $request->destinations as $destination) {
            if (Platforms::isAccount($destination)) {
                if (!in_array($destination, $ids, true)) {
                    throw Failure::notFound(
                        'There is no ' . $destination . ' account. Import it with: postslop setup '
                            . Platforms::site($destination),
                    );
                }
                $resolved[] = $destination;
                continue;
            }
            $kept = array_values(array_filter(
                $taken,
                static fn(string $id): bool => Platforms::site($id) === $destination,
            ));
            if ($kept !== []) {
                $resolved[] = $kept[0];
                continue;
            }
            $label = Platforms::LABELS[$destination];
            $own = array_values(array_filter(
                $group ?? $ids,
                static fn(string $id): bool => Platforms::site($id) === $destination,
            ));
            if ($group !== null && $own === []) {
                throw Failure::invalid('The group ' . $request->group . ' has no ' . $label . ' account.');
            }
            if (count($own) > 1) {
                throw Failure::invalid(
                    'There are '
                    . count($own)
                    . ' '
                    . $label
                    . ' accounts. Name one, such as '
                    . implode(' or ', $own)
                    . ', or a group.',
                );
            }
            $resolved[] = $own[0] ?? $destination;
        }
        if ($resolved === []) {
            throw Failure::invalid('The group ' . $request->group . ' has no accounts.');
        }
        return $request->to($resolved);
    }

    /**
     * Saves the post as a draft, schedules it, or publishes it now. Repeating a
     * request ID returns what was recorded and never sends it again.
     */
    public function create(PostRequest $request): array
    {
        $existing = $this->row($request->requestId);
        // A post saved before a site could hold several accounts has the fingerprint of the sites it named. Otherwise
        // a repeat that names a site alone means the account the post took there, even if the site has gained another.
        if ($existing === null || !hash_equals($existing['fingerprint'], $request->fingerprint)) {
            $request = $this->resolve(
                $request,
                $existing === null ? [] : json_decode($existing['platforms'], true, flags: JSON_THROW_ON_ERROR),
            );
        }
        if ($existing !== null) {
            if (!hash_equals($existing['fingerprint'], $request->fingerprint)) {
                throw Failure::conflict('This requestId belongs to a different post.');
            }
            if ($request->mode === 'now' && in_array($existing['status'], self::EDITABLE, true)) {
                return $this->publish($request->requestId);
            }
            return $this->find($request->requestId);
        }
        try {
            $this->insert($request);
        } catch (DatabaseException $error) {
            // Another process created this request ID first; answer as for any repeat.
            if ($this->row($request->requestId) === null) {
                throw $error;
            }
            return $this->create($request);
        }
        return $request->mode === 'now' ? $this->publish($request->requestId) : $this->find($request->requestId);
    }

    private function insert(PostRequest $request): void
    {
        $this->db->transaction(function (Connection $tx) use ($request): void {
            $now = self::now();
            $tx->table('posts')->insert([
                'id' => $request->requestId,
                'text' => $request->text,
                'platforms' => json_encode($request->destinations, JSON_THROW_ON_ERROR),
                'fingerprint' => $request->fingerprint,
                'status' => $request->mode === 'schedule' ? 'scheduled' : 'draft',
                'scheduled_at' => $request->scheduledAt?->format('Y-m-d\TH:i:s\Z'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->storeMedia($tx, $request->requestId, $request->images, $request->video);
        });
    }

    /**
     * Replaces a draft's or scheduled post's content. Sent posts are history and stay as they were.
     */
    public function update(string $id, PostRequest $request): array
    {
        $request = $this->resolve($request);
        $this->editable($id);
        $this->db->transaction(function (Connection $tx) use ($id, $request): void {
            $changed = $tx
                ->table('posts')
                ->where('id', $id)
                ->whereIn('status', self::EDITABLE)
                ->update([
                    'text' => $request->text,
                    'platforms' => json_encode($request->destinations, JSON_THROW_ON_ERROR),
                    'fingerprint' => $request->fingerprint,
                    'status' => $request->mode === 'schedule' ? 'scheduled' : 'draft',
                    'scheduled_at' => $request->scheduledAt?->format('Y-m-d\TH:i:s\Z'),
                    'updated_at' => self::now(),
                ]);
            $this->stillEditable($changed);
            $this->removeImages($tx, $id);
            $this->storeMedia($tx, $id, $request->images, $request->video);
        });
        return $request->mode === 'now' ? $this->publish($id) : $this->find($id);
    }

    /**
     * As create(), except that a post to publish now is handed to the queue and answered at once as queued,
     * so a client never waits on the sites. Repeating the request still never sends it twice.
     */
    public function createQueued(PostRequest $request): array
    {
        return $request->mode === 'now'
            ? $this->queue($this->create($request->as('draft'))['id'])
            : $this->create($request);
    }

    /**
     * As update(), except that publishing now is handed to the queue, as in createQueued().
     */
    public function updateQueued(string $id, PostRequest $request): array
    {
        return $request->mode === 'now'
            ? $this->queue($this->update($id, $request->as('draft'))['id'])
            : $this->update($id, $request);
    }

    /**
     * Hands each destination of a draft or a scheduled post to its site's own queue, in one transaction, so every
     * job exists exactly when its delivery does. The sites then send at the same time, each one post after
     * another. A post already on its way is returned as it is.
     */
    public function queue(string $id): array
    {
        $this->db->transaction(function (Connection $tx) use ($id): void {
            foreach (self::claim($tx, $id) as $platform) {
                $this->queue->within($tx)->on($platform)->push(PublishDelivery::class, id: $id, platform: $platform);
            }
        });
        return $this->find($id);
    }

    /**
     * Schedules a draft, moves a scheduled post, or with null returns it to the drafts.
     */
    public function schedule(string $id, ?\DateTimeImmutable $at): array
    {
        $this->editable($id);
        if ($at !== null && $at->getTimestamp() < (time() - 60)) {
            throw Failure::invalid('The scheduled time has already passed.');
        }
        $changed = $this->db
            ->table('posts')
            ->where('id', $id)
            ->whereIn('status', self::EDITABLE)
            ->update([
                'status' => $at === null ? 'draft' : 'scheduled',
                'scheduled_at' => $at?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'updated_at' => self::now(),
            ]);
        $this->stillEditable($changed);
        return $this->find($id);
    }

    /**
     * Deletes a draft or a scheduled post. Sent posts stay in the history.
     */
    public function delete(string $id): void
    {
        $this->editable($id);
        $this->db->transaction(function (Connection $tx) use ($id): void {
            $this->removeImages($tx, $id);
            $this->stillEditable($tx->table('posts')->where('id', $id)->whereIn('status', self::EDITABLE)->delete());
        });
    }

    /**
     * Sends a draft or a scheduled post to each of its destinations, once, in this process: the command line's
     * --now. Each site is still sent one post at a time, beside the queue's workers.
     */
    public function publish(string $id): array
    {
        $platforms = $this->db->transaction(static fn(Connection $tx): array => self::claim($tx, $id));
        foreach ($platforms as $platform) {
            $this->deliver($id, $platform);
        }
        return $this->find($id);
    }

    /**
     * Sends again only to destinations that failed. An unknown result is never
     * retried: the post may already be live.
     */
    public function retry(string $id): array
    {
        $failed = $this->db->transaction(static fn(Connection $tx): array => self::reopen($tx, $id));
        foreach ($failed as $platform) {
            $this->deliver($id, $platform);
        }
        return $this->find($id);
    }

    /**
     * As retry(), except that the failed destinations are handed to their sites' queues and the post is answered
     * at once, as in queue().
     */
    public function retryQueued(string $id): array
    {
        $this->db->transaction(function (Connection $tx) use ($id): void {
            foreach (self::reopen($tx, $id) as $platform) {
                $this->queue->within($tx)->on($platform)->push(PublishDelivery::class, id: $id, platform: $platform);
            }
        });
        return $this->find($id);
    }

    /**
     * Marks a finished post as publishing again, with its failed destinations waiting to be sent, and returns them.
     *
     * @return list<string>
     */
    private static function reopen(Connection $tx, string $id): array
    {
        $post = $tx->table('posts')->where('id', $id)->first() ?? throw Failure::notFound();
        if (in_array($post['status'], [...self::EDITABLE, 'queued', 'publishing'], true)) {
            throw Failure::invalid('This post has not finished publishing.');
        }
        $failed = $tx
            ->table('deliveries')
            ->where('post_id', $id)
            ->where('status', 'failed')
            ->orderBy('position')
            ->pluck('platform');
        if ($failed === []) {
            throw Failure::invalid(
                'No destination failed. Unknown results are never retried; check the account instead.',
            );
        }
        $tx->table('posts')->where('id', $id)->update(['status' => 'publishing', 'updated_at' => self::now()]);
        foreach ($failed as $platform) {
            $tx
                ->table('deliveries')
                ->where('post_id', $id)
                ->where('platform', $platform)
                ->update([
                    'status' => 'queued',
                    'result' => self::encode(['platform' => $platform, 'status' => 'queued']),
                    'updated_at' => self::now(),
                ]);
        }
        return $failed;
    }

    /**
     * Sends one destination of a post, if it is still waiting to be sent, while holding that site's lock: a
     * site gets one post at a time, and different sites send at the same time. Safe to run twice.
     */
    public function deliver(string $id, string $platform): void
    {
        $lock = $this->siteLock($platform);
        $account = null;
        try {
            // Taking the delivery from "queued" to "sending" is one write, so only one sender ever gets it. It is
            // stored before any remote call: a crash leaves it unknown, never sent again.
            $taken = $this->db
                ->table('deliveries')
                ->where('post_id', $id)
                ->where('platform', $platform)
                ->where('status', 'queued')
                ->update([
                    'status' => 'sending',
                    'result' => self::encode([
                        'platform' => $platform,
                        'status' => 'sending',
                        'error' => 'Publishing started but no result was recorded. Check the account before sending again.',
                    ]),
                    'updated_at' => self::now(),
                ]);
            if ($taken === 0) {
                return;
            }
            $post = $this->row($id) ?? throw Failure::notFound();
            $account = $this->sender($post, $platform);
            $result = match (true) {
                $account === null => [
                    'platform' => $platform,
                    'status' => 'failed',
                    'error' =>
                        'This post names no single '
                            . Platforms::LABELS[$platform]
                            . ' account to send from. Nothing was posted.',
                ],
                !$this->sessions->summary($account)['connected'] => [
                    'platform' => $platform,
                    'status' => 'failed',
                    'error' =>
                        'The account ' . $account . ' is not connected. Nothing was posted; import it and retry.',
                ],
                !$this->sessions->enabled($account) => [
                    'platform' => $platform,
                    'status' => 'failed',
                    'error' => 'This account is turned off in Postslop. Nothing was posted; turn it on and retry.',
                ],
                default => $this->send($id, $platform, $account, $post['text']),
            };
            $this->record($id, $platform, $account === null ? $result : [...$result, 'account' => $account]);
        } finally {
            self::unlock($lock);
        }
        if ($account !== null) {
            $this->cache->delete(self::cacheKey($account));
        }
        $this->settle($this->row($id) ?? throw Failure::notFound());
    }

    /**
     * The account a post is sent from on this site: the one it names there, or the site's only account when it names
     * the bare site. Null when there is no single account to send from.
     */
    private function sender(array $post, string $platform): ?string
    {
        foreach (json_decode($post['platforms'], true, flags: JSON_THROW_ON_ERROR) as $destination) {
            if (Platforms::site($destination) !== $platform) {
                continue;
            }
            if ($destination !== $platform) {
                return $destination;
            }
            $own = array_values(array_filter(
                $this->sessions->ids(),
                static fn(string $id): bool => Platforms::site($id) === $platform,
            ));
            return count($own) === 1 ? $own[0] : null;
        }
        return null;
    }

    private function send(string $id, string $platform, string $account, string $text): array
    {
        try {
            // Each site gets the images shrunk to its own limits, so callers send them as they are.
            $images = array_map(static fn(ImageAttachment $image): ImageAttachment => ImageFit::forSite(
                $image,
                Platforms::IMAGE_LIMITS[$platform],
            ), $this->images($id));
            return $this->publishers[$platform]($account)->publish($id, $text, $images, $this->video($id));
        } catch (Failure $failure) {
            // Raised before the site is contacted, so nothing was posted.
            return [
                'platform' => $platform,
                'status' => 'failed',
                'error' => $failure->getMessage() . ' Nothing was posted.',
            ];
        } catch (\Throwable) {
            return [
                'platform' => $platform,
                'status' => 'unknown',
                'error' => 'Publishing was interrupted. Check the account before sending again.',
            ];
        }
    }

    /**
     * Publishes every scheduled post that is due, oldest first, in this process: the command line's run-due.
     *
     * @return list<array>
     */
    public function runDue(?\DateTimeImmutable $now = null): array
    {
        return array_map($this->publish(...), $this->due($now));
    }

    /**
     * Hands every scheduled post that is due to the queue, as the schedule does each minute, and any post still
     * marked queued by an earlier version.
     *
     * @return list<array>
     */
    public function queueDue(?\DateTimeImmutable $now = null): array
    {
        return array_map($this->queue(...), $this->due($now));
    }

    /** @return list<string> */
    private function due(?\DateTimeImmutable $now): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        return [
            ...$this->db->table('posts')->where('status', 'queued')->orderBy('updated_at')->pluck('id'),
            ...$this->db
                ->table('posts')
                ->where('status', 'scheduled')
                ->where('scheduled_at', '<=', $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'))
                ->orderBy('scheduled_at')
                ->pluck('id'),
        ];
    }

    /**
     * Marks a draft or a scheduled post as publishing, with every destination waiting to be sent, and returns
     * them; none when the post is already on its way.
     *
     * @return list<string>
     */
    private static function claim(Connection $tx, string $id): array
    {
        $claimed = $tx
            ->table('posts')
            ->where('id', $id)
            ->whereIn('status', [...self::EDITABLE, 'queued'])
            ->update(['status' => 'publishing', 'updated_at' => self::now()]);
        if ($claimed === 0) {
            if ($tx->table('posts')->where('id', $id)->first() === null) {
                throw Failure::notFound();
            }
            return [];
        }
        $platforms = Platforms::sites(json_decode(
            (string) $tx->table('posts')->where('id', $id)->value('platforms'),
            true,
            flags: JSON_THROW_ON_ERROR,
        ));
        foreach ($platforms as $position => $platform) {
            $tx->table('deliveries')->insert([
                'post_id' => $id,
                'position' => $position,
                'platform' => $platform,
                'status' => 'queued',
                'result' => self::encode(['platform' => $platform, 'status' => 'queued']),
                'updated_at' => self::now(),
            ]);
        }
        return $platforms;
    }

    public function find(string $id): array
    {
        $post = $this->row($id) ?? throw Failure::notFound();
        if (!in_array($post['status'], [...self::EDITABLE, 'queued'], true)) {
            $post = $this->settle($post);
        }
        return $this->present([$post])[0];
    }

    /**
     * @param list<string> $statuses
     * @param ?string $account Only posts to this account, or to any account of this group with $group.
     * @return array{posts: list<array>, next: ?string}
     */
    public function list(
        array $statuses = [],
        int $limit = 20,
        ?string $before = null,
        ?string $account = null,
        ?string $group = null,
    ): array {
        // A removed account's posts stay in the history, so its ID still filters them.
        $accounts = match (true) {
            $account === null => [],
            Platforms::isAccount($account) => [$account],
            default => [$this->accountId($account)],
        };
        if ($group !== null) {
            $saved = array_column($this->groups(), 'accounts', 'name')[$group] ?? throw Failure::notFound(
                'There is no group ' . $group . '.',
            );
            $accounts = [...$accounts, ...$saved];
        }
        if (($account !== null || $group !== null) && $accounts === []) {
            return ['posts' => [], 'next' => null];
        }
        $rows = $this->db
            ->table('posts')
            ->when($statuses !== [], static fn($query) => $query->whereIn('status', $statuses))
            ->when($before !== null, static fn($query) => $query->where('created_at', '<', $before))
            // Posts written before a site could hold several accounts name only the site, and match no account.
            ->when($accounts !== [], static fn($query) => $query->whereRaw(
                'EXISTS (SELECT 1 FROM json_each(posts.platforms) WHERE json_each.value IN ('
                . implode(', ', array_fill(0, count($accounts), '?'))
                . '))',
                $accounts,
            ))
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit($limit + 1)
            ->get();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'posts' => $this->present($rows),
            'next' => $more ? $rows[$limit - 1]['created_at'] : null,
        ];
    }

    /**
     * Posts whose time on a calendar falls from $from up to $to, soonest first: when each was published, else when
     * it is scheduled, else when it was last tried. Drafts have no time and are left out.
     *
     * @return list<array>
     */
    public function between(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $utc = new \DateTimeZone('UTC');
        [$start, $end] = [
            $from->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            $to->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        ];
        if ($start >= $end) {
            throw Failure::invalid('The end of the range must come after its start.');
        }
        if (($to->getTimestamp() - $from->getTimestamp()) > (62 * 86_400)) {
            throw Failure::invalid('Ask for at most 62 days at a time.');
        }
        $rows = $this->db
            ->table('posts')
            ->where('status', '!=', 'draft')
            ->where(static fn($query) => $query
                ->where(
                    static fn($inner) => $inner
                        ->whereNotNull('published_at')
                        ->where('published_at', '>=', $start)
                        ->where('published_at', '<', $end),
                )
                ->orWhere(
                    static fn($inner) => $inner
                        ->whereNull('published_at')
                        ->whereNotNull('scheduled_at')
                        ->where('scheduled_at', '>=', $start)
                        ->where('scheduled_at', '<', $end),
                )
                ->orWhere(
                    static fn($inner) => $inner
                        ->whereNull('published_at')
                        ->whereNull('scheduled_at')
                        ->where('updated_at', '>=', $start)
                        ->where('updated_at', '<', $end),
                ))
            ->limit(500)
            ->get();
        $time = static fn(array $row): string => $row['published_at'] ?? $row['scheduled_at'] ?? $row['updated_at'];
        usort($rows, static fn(array $a, array $b): int => $time($a) <=> $time($b));
        return $this->present($rows);
    }

    /**
     * @return array{mimeType: string, path: string}
     */
    public function media(string $id): array
    {
        if (preg_match('/^[a-f0-9-]{36}$/D', $id) !== 1) {
            throw Failure::notFound('No image has this ID.');
        }
        $row = $this->db->table('media')->where('id', $id)->first() ?? throw Failure::notFound('No image has this ID.');
        return ['mimeType' => $row['mime_type'], 'path' => $this->mediaPath($row)];
    }

    private function record(string $id, string $platform, array $result): void
    {
        $status = in_array($result['status'] ?? null, ['published', 'failed', 'unknown'], true)
            ? $result['status']
            : 'unknown';
        $this->db
            ->table('deliveries')
            ->where('post_id', $id)
            ->where('platform', $platform)
            ->update([
                'status' => $status,
                'result' => self::encode([...$result, 'platform' => $platform, 'status' => $status]),
                'updated_at' => self::now(),
            ]);
    }

    /**
     * Stores the outcome its deliveries add up to, once none is waiting or being sent. A delivery left "sending"
     * by a crash, its site's lock free, becomes unknown; one left waiting far longer than any queue takes failed,
     * since it was never sent.
     */
    private function settle(array $post): array
    {
        if ($post['status'] === 'publishing') {
            $this->recover($post['id']);
        }
        $states = $this->db->table('deliveries')->where('post_id', $post['id'])->pluck('status');
        if (array_intersect($states, ['queued', 'sending']) !== []) {
            return $post;
        }
        $published = count(array_keys($states, 'published', true));
        $status = match (true) {
            $published > 0 && $published === count($states) => 'published',
            $published > 0 => 'partial',
            $states === [] || in_array('unknown', $states, true) => 'unknown',
            default => 'failed',
        };
        if ($status === $post['status']) {
            return $post;
        }
        $changes = ['status' => $status, 'updated_at' => self::now()];
        if ($published > 0 && $post['published_at'] === null) {
            $changes['published_at'] = self::now();
        }
        $this->db->table('posts')->where('id', $post['id'])->update($changes);
        return [...$post, ...$changes];
    }

    private function recover(string $id): void
    {
        $stale = gmdate('Y-m-d\TH:i:s\Z', time() - self::STALE_SECONDS);
        foreach ($this->db->table('deliveries')->where('post_id', $id)->get() as $delivery) {
            if ($delivery['status'] === 'queued' && $delivery['updated_at'] < $stale) {
                $this->db
                    ->table('deliveries')
                    ->where('id', $delivery['id'])
                    ->where('status', 'queued')
                    ->update([
                        'status' => 'failed',
                        'result' => self::encode([
                            'platform' => $delivery['platform'],
                            'status' => 'failed',
                            'error' => 'Publishing did not start for this destination. No post was submitted.',
                        ]),
                        'updated_at' => self::now(),
                    ]);
            }
            if ($delivery['status'] !== 'sending') {
                continue;
            }
            $lock = $this->trySiteLock($delivery['platform']);
            if ($lock === null) {
                continue;
            }
            $this->db
                ->table('deliveries')
                ->where('id', $delivery['id'])
                ->where('status', 'sending')
                ->update([
                    'status' => 'unknown',
                    'result' => self::encode([
                        'platform' => $delivery['platform'],
                        'status' => 'unknown',
                        'error' => 'Publishing was interrupted. Check the account before sending again.',
                    ]),
                    'updated_at' => self::now(),
                ]);
            self::unlock($lock);
        }
    }

    /**
     * @param list<array> $rows
     * @return list<array>
     */
    private function present(array $rows): array
    {
        $ids = array_column($rows, 'id');
        $deliveries = [];
        $media = [];
        $videos = [];
        if ($ids !== []) {
            foreach ($this->db->table('deliveries')->whereIn('post_id', $ids)->orderBy('position')->get() as $row) {
                $deliveries[$row['post_id']][] = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
            }
            foreach ($this->db->table('media')->whereIn('post_id', $ids)->orderBy('position')->get() as $row) {
                $item = [
                    'id' => $row['id'],
                    'mimeType' => $row['mime_type'],
                    'width' => (int) $row['width'],
                    'height' => (int) $row['height'],
                    'alt' => $row['alt'],
                ];
                if (self::isVideo($row)) {
                    $videos[$row['post_id']] = $item;
                    continue;
                }
                $media[$row['post_id']][] = $item;
            }
        }
        return array_map(
            static function (array $row) use ($deliveries, $media, $videos): array {
                $destinations = json_decode($row['platforms'], true, flags: JSON_THROW_ON_ERROR);
                $accounts = array_combine(Platforms::sites($destinations), $destinations);
                return [
                    'id' => $row['id'],
                    'requestId' => $row['id'],
                    'status' => $row['status'],
                    'text' => $row['text'],
                    'platforms' => Platforms::sites($destinations),
                    // An account's ID per site, or the bare site while it had no account to name.
                    'accounts' => $destinations,
                    'images' => $media[$row['id']] ?? [],
                    'video' => $videos[$row['id']] ?? null,
                    'results' => self::sentFrom($deliveries[$row['id']] ?? [], $accounts),
                    'scheduledAt' => $row['scheduled_at'],
                    'publishedAt' => $row['published_at'],
                    'createdAt' => $row['created_at'],
                    'updatedAt' => $row['updated_at'],
                ];
            },
            $rows,
        );
    }

    /**
     * A result names the account it was sent from or, waiting to be sent, the account it will use, when known: a post
     * sent before a site could hold several accounts names none.
     *
     * @param list<array> $results
     * @param array<string, string> $accounts Each site's destination.
     * @return list<array>
     */
    private static function sentFrom(array $results, array $accounts): array
    {
        return array_map(static fn(array $result): array => (
            array_key_exists('account', $result) || !Platforms::isAccount($accounts[$result['platform']] ?? '')
                ? $result
                : [...$result, 'account' => $accounts[$result['platform']]]
        ), $results);
    }

    /**
     * A video is stored like an image, after any images; a post never has both.
     *
     * @param list<ImageAttachment> $images
     */
    private function storeMedia(Connection $tx, string $postId, array $images, ?VideoAttachment $video): void
    {
        foreach ([...$images, ...($video === null ? [] : [$video])] as $position => $attachment) {
            $row = [
                'id' => PostRequest::uuid(),
                'post_id' => $postId,
                'position' => $position,
                'mime_type' => $attachment->mimeType,
                'width' => $attachment->width,
                'height' => $attachment->height,
                'alt' => $attachment->alt,
                'sha256' => hash('sha256', $attachment->bytes),
            ];
            PrivateFiles::write($this->mediaPath($row), $attachment->bytes);
            $tx->table('media')->insert($row);
        }
    }

    private static function isVideo(array $row): bool
    {
        return str_starts_with($row['mime_type'], 'video/');
    }

    private function removeImages(Connection $tx, string $postId): void
    {
        foreach ($tx->table('media')->where('post_id', $postId)->get() as $row) {
            $path = $this->mediaPath($row);
            $tx->afterCommit(static function () use ($path): void {
                if (is_file($path)) {
                    unlink($path);
                }
            });
        }
        $tx->table('media')->where('post_id', $postId)->delete();
    }

    /**
     * @return list<ImageAttachment>
     */
    private function images(string $postId): array
    {
        $images = [];
        foreach ($this->db->table('media')->where('post_id', $postId)->orderBy('position')->get() as $row) {
            if (self::isVideo($row)) {
                continue;
            }
            $path = $this->mediaPath($row);
            $bytes = is_file($path) ? file_get_contents($path) : false;
            if ($bytes === false || !hash_equals($row['sha256'], hash('sha256', $bytes))) {
                throw Failure::invalid('An attached image is missing or changed. Attach it again.');
            }
            $images[] = new ImageAttachment(
                'postslop-' . (count($images) + 1) . '.' . self::EXTENSIONS[$row['mime_type']],
                $row['mime_type'],
                $bytes,
                $row['alt'],
                (int) $row['width'],
                (int) $row['height'],
            );
        }
        return $images;
    }

    private function video(string $postId): ?VideoAttachment
    {
        foreach ($this->db->table('media')->where('post_id', $postId)->orderBy('position')->get() as $row) {
            if (!self::isVideo($row)) {
                continue;
            }
            $path = $this->mediaPath($row);
            $bytes = is_file($path) ? file_get_contents($path) : false;
            $info = $bytes === false ? null : VideoFile::inspect($bytes);
            if ($info === null || !hash_equals($row['sha256'], hash('sha256', $bytes))) {
                throw Failure::invalid('The attached video is missing or changed. Attach it again.');
            }
            return new VideoAttachment(
                'postslop-video.' . self::EXTENSIONS[$row['mime_type']],
                $row['mime_type'],
                $bytes,
                $row['alt'],
                (int) $row['width'],
                (int) $row['height'],
                $info['milliseconds'],
            );
        }
        return null;
    }

    private function mediaPath(array $row): string
    {
        return $this->mediaDirectory . '/' . $row['id'] . '.' . self::EXTENSIONS[$row['mime_type']];
    }

    private function editable(string $id): array
    {
        $post = $this->row($id) ?? throw Failure::notFound();
        if (!in_array($post['status'], self::EDITABLE, true)) {
            throw Failure::conflict('This post was already sent. Its history cannot be changed.');
        }
        return $post;
    }

    /** A write guarded on the post still being a draft or scheduled changed nothing: it was sent meanwhile. */
    private function stillEditable(int $changed): void
    {
        if ($changed === 0) {
            throw Failure::conflict('This post was already sent. Its history cannot be changed.');
        }
    }

    private function row(string $id): ?array
    {
        if (preg_match('/^[a-f0-9-]{36}$/D', $id) !== 1) {
            return null;
        }
        return $this->db->table('posts')->where('id', $id)->first();
    }

    /**
     * @return resource
     */
    /** Waits for the site's lock: one post at a time per site. */
    private function siteLock(string $platform): mixed
    {
        $lock = $this->openSiteLock($platform);
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new \RuntimeException('Could not take the publishing lock.');
        }
        return $lock;
    }

    /** The site's lock when no one is sending to it, else null. */
    private function trySiteLock(string $platform): mixed
    {
        $lock = $this->openSiteLock($platform);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        return $lock;
    }

    /** @return resource */
    private function openSiteLock(string $platform): mixed
    {
        PrivateFiles::directory(dirname($this->lockFile));
        // storage/publishing.lock is the pattern: storage/publishing-x.lock, storage/publishing-bluesky.lock, …
        $path = preg_replace('/\.lock$/D', '', $this->lockFile) . '-' . $platform . '.lock';
        $lock = fopen($path, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Could not open the publishing lock.');
        }
        chmod($path, 0o600);
        return $lock;
    }

    private static function unlock(mixed $lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /** The cache's key for an account's last check; a cache key holds no colon. */
    private static function cacheKey(string $account): string
    {
        return self::ACCOUNTS . '.' . str_replace(':', '.', $account);
    }

    private static function checkedKey(string $account): string
    {
        return self::CHECKED . '.' . str_replace(':', '.', $account);
    }

    private static function checkingKey(string $account): string
    {
        return self::CHECKING . '.' . str_replace(':', '.', $account);
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    private static function platform(string $platform): void
    {
        if (!in_array($platform, Platforms::IDS, true)) {
            throw Failure::notFound(
                'There is no ' . $platform . ' account. Use ' . implode(', ', Platforms::IDS) . '.',
            );
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $names = scandir($path);
        if ($names === false) {
            return;
        }
        foreach (array_diff($names, ['.', '..']) as $name) {
            self::removeTree($path . '/' . $name);
        }
        rmdir($path);
    }
}
