<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Console;

use Chatom\Configuration\Internal\Settings\MigrationSettings;
use Chatom\Documents\Enums\NodeKind;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Support\Internal\Values;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * Scaffolds a chatom EXTENSION (Part A7): the typed payload DTO and its codec, the per-engine
 * renderer, and — for a stateful kind — the typed child-table migration plus its
 * thin child model and (interactive) action handler. Mirrors MakeSpaceCommand: it
 * STUBS consumer-owned files under app/Chatom/Extensions/<Studly> and PRINTS the
 * NodeDefinition registration snippet + next steps; it NEVER edits your plugin
 * and never auto-registers a renderer.
 *
 * The three shapes the flags select:
 *   - default (no flag)  STATEFUL, non-interactive: child table + child model, no
 *                        handler. State persists in a typed child row keyed by the
 *                        node's instanceId.
 *   - --interactive      STATEFUL + interactive: child table + child model + a
 *                        server-action handler (the poll-vote shape).
 *   - --render-only      INLINE: payload rides entirely in the document node attrs.
 *                        No child table, no model, no handler.
 * --interactive together with --render-only is contradictory and rejected.
 *
 * Enforce-renderer-or-fallback: every registered engine must either ship a renderer
 * for the slug or rely on the printed `fallbackText`. Vue is the only built engine
 * today, so the Vue renderer is emitted; the command PRINTS the React/Flutter
 * requirement (renderer-or-fallbackText) rather than silently white-screening them.
 */
final class MakeExtensionCommand extends Command
{
    protected $signature = 'chatom:make-extension
        {slug : The extension slug (vendor.kind), e.g. acme.poll}
        {--interactive : Stateful + a server-action handler (the poll-vote shape)}
        {--render-only : Inline payload only — no child table, model or handler}
        {--source= : A host Model FQCN for the share-an-app-object reference policy (woven into the payload stub + reference_policy)}
        {--force : Overwrite existing files and prune the prior child-table migration}';

    protected $description = 'Scaffold a chatom extension: payload DTO, renderer, and (stateful) child migration/model/handler';

    /**
     * The framework's own vendor segment. When a slug's vendor equals this the
     * child-table name COLLAPSES the doubled prefix (`chatom.poll` yields
     * `chatom_poll_extensions`, matching the hand-written poll package) instead of
     * the doubled `chatom_chatom_poll_extensions`; a third-party vendor keeps its
     * segment (`acme.foo` -> `chatom_acme_foo_extensions`).
     */
    private const string FRAMEWORK_VENDOR = 'chatom';

