<?php

declare(strict_types=1);

use Crab\Contracts\Database\Migration;
use Crab\Contracts\Database\Schema;
use Crab\Contracts\Database\Table;

return new class implements Migration {
    public function up(Schema $schema): void
    {
        $schema->create('account_groups', static function (Table $table): void {
            // A named set of accounts a post can go to together, such as "personal"; at most one per site.
            $table->string('name', 40);
            $table->primary(['name']);
            // The accounts' IDs, such as "x:bangnokia". Accounts live in storage/sessions.json, not here.
            $table->json('accounts');
            $table->string('created_at', 20);
            $table->string('updated_at', 20);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('account_groups');
    }
};
