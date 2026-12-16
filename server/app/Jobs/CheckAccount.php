<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Publishing;

/**
 * Checks one account's session, on its site's own queue, so a slow site's check never holds an HTTP request and
 * never runs beside that site's sending. Safe to run twice: it only checks again.
 */
final readonly class CheckAccount
{
    public function __construct(
        private Publishing $publishing,
    ) {}

    public function handle(string $account): void
    {
        $this->publishing->checkAccount($account);
    }
}
