<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\Failure;
use App\Core\Publishing;
use Crab\Contracts\Console\Input;
use Crab\Contracts\Console\Output;

final readonly class AccountList extends CliCommand
{
    public function __construct(
        private Publishing $publishing,
    ) {}

    public function description(): string
    {
        return <<<'TEXT'
            Show the accounts, check one, turn one on or off, or remove it
            Usage: postslop accounts [--refresh] [--json]
                   postslop accounts check|enable|disable|remove ACCOUNT [--json]
            ACCOUNT is a site and handle, such as x:yourname, or only the site (x, bluesky, dev-null, linkedin,
            threads, instagram or youtube) while it holds one account. A turned-off account keeps its session but is not offered or
            published to. Removing one deletes its session and takes it out of its groups; its posts stay in the
            history.
            Add an account, or refresh one, with: postslop setup SITE (a site may hold several accounts)
            Check only one account's saved session with: postslop accounts check ACCOUNT
            Options:
              --refresh  Check every session again instead of using the last 30 seconds' result
            TEXT;
    }

    protected function run(Input $input, Output $output): int
    {
        $action = $input->argument(0);
        $account = $input->argument(1);
        if ($action === 'add') {
            $site = $account !== null ? ' ' . $account : ' instagram';
            throw Failure::invalid('To add or refresh an account, run: postslop setup' . $site);
        }
        if ($action !== null && $account === null) {
            throw Failure::invalid('Name the account: postslop accounts ' . $action . ' x:yourname');
        }
        $accounts = match ($action) {
            null => $input->flag('refresh') ? $this->publishing->refreshAccounts() : $this->publishing->accounts(),
            'check' => ['accounts' => [$this->publishing->refreshAccount((string) $account)]],
            'enable', 'disable' => $this->publishing->setEnabled((string) $account, $action === 'enable'),
            'remove' => $this->publishing->removeAccount((string) $account),
            default => throw Failure::invalid(
                'Use: postslop accounts [check|enable|disable|remove ACCOUNT]. To add an account, run: postslop setup SITE',
            ),
        };
        if ($input->flag('json')) {
            $output->line(self::json($accounts));
            return self::OK;
        }
        $rows = [];
        foreach ($accounts['accounts'] as $item) {
            $rows[] = [
                $item['id'],
                ($item['handle'] ?? null) !== null ? '@' . ltrim($item['handle'], '@') : '',
                match (true) {
                    !$item['connected'] => 'not connected: postslop setup ' . $item['platform'],
                    !$item['enabled'] => 'off',
                    $item['available'] => 'ready',
                    default => $item['reason'] ?? 'unavailable',
                },
            ];
        }
        // A site without any account still shows how to add one.
        foreach ($accounts['platforms'] ?? [] as $site) {
            if ($site['accounts'] !== []) {
                continue;
            }
            $rows[] = [$site['id'], '', 'not connected: postslop setup ' . $site['id']];
        }
        $output->table($rows === [] ? [['No accounts yet. Run: postslop setup']] : $rows);
        return self::OK;
    }
}
