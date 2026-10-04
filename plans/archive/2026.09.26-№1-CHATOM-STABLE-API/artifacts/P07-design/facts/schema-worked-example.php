<?php

// Worked example of the P07 kernel parts that need no Laravel (G-07): naming, compile (order, applicability,
// every compile problem), collisions, connection identity, status classification, comparator.
// Run from the repository root:
//   php plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P07-design/facts/schema-worked-example.php \
//     | diff - plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P07-design/facts/schema-worked-example.out
// Stubs: ErrorCode (P04.3 adds the P07 cases for real). Code under test: artifacts/P07-design/code/**.

declare(strict_types=1);

namespace {
    spl_autoload_register(static function (string $class): void {
        $roots = [
            'Chatom\\Schema\\' => __DIR__.'/../code/packages/core/src/Schema/',
            'Chatom\\Attachments\\Internal\\Schema\\' => __DIR__.'/../code/packages/attachments/src/Internal/Schema/',
            'Chatom\\Webhooks\\Internal\\Schema\\' => __DIR__.'/../code/packages/webhooks/src/Internal/Schema/',
            'Chatom\\Poll\\Internal\\Schema\\' => __DIR__.'/../code/packages/poll/src/Internal/Schema/',
            'Chatom\\Forum\\Internal\\Schema\\' => __DIR__.'/../code/packages/forum/src/Internal/Schema/',
            'Chatom\\' => __DIR__.'/../../P04-design/code/packages/core/src/',
        ];
        foreach ($roots as $prefix => $dir) {
            if (str_starts_with($class, $prefix)) {
                $file = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($file)) {
                    require $file;
                }

                return;
            }
        }
    }, prepend: true);
}

namespace Chatom\Errors\Enums {
    enum ErrorCode: string
    {
        case InvalidSchema = 'invalid_schema';
        case SchemaConflict = 'schema_conflict';
        case SpaceDefinitionDrift = 'space_definition_drift';
        case RepairRefused = 'repair_refused';

        public function category(): ErrorCategory
        {
            return $this === self::InvalidSchema ? ErrorCategory::Invalid : ErrorCategory::Conflict;
        }
    }
}

namespace Example {
    use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
    use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
    use Chatom\Poll\Internal\Schema\PollSchemaComponent;
    use Chatom\Schema\Contracts\SchemaComponent;
    use Chatom\Schema\Data\SchemaSpace;
    use Chatom\Schema\Enums\IdStrategy;
    use Chatom\Schema\Exceptions\InvalidSchemaException;
    use Chatom\Schema\Internal\Components\AuditSchemaComponent;
    use Chatom\Schema\Internal\Components\CoreSchemaComponent;
    use Chatom\Schema\Internal\Data\ExpectedSchema;
    use Chatom\Schema\Internal\Services\ConnectionIdentity;
    use Chatom\Schema\Internal\Services\SchemaComparator;
    use Chatom\Schema\Internal\Services\SchemaCompiler;
    use Chatom\Schema\Internal\Services\SchemaNames;
    use Chatom\Schema\Internal\Services\SchemaStatus;
    use Chatom\Schema\Internal\Services\StorageCollisionDetector;
    use Chatom\Schema\Internal\Steps\V1\CreateChannels;

    function section(string $title): void
    {
        echo "\n## {$title}\n";
    }

    /** @param  array<string, class-string>  $steps  @param  list<string>  $tables  @param  list<string>  $deps */
    function component(string $id, array $tables, array $steps, array $deps = [], ?\Closure $applies = null): SchemaComponent
    {
        return new class($id, $tables, $steps, $deps, $applies) implements SchemaComponent
        {
            public function __construct(private string $id, private array $tables, private array $steps, private array $deps, private ?\Closure $applies) {}

            public function id(): string
            {
                return $this->id;
            }

            public function tables(): array
            {
                return $this->tables;
            }

            public function steps(): array
            {
                return $this->steps;
            }

            public function dependsOn(): array
            {
                return $this->deps;
            }

            public function appliesTo(SchemaSpace $space): bool
            {
                return $this->applies === null || ($this->applies)($space);
            }
        };
    }

    function problems(\Closure $compile): void
    {
        try {
            $compile();
            echo "compiled (no problems)\n";
        } catch (InvalidSchemaException $exception) {
            echo $exception->errorCode().' '.count($exception->problems())." problem(s)\n";
            foreach ($exception->problems() as $problem) {
                echo "  - {$problem}\n";
            }
        }
    }

