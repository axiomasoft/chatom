<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Coverage of the chatom:make-extension generator command (Slice 7a). Mirrors
 * MakeSpaceCommandTest discipline: each test drives the artisan command in the
 * Testbench app, asserts the per-flag set of files scaffolded into
 * app/Chatom/Extensions/<Studly>, reads their CONTENT (never relies on a file
 * being absent between runs), and the whole app/Chatom tree plus the temp
 * migration dir are removed in afterEach. Migrations are redirected to a
 * throwaway temp path (config('chatom.migrations.path')) so the command never
 * writes into the real package/database/migrations.
 */
beforeEach(function (): void {
    $this->genDir = sys_get_temp_dir().'/chatom_ext_gen_'.uniqid('', true);

    ChatomConfig::set('chatom.migrations.path', $this->genDir);
});

afterEach(function (): void {
    $dir = app_path('Chatom');

    if (File::isDirectory($dir)) {
        File::deleteDirectory($dir);
    }

    $files = new Filesystem;

    if ($files->isDirectory($this->genDir)) {
        $files->deleteDirectory($this->genDir);
    }
});

/**
 * The single generated migration file for a stateful kind, read from the temp
 * generation dir. Returns null when none was written (render-only).
 */
function generatedExtensionMigration(string $dir): ?string
{
    $files = (new Filesystem)->glob($dir.'/*.php');

    return $files === [] || $files === false ? null : $files[0];
}

/**
 * All generated child-table migration files in the temp dir (there should be
 * exactly one per table; used to prove --force pruned the prior one).
 *
 * @return array<int, string>
 */
function generatedExtensionMigrations(string $dir): array
{
    $files = (new Filesystem)->glob($dir.'/*.php');

    return $files === false ? [] : $files;
}

// 1. Per-flag file generation ------------------------------------------------

it('default (stateful non-interactive): payload + child model + migration, no handler', function (): void {
    $exit = Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);

    expect($exit)->toBe(0)
        ->and(File::exists(app_path('Chatom/Extensions/Poll/PollData.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Poll/PollExtension.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Poll/Poll.vue')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Poll/PollHandler.php')))->toBeFalse();

    // A timestamped child-table migration was written into the temp dir.
    $migration = generatedExtensionMigration($this->genDir);

    expect($migration)->not->toBeNull()
        ->and(basename((string) $migration))->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_create_chatom_acme_poll_extensions_table\.php$/');
});

it('--interactive (stateful + interactive): also emits the handler', function (): void {
    $exit = Artisan::call('chatom:make-extension', ['slug' => 'acme.poll', '--interactive' => true]);

    expect($exit)->toBe(0)
        ->and(File::exists(app_path('Chatom/Extensions/Poll/PollData.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Poll/PollExtension.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Poll/PollHandler.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Poll/Poll.vue')))->toBeTrue()
        ->and(generatedExtensionMigration($this->genDir))->not->toBeNull();
});

it('--render-only (inline): ONLY payload + Vue renderer, no model/migration/handler', function (): void {
    $exit = Artisan::call('chatom:make-extension', ['slug' => 'acme.banner', '--render-only' => true]);

    expect($exit)->toBe(0)
        ->and(File::exists(app_path('Chatom/Extensions/Banner/BannerData.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Banner/Banner.vue')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Extensions/Banner/BannerExtension.php')))->toBeFalse()
        ->and(File::exists(app_path('Chatom/Extensions/Banner/BannerHandler.php')))->toBeFalse()
        ->and(generatedExtensionMigration($this->genDir))->toBeNull();
});

it('always emits the Vue renderer carrying the required fallbackText', function (): void {
    // The renderer-or-fallback contract: every shape ships a Vue renderer that
    // declares a non-blank fallbackText so an unregistered engine never blanks.
    foreach ([[], ['--interactive' => true], ['--render-only' => true]] as $flags) {
        Artisan::call('chatom:make-extension', ['slug' => 'acme.poll', ...$flags, '--force' => true]);

        $renderer = File::get(app_path('Chatom/Extensions/Poll/Poll.vue'));

        expect($renderer)->toContain('"acme.poll"')
            ->toContain('Poll (acme.poll)'); // the fallbackText token

        File::deleteDirectory(app_path('Chatom'));
    }
});

// 2. Generated code validity -------------------------------------------------

it('renders a valid payload DTO implementing MessageNodePayload with fromArray/toArray/rules', function (): void {
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);

    $path = app_path('Chatom/Extensions/Poll/PollData.php');
    $payload = File::get($path);

    expect($payload)->toContain('namespace App\\Chatom\\Extensions\\Poll;')
        ->toContain('use Chatom\\Documents\\Contracts\\MessageNodePayload;')
        ->toContain('final readonly class PollData implements MessageNodePayload')
        ->toContain('public static function fromArray(array $data): self')
        ->toContain('public function toArray(): array')
        ->toContain('public function rules(): array');

    // php -l proves the generated file parses without a fatal error.
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $code);

    expect($code)->toBe(0, implode("\n", $output));
});

it('renders a valid handler implementing ExtensionHandler for --interactive', function (): void {
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll', '--interactive' => true]);

    $path = app_path('Chatom/Extensions/Poll/PollHandler.php');
    $handler = File::get($path);

    expect($handler)->toContain('namespace App\\Chatom\\Extensions\\Poll;')
        ->toContain('use Chatom\\Documents\\Contracts\\ExtensionHandler;')
        ->toContain('final readonly class PollHandler implements ExtensionHandler')
        ->toContain('public function handle(string $actionId, mixed $value, Model $instance, Actor $actor): array');

    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $code);

    expect($code)->toBe(0, implode("\n", $output));
});