    public function __construct(
        private readonly MigrationSettings $migrations,
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        /** @var string $slug */
        $slug = $this->argument('slug');

        if (! $this->isValidSlug(slug: $slug)) {
            $this->components->error("An extension slug must be `vendor.kind` (lowercase, dot-separated); got [{$slug}].");

            return self::FAILURE;
        }

        $interactive = $this->option('interactive');
        $renderOnly = $this->option('render-only');

        if ($interactive && $renderOnly) {
            $this->components->error('--interactive and --render-only are mutually exclusive: an inline render-only kind has no action round-trip.');

            return self::FAILURE;
        }

        $force = $this->option('force');
        $stateful = ! $renderOnly;

        [$vendor, $kind] = explode('.', $slug, 2);
        $studly = Str::studly($kind);
        $namespace = "App\\Chatom\\Extensions\\{$studly}";
        $directory = app_path("Chatom/Extensions/{$studly}");
        $tableName = $this->tableName(vendor: $vendor, kind: $kind);

        $tokens = [
            'slug' => $slug,
            'studly' => $studly,
            'kind' => $kind,
            'kebab' => Str::kebab($studly),
            'table' => $tableName,
            'fallbackText' => "{$studly} ({$slug})",
            'sourceReference' => $this->sourceReference(),
        ];

        $written = $this->writePayload(namespace: $namespace, directory: $directory, studly: $studly, tokens: $tokens, force: $force);

        if ($written === null) {
            return self::FAILURE;
        }

        if ($stateful) {
            $model = $this->writeModel(namespace: $namespace, directory: $directory, studly: $studly, tokens: $tokens, force: $force);

            if ($model === null) {
                return self::FAILURE;
            }

            $migration = $this->writeMigration(namespace: $namespace, studly: $studly, tokens: $tokens, force: $force);

            if ($migration === null) {
                return self::FAILURE;
            }
        }

        if ($interactive) {
            $handler = $this->writeHandler(namespace: $namespace, directory: $directory, studly: $studly, tokens: $tokens, force: $force);

            if ($handler === null) {
                return self::FAILURE;
            }
        }

        $codec = $this->writeCodec(namespace: $namespace, directory: $directory, studly: $studly, tokens: $tokens, force: $force);

        if ($codec === null) {
            return self::FAILURE;
        }

        $this->writeRenderer(directory: $directory, studly: $studly, tokens: $tokens, force: $force);

        $this->printRegistration(
            slug: $slug,
            studly: $studly,
            namespace: $namespace,
            stateful: $stateful,
            interactive: $interactive,
        );

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function writePayload(string $namespace, string $directory, string $studly, array $tokens, bool $force): ?string
    {
        return $this->generateFile(
            stub: 'extension-payload',
            path: "{$directory}/{$studly}Data.php",
            label: "Payload app/Chatom/Extensions/{$studly}/{$studly}Data.php",
            tokens: [...$tokens, 'namespace' => $namespace, 'class' => "{$studly}Data"],
            force: $force,
        );
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function writeCodec(string $namespace, string $directory, string $studly, array $tokens, bool $force): ?string
    {
        return $this->generateFile(
            stub: 'extension-codec',
            path: "{$directory}/{$studly}Codec.php",
            label: "Codec app/Chatom/Extensions/{$studly}/{$studly}Codec.php",
            tokens: [...$tokens, 'namespace' => $namespace, 'class' => "{$studly}Codec", 'payload' => "{$studly}Data"],
            force: $force,
        );
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function writeModel(string $namespace, string $directory, string $studly, array $tokens, bool $force): ?string
    {
        return $this->generateFile(
            stub: 'extension-model',
            path: "{$directory}/{$studly}Extension.php",
            label: "Child model app/Chatom/Extensions/{$studly}/{$studly}Extension.php",
            tokens: [...$tokens, 'namespace' => $namespace, 'class' => "{$studly}Extension"],
            force: $force,
        );
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function writeHandler(string $namespace, string $directory, string $studly, array $tokens, bool $force): ?string
    {
        return $this->generateFile(
            stub: 'extension-handler',
            path: "{$directory}/{$studly}Handler.php",
            label: "Handler app/Chatom/Extensions/{$studly}/{$studly}Handler.php",
            tokens: [...$tokens, 'namespace' => $namespace, 'class' => "{$studly}Handler"],
            force: $force,
        );
    }

    /**
     * The timestamped, git-visible, rollback-able child-table migration — mirroring
     * SchemaMigrationFiles's MigrationCreator discipline (stub -> token swap ->
     * Y_m_d_His filename -> Filesystem::put), with a name-collision check that
     * ignores the timestamp so a re-run without --force is rejected cleanly.
     *
     * @param  array<string, string>  $tokens
     */
    private function writeMigration(string $namespace, string $studly, array $tokens, bool $force): ?string
    {
        $path = $this->migrationPath();
        $name = "create_{$tokens['table']}_table";

        if (! $force && $this->migrationExists(name: $name, path: $path)) {
            $this->components->error("A migration [{$name}] already exists. Pass --force to overwrite.");

            return null;
        }

        if ($force) {
            $this->pruneMigration(name: $name, path: $path);
        }

        $this->files->ensureDirectoryExists($path);

        $file = $path.DIRECTORY_SEPARATOR.Date::now()->format('Y_m_d_His')."_{$name}.php";

        $this->files->put($file, $this->render(stub: 'extension-migration', tokens: [
            ...$tokens,
            'modelFqcn' => "{$namespace}\\{$studly}Extension",
            'modelClass' => "{$studly}Extension",
        ]));

        $this->components->task('Migration '.basename($file));

        return $file;
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function writeRenderer(string $directory, string $studly, array $tokens, bool $force): void
    {
        $this->generateFile(
            stub: 'extension-renderer-vue',
            path: "{$directory}/{$studly}.vue",
            label: "Vue renderer app/Chatom/Extensions/{$studly}/{$studly}.vue",
            tokens: $tokens,
            force: $force,
            failOnExisting: false,
        );
    }

    /**
     * Render a stub with the token map and write it, mirroring MakeSpaceCommand's
     * per-file write: refuse to clobber an existing file unless --force, return the
     * path on success and null when blocked.
     *
     * @param  array<string, string>  $tokens
     */
    private function generateFile(
        string $stub,
        string $path,
        string $label,
        array $tokens,
        bool $force,
        bool $failOnExisting = true,
    ): ?string {
        $this->files->ensureDirectoryExists(dirname($path));

        if (! $force && $this->files->exists($path)) {
            if ($failOnExisting) {
                $this->components->error("[{$path}] already exists. Pass --force to overwrite.");

                return null;
            }

            $this->components->warn("Skipped [{$path}] (already exists; pass --force to overwrite).");

            return $path;
        }

        $this->files->put($path, $this->render(stub: $stub, tokens: $tokens));

        $this->components->task($label);

        return $path;
    }

    /**
     * Substitute every `{{ token }}` placeholder, plus the Vue-escape tokens
     * `{{ '{{' }}` / `{{ '}}' }}` that let the renderer stub carry literal `{{ }}`
     * interpolation through this generator without being eaten.
     *
     * @param  array<string, string>  $tokens
     */
    private function render(string $stub, array $tokens): string
    {
        $search = ["{{ '{{' }}", "{{ '}}' }}"];
        $replace = ['{{', '}}'];

        foreach ($tokens as $key => $value) {
            $search[] = '{{ '.$key.' }}';
            $replace[] = $value;
        }

        return str_replace($search, $replace, $this->files->get($this->stubPath($stub)));
    }

    /**
     * Print — never write — the NodeDefinition registration implied by the flags (slug, codec, storage, reference
     * policy, handler?, state model?, kind), then the next steps (run the migration, register the renderer, supply
     * real rules()). Mirrors MakeSpaceCommand::printNextSteps.
     */
    private function printRegistration(
        string $slug,
        string $studly,
        string $namespace,
        bool $stateful,
        bool $interactive,
    ): void {
        $referencePolicy = $this->source() !== null ? ReferencePolicy::Both : ReferencePolicy::Snapshot;

        $this->newLine();
        $this->components->info("Extension [{$slug}] scaffolded.");

        $this->line('Register it in your <info>Plugin::register()</info>:');
        $this->line("    \$plugin->node(NodeDefinition::make('{$slug}')");
        $this->line('        ->version(1)');
        $this->line("        ->codec(\\{$namespace}\\{$studly}Codec::class)");

        if ($stateful) {
            $this->line('        ->storage(NodeStorage::'.NodeStorage::ChildState->name.", \\{$namespace}\\{$studly}Extension::class, YourSchemaComponent::class)");
        } else {
            $this->line('        ->storage(NodeStorage::'.NodeStorage::Inline->name.')');
        }
        $this->line('        ->reference(ReferencePolicy::'.$referencePolicy->name.')');

        if ($interactive) {
            $this->line("        ->interactive(\\{$namespace}\\{$studly}Handler::class)");
        }

        $this->line('        ->kind(NodeKind::'.NodeKind::Block->name.'));');

        $this->newLine();
        $this->line('Next steps:');
        $step = 1;

        if ($stateful) {
            $this->line("  {$step}. Run the child-table migration: <info>php artisan migrate</info>");
            $this->line('     storage() names the SchemaComponent of this plugin that owns the child table (<info>$plugin->schema()</info>).');
            $step++;
        }

        $this->line("  {$step}. Replace the example payload fields and tighten <info>{$studly}Data::rules()</info>.");
        $step++;

        if ($interactive) {
            $this->line("  {$step}. Authorize \$actor inside <info>{$studly}Handler::handle()</info> before mutating.");
            $step++;
        }

        $this->line("  {$step}. Register the renderer: <info>provideExtensions({ '{$slug}': {$studly}Renderer })</info>.");
        $step++;

        $this->line("  {$step}. Renderer-or-fallback per engine: Vue is emitted; for React/Flutter ship a");
        $this->line("     renderer for [{$slug}] OR rely on the node's required fallbackText. Never white-screen.");
    }

    /**
     * The child-table name for a `vendor.kind` slug. The framework prefix is always
     * `chatom_`; when the vendor segment IS the framework vendor it is collapsed so
     * `chatom.poll` yields `chatom_poll_extensions` (parity with the hand-written
     * poll package) rather than the doubled `chatom_chatom_poll_extensions`. A
     * third-party vendor keeps its segment: `acme.foo` -> `chatom_acme_foo_extensions`.
     */
    private function tableName(string $vendor, string $kind): string
    {
        $body = $vendor === self::FRAMEWORK_VENDOR
            ? $kind
            : "{$vendor}_{$kind}";

        return Str::snake(str_replace('-', '_', self::FRAMEWORK_VENDOR."_{$body}_extensions"));
    }

    /**
     * The normalized `--source` host-model FQCN (leading backslash stripped), or
     * null when the flag was not passed. The single source of truth both the
     * printed reference_policy and the generated stub's source reference read from.
     */
    private function source(): ?string
    {
        /** @var string|null $source */
        $source = $this->option('source');

        return $source !== null && $source !== ''
            ? ltrim($source, '\\')
            : null;
    }

    /**
     * The `--source` reference woven into the payload stub so the flag is HONORED in
     * the generated file (parity with MakeSpaceCommand threading `--host` into the
     * provider), not merely printed: a `@see` line documenting the host model this
     * kind mirrors under a `reference`/`both` policy. Empty (no doc line) when the
     * flag is absent, so a snapshot-only kind's stub stays clean.
     */
    private function sourceReference(): string
    {
        $source = $this->source();

        if ($source === null) {
            return '';
        }

        return PHP_EOL." * @see \\{$source} the host model this extension mirrors (reference policy: both).";
    }

    private function isValidSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1;
    }

    private function migrationExists(string $name, string $path): bool
    {
        foreach ($this->files->glob($path.DIRECTORY_SEPARATOR.'*.php') as $file) {
            $existing = Values::string($file);

            if (str_ends_with(basename($existing, '.php'), "_{$name}")) {
                return true;
            }
        }

        return false;
    }

    /**
     * On --force, DELETE any prior timestamped migration for this child table before
     * writing the fresh one — parity with MakeSpaceCommand's --force overwriting a
     * file in place: a re-run replaces rather than accumulating a second migration
     * for the same table (which would double-create/drop on migrate).
     */
    private function pruneMigration(string $name, string $path): void
    {
        foreach ($this->files->glob($path.DIRECTORY_SEPARATOR.'*.php') as $file) {
            $existing = Values::string($file);

            if (str_ends_with(basename($existing, '.php'), "_{$name}")) {
                $this->files->delete($existing);
            }
        }
    }

    private function migrationPath(): string
    {
        return $this->migrations->path ?? database_path('migrations');
    }

    private function stubPath(string $name): string
    {
        return __DIR__."/../../../../stubs/extension/{$name}.stub";
    }
}