    echo "# P07 schema kernel — worked example\n";

    section('1 names');
    echo SchemaNames::identifier('chatom_messages', 'channel_position_unique'), "\n";
    $long = SchemaNames::identifier('tenant_acme_corporation_forum_category_tag_rules', 'tag_group_id_fk');
    echo $long, ' (', strlen($long), " bytes)\n";
    echo SchemaNames::identifier('x_'.str_repeat('a', 61), 'idx'), "\n";
    foreach (['default', 'crm-alias', 'Sales Team', '__eu__', 'ÄÖ'] as $id) {
        echo "slug [{$id}] => [", SchemaNames::spaceSlug($id), "]\n";
    }
    echo SchemaNames::migration('crm_alias', 'core', '2026_10_01_000002_create_channels'), "\n";
    try {
        SchemaNames::parseStepId('v1_create_channels');
    } catch (\InvalidArgumentException $exception) {
        echo 'InvalidArgumentException: ', $exception->getMessage(), "\n";
    }

    section('2 connection identity');
    $connections = [
        'app' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'eu' => ['driver' => 'pgsql', 'host' => 'DB.EU', 'port' => 5432, 'database' => 'chat', 'search_path' => 'tenant_eu,public', 'prefix' => 'x_'],
        'eu_alias' => ['driver' => 'pgsql', 'host' => 'db.eu', 'database' => 'chat', 'search_path' => ['tenant_eu']],
        'my' => ['driver' => 'mysql', 'write' => ['host' => ['w1', 'w2']], 'database' => 'chat'],
        'ms' => ['driver' => 'sqlsrv', 'database' => 'chat'],
    ];
    $identities = [];
    foreach ($connections as $name => $config) {
        $identities[$name] = ConnectionIdentity::of($name, $config);
        echo "{$name} => {$identities[$name]}\n";
    }

    $real = [new CoreSchemaComponent, new AuditSchemaComponent, new AttachmentsSchemaComponent, new \Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent, new PollSchemaComponent, new ForumSchemaComponent('forum')];
    $spaces = [
        new SchemaSpace('default', true, 'app', '', IdStrategy::Uuid7, 'chatom'),
        new SchemaSpace('crm', false, 'app', '', IdStrategy::Bigint, 'crm_chat', ['attachments' => 'crm_files']),
        new SchemaSpace('forum', false, 'app', '', IdStrategy::Uuid7, 'chatom_forum'),
        new SchemaSpace('eu', false, 'eu', 'x_', IdStrategy::Ulid, 'chatom'),
    ];

    section('3 compile: component order, applicability, plan');
    $compiled = (new SchemaCompiler)->compile($real, $spaces, $identities);
    echo 'components: ', implode(' → ', array_keys($compiled->components)), "\n";
    foreach ($compiled->applicable as $space => $ids) {
        echo "{$space}: ", implode(', ', $ids), ' (', count($compiled->plan($space)), " migrations)\n";
    }
    echo "plan[crm]:\n";
    foreach ($compiled->plan('crm') as $step) {
        echo "  {$step->migration}\n";
    }
    echo 'plan[forum] first/last: ', $compiled->plan('forum')[0]->migration, ' … ', $compiled->plan('forum')[count($compiled->plan('forum')) - 1]->migration, "\n";
    echo "physical: crm attachments={$spaces[1]->table('attachments')} messages={$spaces[1]->table('messages')}; eu channels in database={$spaces[3]->databaseTable('channels')}\n";
    echo 'referenceable(poll): ', implode(',', $compiled->referenceable('poll')), "\n";

    section('4 fingerprints (connection excluded)');
    foreach ($spaces as $space) {
        echo "{$space->id}: ", substr($space->fingerprint(), 0, 16), "\n";
    }
    $moved = new SchemaSpace('crm', false, 'eu', 'x_', IdStrategy::Bigint, 'crm_chat', ['attachments' => 'crm_files']);
    echo 'crm moved to another connection keeps its fingerprint: ', var_export($moved->fingerprint() === $spaces[1]->fingerprint(), true), "\n";
    $rekeyed = new SchemaSpace('crm', false, 'app', '', IdStrategy::Uuid7, 'crm_chat', ['attachments' => 'crm_files']);
    echo 'crm with another id strategy changes it: ', var_export($rekeyed->fingerprint() !== $spaces[1]->fingerprint(), true), "\n";