it('renders a valid child model and migration that parse under php -l', function (): void {
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);

    $model = app_path('Chatom/Extensions/Poll/PollExtension.php');
    $migration = generatedExtensionMigration($this->genDir);

    expect(File::get($model))->toContain('final class PollExtension extends Model')
        ->toContain("public const TABLE = 'chatom_acme_poll_extensions';");

    foreach ([$model, (string) $migration] as $path) {
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $code);
        expect($code)->toBe(0, "php -l failed for {$path}:\n".implode("\n", $output));
        $output = [];
    }
});

// 2b. Vendor-prefix collapse (Phase 6 flagship) ------------------------------

it('collapses the framework vendor: chatom.poll -> chatom_poll_extensions (not doubled)', function (): void {
    // The flagship Phase 6 fix: when the slug's vendor IS the framework vendor
    // ('chatom') the child-table name COLLAPSES the doubled prefix, matching the
    // hand-written poll package rather than emitting chatom_chatom_poll_extensions.
    $exit = Artisan::call('chatom:make-extension', ['slug' => 'chatom.poll']);

    expect($exit)->toBe(0);

    $migration = generatedExtensionMigration($this->genDir);

    expect($migration)->not->toBeNull()
        // Filename carries the collapsed table name.
        ->and(basename((string) $migration))
        ->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_create_chatom_poll_extensions_table\.php$/')
        // And explicitly NOT the doubled form.
        ->and(basename((string) $migration))->not->toContain('chatom_chatom_poll');

    $contents = File::get((string) $migration);

    expect($contents)->toContain('chatom_poll_extensions')
        ->and($contents)->not->toContain('chatom_chatom_poll_extensions');

    // The child model's TABLE const is the same collapsed name (single source of
    // truth the migration references via ::TABLE).
    $model = File::get(app_path('Chatom/Extensions/Poll/PollExtension.php'));

    expect($model)->toContain("public const TABLE = 'chatom_poll_extensions';")
        ->and($model)->not->toContain('chatom_chatom_poll_extensions');
});

it('matches the hand-written poll package table name (ground truth parity)', function (): void {
    // The collapsed name the generator produces for chatom.poll MUST be the exact
    // table the shipped @axiomasoft/chatom-poll/vue migration creates — otherwise the generator
    // would scaffold a divergent table for the framework's own dogfood extension.
    Artisan::call('chatom:make-extension', ['slug' => 'chatom.poll']);

    $groundTruth = __DIR__.'/../../packages/poll/database/migrations/2026_06_30_000001_create_chatom_poll_extensions_table.php';

    expect(File::exists($groundTruth))->toBeTrue();
    expect(File::get($groundTruth))->toContain('chatom_poll_extensions');

    $model = File::get(app_path('Chatom/Extensions/Poll/PollExtension.php'));

    expect($model)->toContain("public const TABLE = 'chatom_poll_extensions';");
});

it('does NOT collapse a third-party vendor: acme.foo -> chatom_acme_foo_extensions', function (): void {
    // Contrast: a vendor that is not the framework keeps its segment.
    $exit = Artisan::call('chatom:make-extension', ['slug' => 'acme.foo']);

    expect($exit)->toBe(0);

    $migration = generatedExtensionMigration($this->genDir);

    expect(basename((string) $migration))
        ->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_create_chatom_acme_foo_extensions_table\.php$/');

    $model = File::get(app_path('Chatom/Extensions/Foo/FooExtension.php'));

    expect($model)->toContain("public const TABLE = 'chatom_acme_foo_extensions';");
});

// 3. Migration applies -------------------------------------------------------

it('emits a child-table migration delegating to SpaceTablesBuilder with the expected table name', function (): void {
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);

    $migration = File::get((string) generatedExtensionMigration($this->genDir));

    expect($migration)->toContain('SpaceTablesBuilder')
        ->toContain('createExtensionTable(')
        ->toContain('dropExtensionTable(')
        ->toContain('PollExtension::TABLE')
        ->toContain('use App\\Chatom\\Extensions\\Poll\\PollExtension;');
});

