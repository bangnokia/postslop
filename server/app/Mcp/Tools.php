<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Core\Failure;
use App\Core\Platforms;
use App\Core\PostRequest;
use App\Core\Publishing;

/** MCP names and input shapes; persistence and publishing stay in the core. */
final readonly class Tools
{
    public function __construct(
        private Publishing $publishing,
    ) {}

    public static function definitions(): array
    {
        $id = [
            'type' => 'string',
            'pattern' => '^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$',
            'description' => 'A lowercase UUID. For a new draft, generate it once and reuse it after a lost response.',
        ];
        $account = self::account();
        $group = self::group();
        $content = self::content();
        $definitions = [
            'postslop_accounts' => [
                'description' => 'List accounts (each id is site:handle, such as x:yourname; a site may hold several), their availability, text/image/video limits and failure details, and the groups of accounts a post can go to together. Use available accounts only; ask the user to reconnect unavailable accounts. An account with checking true is being checked in the background and shows its last check meanwhile; call this again in a few seconds for the result (a YouTube check takes up to a minute). Never request browser cookies.',
                'inputSchema' => self::object([]),
            ],
            'postslop_check_account' => [
                'description' => 'Refresh the sign-in status of one account without checking the other sites. The check runs in the background: this answers at once with checking true, and postslop_accounts gives the result once checking is false. Returns metadata, never credentials.',
                'inputSchema' => self::object(['account' => $account], ['account']),
            ],
            'postslop_list_posts' => [
                'description' => 'List saved posts and delivery results, newest first. Pass next from the previous response as before for another page.',
                'inputSchema' => self::object([
                    'statuses' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'string',
                            'enum' => [
                                'draft',
                                'scheduled',
                                'queued',
                                'publishing',
                                'published',
                                'partial',
                                'failed',
                                'unknown',
                            ],
                        ],
                        'maxItems' => 8,
                    ],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'account' => [...$account, 'description' => 'Only posts to this account.'],
                    'group' => [...$group, 'description' => 'Only posts to the accounts of this group.'],
                    'before' => [
                        'type' => 'string',
                        'pattern' => '^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$',
                        'description' => 'Use next from the previous page.',
                    ],
                ]),
            ],
            'postslop_get_post' => [
                'description' => 'Read a post and each delivery result. Poll this after publishing until the post has finished. An unknown result may already be live: never retry it or create a replacement.',
                'inputSchema' => self::object(['id' => $id], ['id']),
            ],
            'postslop_create_draft' => [
                'description' => 'Save a draft; never publishes or schedules. Name its destinations explicitly, as accounts and/or a group, and give a stable requestId. Repeating the same requestId/content returns the existing post, even if it has since been published.',
                'inputSchema' => self::object(['requestId' => $id, ...$content], ['requestId', 'text']),
            ],
            'postslop_update_draft' => [
                'description' => 'Replace all text, destinations, images and video of an editable post and return it to draft, clearing any schedule. Send its accounts (the post\'s accounts field) or a group, all images to keep, or [] to remove them; omit video to remove it. Read the post first. Schedule again explicitly if wanted.',
                'inputSchema' => self::object(['id' => $id, ...$content], ['id', 'text', 'images']),
            ],
            'postslop_schedule_post' => [
                'description' => 'Schedule an existing draft or move its schedule, only when the user explicitly asks. Resolve their timezone and send an ISO 8601 timestamp with an offset. null cancels the schedule and returns it to draft. The running server sends it through its queues when due.',
                'inputSchema' => self::object([
                    'id' => $id,
                    'scheduledAt' => [
                        'type' => ['string', 'null'],
                        'pattern' => '^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$',
                        'description' => 'Date and time with a timezone, for example 2027-01-02T09:00:00+07:00, or null to unschedule.',
                    ],
                ], ['id', 'scheduledAt']),
            ],
            'postslop_publish_post' => [
                'description' => 'Publish an existing draft or scheduled post NOW, only when the user explicitly asks. Queues each destination and answers immediately; this is not confirmation of publication. Poll postslop_get_post and report each delivery URL/error. Repeating this ID never sends twice; it does not retry failed or unknown deliveries.',
                'inputSchema' => self::object(['id' => $id], ['id']),
            ],
        ];
        foreach ($definitions as $name => &$definition) {
            $readOnly = in_array(
                $name,
                ['postslop_accounts', 'postslop_check_account', 'postslop_list_posts', 'postslop_get_post'],
                true,
            );
            $definition = [
                'name' => $name,
                ...$definition,
                'annotations' => [
                    'readOnlyHint' => $readOnly,
                    'destructiveHint' => in_array(
                        $name,
                        ['postslop_update_draft', 'postslop_schedule_post', 'postslop_publish_post'],
                        true,
                    ),
                    'idempotentHint' => true,
                    'openWorldHint' => in_array(
                        $name,
                        [
                            'postslop_accounts',
                            'postslop_check_account',
                            'postslop_schedule_post',
                            'postslop_publish_post',
                        ],
                        true,
                    ),
                ],
            ];
        }
        return $definitions;
    }

    public function call(string $name, \stdClass $arguments): array
    {
        $input = Arguments::validate($arguments, self::definitions()[$name]['inputSchema']);
        return match ($name) {
            'postslop_accounts' => $this->publishing->accountsQueued(),
            'postslop_check_account' => $this->publishing->checkQueued($input['account']),
            'postslop_list_posts' => $this->publishing->list(
                $input['statuses'] ?? [],
                $input['limit'] ?? 20,
                $input['before'] ?? null,
                $input['account'] ?? null,
                $input['group'] ?? null,
            ),
            'postslop_get_post' => $this->publishing->find($input['id']),
            'postslop_create_draft' => $this->publishing->createQueued(PostRequest::fromApi([
                ...$input,
                'mode' => 'draft',
            ])),
            'postslop_update_draft' => $this->publishing->updateQueued($input['id'], PostRequest::fromApi([
                ...$input,
                'requestId' => $input['id'],
                'mode' => 'draft',
            ])),
            'postslop_schedule_post' => $this->publishing->schedule($input['id'], self::time($input['scheduledAt'])),
            'postslop_publish_post' => $this->publishing->queue($input['id']),
        };
    }

    /** An account's ID from postslop_accounts, or a bare site while it holds one account. */
    private static function account(): array
    {
        return [
            'type' => 'string',
            'pattern' =>
                '^(?:' . implode('|', array_map(preg_quote(...), Platforms::IDS)) . ')(?::[A-Za-z0-9._-]{1,100})?$',
            'description' => 'An account id from postslop_accounts, such as x:yourname. A bare site, such as x, works only while that site has one account.',
        ];
    }

    private static function group(): array
    {
        return [
            'type' => 'string',
            'pattern' => '^[a-z0-9][a-z0-9-]{0,39}$',
            'description' => 'A group name from postslop_accounts.',
        ];
    }

    private static function content(): array
    {
        return [
            'text' => [
                'type' => 'string',
                'maxLength' => 3000,
                'description' => 'The post. For YouTube, the first line is the video\'s title (required, at most 100 characters) and the rest its description; YouTube allows no < or >. Instagram and YouTube take only one video, no images.',
            ],
            'accounts' => [
                'type' => 'array',
                'items' => self::account(),
                'minItems' => 1,
                'maxItems' => count(Platforms::IDS),
                'description' => 'Where the post goes: account ids from postslop_accounts, at most one per site. With group, a bare site picks the group\'s account there. When a site has several accounts, never guess one: ask the user.',
            ],
            'group' => [
                ...self::group(),
                'description' => 'A group name from postslop_accounts: the post goes to its accounts, or with accounts, to the group\'s account on each site named.',
            ],
            'images' => [
                'type' => 'array',
                'maxItems' => PostRequest::MAX_IMAGES,
                'description' => 'JPEG, PNG or WebP, at most 5 MiB each, sent as they are: Postslop resizes them for each site. Send base64 bytes, never paths or URLs. Include alt text.',
                'items' => self::object([
                    'data' => ['type' => 'string', 'maxLength' => 6_990_508],
                    'mimeType' => ['type' => 'string', 'enum' => ['image/jpeg', 'image/png', 'image/webp']],
                    'alt' => ['type' => 'string', 'maxLength' => 1000],
                ], ['data', 'alt']),
            ],
            'video' => [
                ...self::object([
                    'data' => ['type' => 'string', 'maxLength' => 27_962_028],
                    'mimeType' => ['type' => 'string', 'enum' => ['video/mp4', 'video/quicktime']],
                    'alt' => ['type' => 'string', 'maxLength' => 1000],
                ], ['data']),
                'description' => 'One MP4 or MOV video of at most 20 MiB, as base64 bytes, instead of images. Only for destinations whose maxVideoSeconds in postslop_accounts is set; the video must not run longer than any of them. A larger video (Instagram and YouTube take up to 100 MiB) can only be posted with the postslop command line on the server, by file path; MCP never reads files on the server.',
            ],
        ];
    }

    private static function object(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => (object) $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    private static function time(?string $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($time === false || $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw Failure::invalid('scheduledAt must be a real date and time with a timezone.');
        }
        return $time;
    }
}