    section('5 compile problems (all reported at once)');
    $step = CreateChannels::class;
    problems(static fn () => (new SchemaCompiler)->compile([
        component('core', ['channels'], ['2026_10_01_000001_create_channels' => $step]),
        component('core', ['x'], ['2026_10_01_000001_x' => $step]),
        component('Bad-Id', ['y'], ['2026_10_01_000001_y' => $step]),
        component('dup', ['channels', 'Bad Table'], ['2026_10_01_000002_b' => $step, '2026_10_01_000001_a' => \stdClass::class, 'v1_c' => $step]),
        component('empty', ['e'], []),
        component('early', ['early_t'], ['2026_09_01_000000_early' => CreateChannels::class], ['core']),
        component('same', ['same_t'], ['2026_10_01_000001_same' => \Chatom\Schema\Internal\Steps\V1\CreateMembers::class], ['core']),
        component('ghost', ['g'], ['2026_10_02_000000_g' => \Chatom\Schema\Internal\Steps\V1\CreateMessages::class], ['missing']),
        component('a', ['a_t'], ['2026_10_03_000000_a' => \Chatom\Schema\Internal\Steps\V1\CreatePins::class], ['b']),
        component('b', ['b_t'], ['2026_10_04_000000_b' => \Chatom\Schema\Internal\Steps\V1\CreateReactions::class], ['a']),
        component('forumish', ['topics'], ['2026_10_05_000000_t' => \Chatom\Schema\Internal\Steps\V1\CreateMentions::class], ['core'], static fn (SchemaSpace $s): bool => $s->id === 'forum'),
    ], [
        new SchemaSpace('default', true, 'app', '', IdStrategy::Uuid7, 'chatom', ['nope' => 'x']),
        new SchemaSpace('crm-x', false, 'app', '', IdStrategy::Uuid7, 'chatom'),
        new SchemaSpace('crm_x', false, 'app', '', IdStrategy::Uuid7, 'crm'),
        new SchemaSpace('main', true, 'app', '', IdStrategy::Uuid7, 'main'),
        new SchemaSpace('far', false, 'nowhere', '', IdStrategy::Uuid7, 'far'),
        new SchemaSpace('mssql', false, 'ms', '', IdStrategy::Uuid7, 'ms'),
        new SchemaSpace('long', false, 'app', '', IdStrategy::Uuid7, str_repeat('p', 60)),
    ], $identities));

    section('6 applicability: a dependent that applies without its dependency');
    problems(static fn () => (new SchemaCompiler)->compile([
        component('core', ['channels'], ['2026_10_01_000001_create_channels' => $step], [], static fn (SchemaSpace $s): bool => $s->isDefault),
        component('poll', ['poll_votes'], ['2026_10_01_000301_create_poll_votes' => \Chatom\Poll\Internal\Schema\Steps\V1\CreatePollVotes::class], ['core']),
    ], [new SchemaSpace('default', true, 'app', '', IdStrategy::Uuid7, 'chatom'), new SchemaSpace('crm', false, 'app', '', IdStrategy::Uuid7, 'crm')], $identities));

    section('7 collisions (StorageCollisionDetector, pure)');
    foreach (StorageCollisionDetector::problems([
        ['identity' => $identities['eu'], 'table' => 'x_chatom_channels', 'owner' => 'eu/core'],
        ['identity' => $identities['eu_alias'], 'table' => 'X_CHATOM_CHANNELS', 'owner' => 'eu2/core'],
        ['identity' => $identities['app'], 'table' => 'x_chatom_channels', 'owner' => 'default/core'],
    ]) as $problem) {
        echo "- {$problem}\n";
    }
    echo "(same host/database/search_path on two connection names collide; another database does not)\n";
    problems(static fn () => (new SchemaCompiler)->compile($real, [
        new SchemaSpace('default', true, 'app', '', IdStrategy::Uuid7, 'chatom'),
        new SchemaSpace('forum', false, 'app', '', IdStrategy::Uuid7, 'chatom'),
    ], $identities));