it('applies the generated child-table schema on SQLite via up()/down()', function (): void {
    // The generated migration delegates the column shape to
    // SpaceTablesBuilder::createExtensionTable(space: default, tableName: TABLE).
    // The app-namespace model class the file references is not autoloadable in
    // Testbench, so we exercise the SAME builder call the migration makes against
    // the resolved table name, on a default-space schema (the FK target messages
    // table must exist first), then tear it down — proving the schema applies and
    // reverses cleanly. Mirrors SpaceMigrationGeneratorTest's up()/down() proof.
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);

    $tableName = 'chatom_acme_poll_extensions';

    $space = (new Space)->id('default')->channelType('messaging');

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);

    $space = $registry->get('default');
    $createdBase = ! Schema::hasTable($space->table('channels'));

    if ($createdBase) {
        (new SpaceTablesBuilder)->createAll($space);
    }

    try {
        (new SpaceTablesBuilder)->createExtensionTable(space: $space, tableName: $tableName);

        expect(Schema::hasTable($tableName))->toBeTrue()
            ->and(Schema::hasColumns($tableName, ['instance_id', 'message_id', 'version', 'data', 'source_type', 'source_id']))->toBeTrue();

        (new SpaceTablesBuilder)->dropExtensionTable($tableName);

        expect(Schema::hasTable($tableName))->toBeFalse();
    } finally {
        Schema::dropIfExists($tableName);

        if ($createdBase) {
            (new SpaceTablesBuilder)->dropAll($space);
        }
    }
});

// 4. Printed registration snippet matches flags ------------------------------

it('prints the stateful non-interactive registration snippet (model, child_table, snapshot)', function (): void {
    $this->artisan('chatom:make-extension', ['slug' => 'acme.poll'])
        ->expectsOutputToContain("'acme.poll' => [")
        ->expectsOutputToContain("'version' => 1,")
        ->expectsOutputToContain('PollData::class,')
        ->expectsOutputToContain("'interactive' => false,")
        ->expectsOutputToContain("'storage' => '".ExtensionTypeDefinition::STORAGE_CHILD_TABLE."',")
        ->expectsOutputToContain("'reference_policy' => '".ExtensionTypeDefinition::POLICY_SNAPSHOT."',")
        ->expectsOutputToContain('PollExtension::class,')
        ->expectsOutputToContain("'node_kind' => '".ExtensionTypeDefinition::NODE_BLOCK."',")
        ->assertExitCode(0);
});

it('prints the handler line ONLY for --interactive and flips interactive to true', function (): void {
    $this->artisan('chatom:make-extension', ['slug' => 'acme.poll', '--interactive' => true])
        ->expectsOutputToContain("'interactive' => true,")
        ->expectsOutputToContain('PollHandler::class,')
        ->expectsOutputToContain('PollExtension::class,')
        ->assertExitCode(0);
});

it('omits the handler line for the default (non-interactive) snippet', function (): void {
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);
    $output = Artisan::output();

    expect($output)->not->toContain('PollHandler::class')
        ->and($output)->toContain('PollExtension::class');
});

it('prints storage:inline and no model line for --render-only', function (): void {
    Artisan::call('chatom:make-extension', ['slug' => 'acme.banner', '--render-only' => true]);
    $output = Artisan::output();

    expect($output)->toContain("'storage' => '".ExtensionTypeDefinition::STORAGE_INLINE."',")
        ->and($output)->not->toContain('BannerExtension::class')
        ->and($output)->not->toContain('BannerHandler::class')
        ->and($output)->toContain("'interactive' => false,");
});

it('switches reference_policy to both when --source is given', function (): void {
    $this->artisan('chatom:make-extension', ['slug' => 'acme.poll', '--source' => 'App\\Models\\Survey'])
        ->expectsOutputToContain("'reference_policy' => '".ExtensionTypeDefinition::POLICY_BOTH."',")
        ->assertExitCode(0);
});

it('weaves --source into the generated payload stub as an @see reference (leading backslash normalized)', function (): void {
    // Phase 6: --source is HONORED in the generated file, not merely printed. The
    // payload stub gained a {{ sourceReference }} token rendered as an @see line;
    // the leading backslash on the FQCN is stripped before it is re-prefixed.
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll', '--source' => '\\App\\Models\\Survey']);

    $payload = File::get(app_path('Chatom/Extensions/Poll/PollData.php'));

    expect($payload)->toContain('@see \\App\\Models\\Survey the host model this extension mirrors (reference policy: both).')
        // Exactly one leading backslash — the input's doubled one was normalized.
        ->and($payload)->not->toContain('@see \\\\App\\Models\\Survey');

    // The generated payload still parses.
    $path = app_path('Chatom/Extensions/Poll/PollData.php');
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $code);
    expect($code)->toBe(0, implode("\n", $output));
});

