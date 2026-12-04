<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

use App\Core\Failure;
use App\Core\PostRequest;
use App\Core\Publishing;
use App\PrivateFiles;
use App\Social\Publisher;
use App\Social\SessionStore;
use App\Social\VideoAttachment;
use Crab\Contracts\Database\Database;
use Crab\Testing\Api;

// An assertion evaluates a boolean condition rather than selecting a behavior.
// @mago-expect lint:no-boolean-flag-parameter
function groups_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function groups_refused(callable $action, string $kind, string $containing = ''): void
{
    $caught = null;
    try {
        $action();
    } catch (Failure $error) {
        $caught = $error;
    }
    groups_check(
        $caught?->kind === $kind && str_contains($caught->getMessage(), $containing),
        'Expected a ' . $kind . ' refusal' . ($containing === '' ? '' : ' naming ' . $containing)
            . ', got: ' . ($caught?->getMessage() ?? 'none'),
    );
}

$directory = sys_get_temp_dir() . '/postslop-groups-' . bin2hex(random_bytes(6));
$token = bin2hex(random_bytes(32));
putenv('POSTSLOP_TOKEN=' . $token);
putenv('APP_URL=http://127.0.0.1:8087');
try {
    // A sessions file from when a site held one account moves each account to its ID, keeping everything else.
    $legacyPath = $directory . '/legacy/sessions.json';
    PrivateFiles::json($legacyPath, ['accounts' => [
        'x' => ['handle' => 'Personal', 'enabled' => false, 'source' => 'chrome', 'session' => ['cookies' => []]],
        'threads' => ['handle' => 'personal', 'session' => ['cookies' => []]],
        'bluesky' => ['session' => ['cookies' => []]],
    ]]);
    $legacy = new SessionStore($legacyPath);
    groups_check($legacy->ids() === ['x:personal', 'threads:personal'], 'Legacy accounts did not move to their IDs');
    groups_check(
        $legacy->summary('x:personal') === [
            'connected' => true,
            'enabled' => false,
            'handle' => 'Personal',
            'importedAt' => null,
            'source' => 'chrome',
        ],
        'A legacy account lost its state',
    );
    $legacy->setEnabled('x:personal', true);
    $saved = json_decode((string) file_get_contents($legacyPath), true);
    groups_check(
        array_keys($saved['accounts']) === ['x:personal', 'threads:personal'],
        'The sessions file kept site keys after a write',
    );
    $legacy->write('x:removed', ['cookies' => []]);
    groups_check(!in_array('x:removed', $legacy->ids(), true), 'Refreshing a removed account brought it back');

    $app = test_app($directory);
    $sessions = $app->container->get(SessionStore::class);
    $empty = ['cookies' => [], 'origins' => []];
    $sessions->import(['x' => ['handle' => 'personal', 'session' => $empty]], 'test');
    $sessions->import(['x' => ['handle' => 'Brand', 'session' => $empty]], 'test');
    $sessions->import(['bluesky' => ['handle' => 'brand.test', 'session' => $empty]], 'test');
    groups_check(
        $sessions->ids() === ['x:brand', 'x:personal', 'bluesky:brand.test'],
        'A second account on a site replaced the first',
    );

    // Each site makes a publisher for the account it sends from; this one records which.
    $sent = new ArrayObject();
    $site = static fn(string $platform): Closure => static fn(string $account): Publisher => new class(
        $platform,
        $account,
        $sent,
    ) implements Publisher {
        public function __construct(
            private string $platform,
            private string $account,
            private ArrayObject $sent,
        ) {}

        public function status(): array
        {
            return ['available' => true, 'handle' => '@' . explode(':', $this->account)[1]];
        }

        public function publish(string $requestId, string $text, array $images, ?VideoAttachment $video = null): array
        {
            $this->sent[] = $this->account;
            return ['platform' => $this->platform, 'status' => 'published', 'url' => 'https://example.test/' . $requestId];
        }
    };
    $core = test_publishing($app, ['x' => $site('x'), 'bluesky' => $site('bluesky')], $directory);
    $app->container->singleton(Publishing::class, static fn(): Publishing => $core);
    $post = static fn(array $data): array => $core->create(PostRequest::fromApi(['text' => 'Hello', ...$data]));

    $listing = $core->accounts();
    groups_check(
        array_column($listing['accounts'], 'id') === ['x:brand', 'x:personal', 'bluesky:brand.test']
        && $listing['accounts'][0]['handle'] === 'brand'
        && $listing['accounts'][0]['platform'] === 'x',
        'Accounts were not listed by ID',
    );
    $x = array_column($listing['platforms'], null, 'id')['x'];
    groups_check(
        $x['accounts'] === ['x:brand', 'x:personal'] && $x['maxVideoSeconds'] === 140,
        'A site did not list its accounts',
    );

    // A bare site is only a destination while it holds one account; an account is always one.
    groups_refused(fn() => $post(['platforms' => ['x']]), Failure::INVALID, 'x:brand or x:personal');
    groups_refused(fn() => $core->defaultAccounts(), Failure::INVALID, 'X');
    groups_refused(fn() => $post(['accounts' => ['x:nobody']]), Failure::NOT_FOUND);
    groups_refused(fn() => PostRequest::fromApi(['text' => 'x', 'accounts' => ['x:brand', 'x:personal']]), Failure::INVALID);
    groups_refused(fn() => PostRequest::fromApi(['text' => 'x', 'accounts' => ['x'], 'platforms' => ['x']]), Failure::INVALID);
    groups_refused(fn() => PostRequest::fromApi(['text' => 'x', 'accounts' => ['x:..']]), Failure::INVALID);
    $direct = $post(['accounts' => ['X:Brand', 'bluesky']]);
    groups_check(
        $direct['status'] === 'published'
        && $direct['accounts'] === ['bluesky:brand.test', 'x:brand']
        && $direct['platforms'] === ['bluesky', 'x']
        && array_column($direct['results'], 'account', 'platform') === ['bluesky' => 'bluesky:brand.test', 'x' => 'x:brand']
        && $sent->getArrayCopy() === ['bluesky:brand.test', 'x:brand'],
        'A post was not sent from the accounts it named',
    );

    // Groups name accounts, one per site; a post to a group goes to its accounts.
    groups_refused(fn() => $core->saveGroup('Brand', ['x:brand']), Failure::INVALID);
    groups_refused(fn() => $core->saveGroup('brand', []), Failure::INVALID);
    groups_refused(fn() => $core->saveGroup('brand', ['x:brand', 'x:personal']), Failure::INVALID, 'one account per site');
    groups_refused(fn() => $core->saveGroup('brand', ['x']), Failure::INVALID, 'Name one');
    groups_refused(fn() => $core->saveGroup('brand', ['x:nobody']), Failure::NOT_FOUND);
    $core->saveGroup('personal', ['x:personal']);
    groups_check(
        $core->saveGroup('brand', ['x:brand', 'bluesky'])['groups'] === [
            ['name' => 'brand', 'accounts' => ['x:brand', 'bluesky:brand.test']],
            ['name' => 'personal', 'accounts' => ['x:personal']],
        ]
        && $core->accounts()['groups'][0]['name'] === 'brand',
        'Groups were not saved',
    );
    $sent->exchangeArray([]);
    $grouped = PostRequest::fromApi(['text' => 'To the brand', 'group' => 'brand', 'mode' => 'draft']);
    $draft = $core->create($grouped);
    groups_check($draft['accounts'] === ['bluesky:brand.test', 'x:brand'], 'A group post did not take its accounts');
    groups_check($core->create($grouped)['id'] === $draft['id'], 'Repeating a group post was refused');
    groups_check(
        $core->create(PostRequest::fromApi([
            'requestId' => $draft['id'],
            'text' => 'To the brand',
            'accounts' => ['x:brand', 'bluesky:brand.test'],
            'mode' => 'draft',
        ]))['id'] === $draft['id'],
        'The same post named by accounts did not match the group post',
    );
    $narrowed = $post(['group' => 'personal', 'accounts' => ['x'], 'mode' => 'draft']);
    groups_check($narrowed['accounts'] === ['x:personal'], 'A bare site did not take the group account there');
    groups_refused(fn() => $post(['group' => 'personal', 'accounts' => ['bluesky']]), Failure::INVALID, 'no Bluesky');
    groups_refused(fn() => $post(['group' => 'missing']), Failure::NOT_FOUND);
    groups_check(count($sent) === 0, 'A draft was sent');
    // Changing the group later leaves the post's accounts as they were.
    $core->saveGroup('brand', ['x:personal']);
    groups_check($core->find($draft['id'])['accounts'] === ['bluesky:brand.test', 'x:brand'], 'A post followed its group');
    $core->saveGroup('brand', ['x:brand', 'bluesky:brand.test']);

    // The history filters by account and by group.
    // Posts written in the same second come in ID order, so compare the sets.
    $ids = static function (array $page): array {
        $ids = array_column($page['posts'], 'id');
        sort($ids);
        return $ids;
    };
    groups_check(
        $ids($core->list(account: 'x:personal')) === [$narrowed['id']]
        && $ids($core->list(group: 'brand')) === $ids(['posts' => [$draft, $direct]])
        && $ids($core->list(account: 'x:nobody')) === [],
        'Filtering posts by account or group failed',
    );

    // A post named only a site before it had several accounts: it is not guessed which one sends it.
    $db = $app->container->get(Database::class);
    $legacyId = PostRequest::uuid();
    $db->table('posts')->insert([
        'id' => $legacyId,
        'text' => 'Written before accounts',
        'platforms' => json_encode(['x']),
        'fingerprint' => str_repeat('0', 64),
        'status' => 'draft',
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    $unclear = $core->publish($legacyId);
    groups_check(
        $unclear['status'] === 'failed'
        && str_contains($unclear['results'][0]['error'], 'no single X account')
        && count($sent) === 0,
        'A bare site was sent from a guessed account',
    );

    // Removing an account takes it out of its groups.
    $core->removeAccount('x:brand');
    groups_check(
        array_column($core->groups(), 'accounts', 'name')['brand'] === ['bluesky:brand.test'],
        'A removed account stayed in its group',
    );
    groups_check($core->defaultAccounts() === ['x:personal', 'bluesky:brand.test'], 'Default accounts were wrong');

    // Before a site gains a second account, posts that name only the site keep the account they were written for.
    $sessions->import(['threads' => ['handle' => 'personal', 'session' => $empty]], 'test');
    $scheduledId = PostRequest::uuid();
    $db->table('posts')->insert([
        'id' => $scheduledId,
        'text' => 'Scheduled before a second account',
        'platforms' => json_encode(['threads', 'x:personal']),
        'fingerprint' => str_repeat('0', 64),
        'status' => 'scheduled',
        'scheduled_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
    groups_check(
        $core->importSessions(['threads' => ['handle' => 'Brand', 'session' => $empty]], 'test') === ['threads:brand'],
        'Importing a second account did not name it',
    );
    groups_check(
        $core->find($scheduledId)['accounts'] === ['threads:personal', 'x:personal']
        && $core->find($legacyId)['accounts'] === ['x'],
        'A post naming only the site lost the account it was written for',
    );

    // A lost response repeated as first sent finds its post, though the site it named alone has gained an account.
    $sessions->remove('threads:brand');
    $repeat = PostRequest::fromApi(['text' => 'Repeat me', 'platforms' => ['threads'], 'mode' => 'draft']);
    $first = $core->create($repeat);
    $sessions->import(['threads' => ['handle' => 'brand', 'session' => $empty]], 'test');
    groups_check(
        $core->create($repeat)['id'] === $first['id'] && $first['accounts'] === ['threads:personal'],
        'A repeated request was refused after its site gained an account',
    );
    groups_refused(
        fn() => $core->create(PostRequest::fromApi([
            'text' => 'A new post',
            'platforms' => ['threads'],
            'mode' => 'draft',
        ])),
        Failure::INVALID,
        'threads:brand or threads:personal',
    );

    // The HTTP door: account IDs in paths, groups, and filters.
    $api = new Api($app)->withHeaders(['Host' => '127.0.0.1:8087'])->withToken($token);
    $sessions->import(['x' => ['handle' => 'brand', 'session' => $empty]], 'test');
    $api->post('/api/v1/accounts/x/check', [])->assertStatus(422);
    $api->post('/api/v1/accounts/' . rawurlencode('x:brand') . '/check', [])
        ->assertStatus(200)
        ->assertJson('id', 'x:brand')
        ->assertJson('available', true);
    $api->post('/api/v1/accounts/x:personal/check', [])->assertStatus(200)->assertJson('handle', 'personal');
    $api->post('/api/v1/accounts/bluesky/check', [])->assertStatus(200)->assertJson('id', 'bluesky:brand.test');
    $api->post('/api/v1/accounts/x:nobody/check', [])->assertStatus(404);
    $api->patch('/api/v1/accounts/x:brand', ['enabled' => false])->assertStatus(200);
    groups_check(!$sessions->enabled('x:brand') && $sessions->enabled('x:personal'), 'Turning off one account turned off another');
    $api->put('/api/v1/groups/launch', ['accounts' => ['x:brand', 'bluesky']])
        ->assertStatus(200)
        ->assertJson('groups.0.name', 'brand')
        ->assertJson('groups.1.accounts', ['x:brand', 'bluesky:brand.test']);
    $api->put('/api/v1/groups/launch', ['accounts' => ['x:brand', 'x:personal']])->assertStatus(422);
    $api->get('/api/v1/accounts')->assertStatus(200)->assertJson('groups.1.name', 'launch');
    $created = $api->post('/api/v1/posts', ['text' => 'Launch day', 'group' => 'launch', 'mode' => 'draft'])
        ->assertStatus(200)
        ->assertJson('accounts', ['bluesky:brand.test', 'x:brand'])
        ->json();
    $launched = array_column($api->get('/api/v1/posts?group=launch')->assertStatus(200)->json('posts'), 'id');
    groups_check(
        in_array($created['id'], $launched, true) && !in_array($narrowed['id'], $launched, true),
        'Filtering posts by group over HTTP failed',
    );
    $personal = array_column($api->get('/api/v1/posts?account=' . rawurlencode('x:personal'))->json('posts'), 'id');
    groups_check(
        in_array($narrowed['id'], $personal, true) && !in_array($created['id'], $personal, true),
        'Filtering posts by account over HTTP failed',
    );
    $api->delete('/api/v1/groups/launch')->assertStatus(200);
    $api->delete('/api/v1/groups/launch')->assertStatus(404);
    $api->delete('/api/v1/accounts/x:brand')->assertStatus(200);
    groups_check(!in_array('x:brand', $sessions->ids(), true), 'Removing an account over HTTP kept it');

    echo "Group checks passed: legacy sessions, several accounts per site, explicit destinations, groups, history filters, account removal, and the HTTP door.\n";
} finally {
    test_remove($directory);
}
