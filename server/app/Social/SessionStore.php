<?php

declare(strict_types=1);

namespace App\Social;

use App\Core\Platforms;
use App\PrivateFiles;

/**
 * Every account's handle and browser session, in one private JSON file:
 * {"accounts": {"x:bangnokia": {"handle": "…", "enabled": true, "importedAt": "…", "source": "chrome", "session": {…}}}}
 * An account's ID is its site and handle (see Platforms::account), so a site may hold several accounts. A turned-off
 * account keeps its session but is never offered or published to.
 */
// The store is the session file's whole interface.
// @mago-expect lint:cyclomatic-complexity,too-many-methods
final readonly class SessionStore
{
    public function __construct(
        private string $path,
    ) {}

    /**
     * Every saved account's ID, by site and then by handle.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = array_map(strval(...), array_keys($this->accounts()));
        $order = array_flip(Platforms::IDS);
        usort(
            $ids,
            static fn(string $a, string $b): int => (
                [$order[Platforms::site($a)], $a] <=> [
                    $order[Platforms::site($b)],
                    $b,
                ]
            ),
        );
        return $ids;
    }

    public function read(string $account): array
    {
        $session = $this->account($account)['session'] ?? null;
        if (!is_array($session)) {
            throw new \RuntimeException('Import this account’s browser session first.');
        }
        return $session;
    }

    /** Saves a refreshed session. An account removed meanwhile stays removed. */
    public function write(string $account, array $state): void
    {
        self::check($account);
        $this->change(static function (array $accounts) use ($account, $state): array {
            if (array_key_exists($account, $accounts)) {
                $accounts[$account] = [...$accounts[$account], 'session' => $state];
            }
            return $accounts;
        });
    }

    /**
     * What is known about an account without its secrets.
     *
     * @return array{connected: bool, enabled: bool, handle: ?string, importedAt: ?string, source: ?string}
     */
    public function summary(string $account): array
    {
        $saved = $this->account($account);
        return [
            'connected' => is_array($saved['session'] ?? null),
            'enabled' => ($saved['enabled'] ?? true) !== false,
            'handle' => is_string($saved['handle'] ?? null) ? $saved['handle'] : null,
            'importedAt' => is_string($saved['importedAt'] ?? null) ? $saved['importedAt'] : null,
            'source' => is_string($saved['source'] ?? null) ? $saved['source'] : null,
        ];
    }

    public function enabled(string $account): bool
    {
        return $this->summary($account)['enabled'];
    }

    public function setEnabled(string $account, bool $enabled): void
    {
        self::check($account);
        $this->change(static function (array $accounts) use ($account, $enabled): array {
            if (array_key_exists($account, $accounts)) {
                $accounts[$account] = [...$accounts[$account], 'enabled' => $enabled];
            }
            return $accounts;
        });
    }

    /** Forgets the account: its handle and session leave the file. */
    public function remove(string $account): void
    {
        self::check($account);
        $this->change(static function (array $accounts) use ($account): array {
            unset($accounts[$account]);
            return $accounts;
        });
    }

    public function expectedHandle(string $account): ?string
    {
        $handle = $this->account($account)['handle'] ?? null;
        return is_string($handle) ? $handle : null;
    }

    /**
     * Saves the account signed in on each site, adding it beside that site's other accounts, or replacing the same
     * account imported before.
     *
     * @param array<string, array{handle: string, session: array}> $imported Keyed by site.
     * @return list<string> The imported accounts' IDs.
     */
    public function import(array $imported, string $source): array
    {
        $ids = [];
        foreach ($imported as $site => $account) {
            $ids[] = Platforms::account((string) $site, $account['handle']);
        }
        array_walk($ids, self::check(...));
        $this->change(static function (array $accounts) use ($imported, $source): array {
            foreach ($imported as $site => $account) {
                $accounts[Platforms::account((string) $site, $account['handle'])] = [
                    'handle' => $account['handle'],
                    // Importing an account again turns it back on.
                    'enabled' => true,
                    'importedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                    'source' => $source,
                    'session' => $account['session'],
                ];
            }
            return $accounts;
        });
        return $ids;
    }

    private function account(string $account): array
    {
        self::check($account);
        return $this->accounts()[$account] ?? [];
    }

    private function accounts(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        try {
            $data = json_decode((string) file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('The saved sessions are invalid. Import them again.');
        }
        return self::upgrade(is_array($data['accounts'] ?? null) ? $data['accounts'] : []);
    }

    /**
     * Files written when a site held one account keep it under the site's name; it moves to its account's ID. The
     * file itself changes with the next write.
     */
    private static function upgrade(array $saved): array
    {
        $accounts = [];
        foreach ($saved as $key => $account) {
            $key = (string) $key;
            if (!is_array($account)) {
                continue;
            }
            if (Platforms::isAccount($key)) {
                $accounts[$key] = $account;
                continue;
            }
            $id = in_array($key, Platforms::IDS, true) && is_string($account['handle'] ?? null)
                ? Platforms::account($key, $account['handle'])
                : null;
            // An account already saved under its ID is the newer one.
            if ($id !== null && Platforms::isAccount($id) && !array_key_exists($id, $saved)) {
                $accounts[$id] = $account;
            }
        }
        return $accounts;
    }

    /** Rewrites the file under a lock, so concurrent session refreshes never lose each other's changes. */
    private function change(\Closure $change): void
    {
        PrivateFiles::directory(dirname($this->path));
        $lock = fopen($this->path . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the saved sessions.');
        }
        try {
            PrivateFiles::json($this->path, ['accounts' => $change($this->accounts())]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function check(string $account): void
    {
        if (!Platforms::isAccount($account)) {
            throw new \InvalidArgumentException('Unknown account.');
        }
    }
}