    section('8 status (journal × files)');
    $plan = $compiled->plan('crm');
    $journal = [$plan[0]->migration, $plan[1]->migration, $plan[2]->migration, '2026_10_01_000099_chatom_old_core_create_legacy'];
    $files = [$plan[0]->migration => 'f', $plan[2]->migration => 'f', $plan[3]->migration => 'f'];
    $counts = [];
    foreach ((new SchemaStatus)->rows($compiled, $journal, $files) as $row) {
        $counts[$row['state']] = ($counts[$row['state']] ?? 0) + 1;
        if ($row['space'] === 'crm' && in_array($row['step'], [$plan[0]->step, $plan[1]->step, $plan[3]->step, $plan[4]->step], true) || $row['state'] === 'orphaned') {
            echo "{$row['state']}: {$row['migration']}\n";
        }
    }
    ksort($counts);
    echo json_encode($counts), "\n";

    section('9 comparator (pgsql, synthetic actual)');
    $expected = new ExpectedSchema;
    $expected->tables['chatom_pins'] = [
        'columns' => ['id' => ['type' => 'uuid', 'nullable' => false], 'channel_id' => ['type' => 'uuid', 'nullable' => false], 'pinned_at' => ['type' => 'dateTime', 'nullable' => false], 'note' => ['type' => 'geometry', 'nullable' => true]],
        'primary' => ['id'],
        'indexes' => ['chatom_pins_channel_message_unique' => ['columns' => ['channel_id', 'message_id'], 'unique' => true], 'chatom_pins_message_id_idx' => ['columns' => ['message_id'], 'unique' => false]],
        'foreign' => ['chatom_pins_channel_id_fk' => ['columns' => ['channel_id'], 'on' => 'chatom_channels', 'references' => ['id'], 'on_delete' => 'cascade', 'on_update' => 'no action', 'definition' => ['name' => 'foreign', 'columns' => ['channel_id'], 'references' => ['id'], 'on' => 'chatom_channels', 'onDelete' => 'cascade']]],
        'objects' => ['chatom_pins_state_check' => ['kind' => 'check', 'definition' => 'score >= 0']],
    ];
    $expected->tables['chatom_mentions'] = ['columns' => [], 'primary' => [], 'indexes' => [], 'foreign' => [], 'objects' => []];
    $actual = ['chatom_pins' => [
        'columns' => [
            ['name' => 'id', 'type_name' => 'uuid', 'type' => 'uuid', 'nullable' => false],
            ['name' => 'channel_id', 'type_name' => 'varchar', 'type' => 'varchar(64)', 'nullable' => true],
            ['name' => 'pinned_at', 'type_name' => 'timestamp', 'type' => 'timestamp without time zone', 'nullable' => false],
            ['name' => 'note', 'type_name' => 'geometry', 'type' => 'geometry', 'nullable' => true],
            ['name' => 'legacy', 'type_name' => 'text', 'type' => 'text', 'nullable' => true],
        ],
        'indexes' => [
            ['name' => 'chatom_pins_pkey', 'columns' => ['id'], 'unique' => true, 'primary' => true],
            ['name' => 'chatom_pins_channel_message_unique', 'columns' => ['message_id', 'channel_id'], 'unique' => true, 'primary' => false],
            ['name' => 'chatom_pins_channel_id_index', 'columns' => ['channel_id'], 'unique' => false, 'primary' => false],
        ],
        'foreign_keys' => [['name' => 'chatom_pins_channel_id_fk', 'columns' => ['channel_id'], 'foreign_table' => 'chatom_channels', 'foreign_columns' => ['id'], 'on_delete' => 'set null', 'on_update' => 'cascade', 'definition_verified' => true]],
        'objects' => ['chatom_pins_old_check' => ['kind' => 'check', 'definition' => 'score >= 0', 'enforced' => true]],
    ]];
    foreach ((new SchemaComparator)->compare($expected, $actual, 'pgsql', ['chatom_pins', 'chatom_scratch']) as $finding) {
        echo $finding->line(), "\n";
    }
    echo "sqlite FK match by signature:\n";
    $sqliteActual = $actual;
    $sqliteActual['chatom_pins']['foreign_keys'][0]['name'] = null;
    $sqliteActual['chatom_pins']['foreign_keys'][0]['definition_verified'] = false;
    $sqliteActual['chatom_pins']['foreign_keys'][0]['on_delete'] = 'cascade';
    foreach ((new SchemaComparator)->compare($expected, $sqliteActual, 'sqlite') as $finding) {
        if (str_contains($finding->kind, 'foreign')) {
            echo $finding->line(), "\n";
        }
    }
    echo "(signature matched; SQLite deferrability is unverified, repair refused)\n";
}