it('leaves NO @see source reference in the payload stub when --source is omitted', function (): void {
    // A snapshot-only kind's stub stays clean: the sourceReference token collapses
    // to empty so no dangling @see line is emitted.
    Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);

    $payload = File::get(app_path('Chatom/Extensions/Poll/PollData.php'));

    expect($payload)->not->toContain('@see')
        ->and($payload)->not->toContain('the host model this extension mirrors');
});

// 5. Rejections + force ------------------------------------------------------

it('rejects --interactive together with --render-only', function (): void {
    $this->artisan('chatom:make-extension', ['slug' => 'acme.poll', '--interactive' => true, '--render-only' => true])
        ->expectsOutputToContain('mutually exclusive')
        ->assertExitCode(1);

    // Nothing was scaffolded.
    expect(File::isDirectory(app_path('Chatom/Extensions/Poll')))->toBeFalse();
});

it('rejects an invalid slug that is not vendor.kind lowercase-kebab', function (string $slug): void {
    $exit = Artisan::call('chatom:make-extension', ['slug' => $slug]);

    expect($exit)->toBe(1)
        ->and(File::isDirectory(app_path('Chatom/Extensions')))->toBeFalse()
        ->and(generatedExtensionMigration($this->genDir))->toBeNull();
})->with([
    'no dot' => ['acmepoll'],
    'uppercase' => ['Acme.Poll'],
    'trailing dot' => ['acme.'],
    'double dot' => ['acme..poll'],
    'underscore' => ['acme.poll_vote'],
]);

it('refuses to overwrite an existing extension without --force', function (): void {
    expect(Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']))->toBe(0);

    $exit = Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']);

    expect($exit)->toBe(1);
});

it('overwrites an existing extension when --force is passed', function (): void {
    expect(Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']))->toBe(0);

    $exit = Artisan::call('chatom:make-extension', ['slug' => 'acme.poll', '--force' => true]);

    // A forced re-run leaves the payload intact, not half-written.
    expect($exit)->toBe(0)
        ->and(File::get(app_path('Chatom/Extensions/Poll/PollData.php')))
        ->toContain('final readonly class PollData implements MessageNodePayload');
});

it('--force prunes the prior child-table migration: exactly one remains for the table', function (): void {
    // Phase 6: a forced re-run REPLACES the prior timestamped migration for the
    // same table (pruneMigration) rather than accumulating a duplicate that would
    // double-create/drop the table on migrate.
    expect(Artisan::call('chatom:make-extension', ['slug' => 'acme.poll']))->toBe(0);

    expect(generatedExtensionMigrations($this->genDir))->toHaveCount(1);

    $first = generatedExtensionMigration($this->genDir);

    // Advance the clock so a NON-pruning generator would write a second file with
    // a distinct Y_m_d_His timestamp — the prune is what keeps the count at one.
    $this->travel(2)->seconds();

    expect(Artisan::call('chatom:make-extension', ['slug' => 'acme.poll', '--force' => true]))->toBe(0);

    $remaining = generatedExtensionMigrations($this->genDir);

    expect($remaining)->toHaveCount(1)
        // Still the single create_..._table migration for this table.
        ->and(basename($remaining[0]))
        ->toMatch('/^\d{4}_\d{2}_\d{2}_\d{6}_create_chatom_acme_poll_extensions_table\.php$/');

    // The re-run wrote a DIFFERENT timestamped file (the clock advanced), so the
    // count-of-one is the prune deleting the prior one — not two writes colliding
    // on the same Y_m_d_His filename.
    expect(basename($remaining[0]))->not->toBe(basename((string) $first));

    // The old file is gone (a fresh timestamp replaced it), proving a replace not
    // an accumulate.
    expect(File::exists((string) $first))->toBeFalse();
});

// 6. No path traversal -------------------------------------------------------

it('rejects a path-traversal slug and writes no file outside the target dir', function (string $slug): void {
    $exit = Artisan::call('chatom:make-extension', ['slug' => $slug]);

    expect($exit)->toBe(1)
        // The slug never produced an Extensions tree at all.
        ->and(File::isDirectory(app_path('Chatom/Extensions')))->toBeFalse()
        ->and(generatedExtensionMigration($this->genDir))->toBeNull();
})->with([
    'parent-dir' => ['../etc.passwd'],
    'slash in kind' => ['acme.kind/evil'],
    'backslash' => ['acme.kind\\evil'],
    'traversal in kind' => ['acme.../../../x'],
    'absolute-ish' => ['acme./etc/passwd'],
]);
