<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\Failure;
use App\Core\Publishing;
use Crab\Contracts\Console\Input;
use Crab\Contracts\Console\Output;

final readonly class GroupList extends CliCommand
{
    public function __construct(
        private Publishing $publishing,
    ) {}

    public function description(): string
    {
        return <<<'TEXT'
            Show the groups of accounts, save one, or remove one
            Usage: postslop groups [--json]
                   postslop groups set NAME ACCOUNTS [--json]
                   postslop groups remove NAME [--json]
            A group is a named set of accounts a post can go to together, such as personal or rebitplay, with at
            most one account per site. ACCOUNTS is a comma-separated list, such as x:yourname,threads:yourname.
            set creates the group or replaces its accounts. Removing a group keeps its accounts and their posts.
            Post to a group with: postslop post "Text" --group=NAME
            TEXT;
    }

    protected function run(Input $input, Output $output): int
    {
        $action = $input->argument(0);
        $name = $input->argument(1);
        if ($action !== null && $name === null) {
            throw Failure::invalid('Name the group: postslop groups ' . $action . ' NAME');
        }
        $groups = match ($action) {
            null => ['groups' => $this->publishing->groups()],
            'set' => $this->publishing->saveGroup(
                (string) $name,
                array_values(array_filter(array_map('trim', explode(',', (string) $input->argument(2))))),
            ),
            'remove' => $this->publishing->removeGroup((string) $name),
            default => throw Failure::invalid('Use: postslop groups [set NAME ACCOUNTS | remove NAME]'),
        };
        if ($input->flag('json')) {
            $output->line(self::json($groups));
            return self::OK;
        }
        if ($groups['groups'] === []) {
            $output->line('No groups yet. Save one with: postslop groups set NAME x:yourname,threads:yourname');
            return self::OK;
        }
        $output->table(array_map(static fn(array $group): array => [
            $group['name'],
            implode(', ', $group['accounts']),
        ], $groups['groups']));
        return self::OK;
    }
}
