<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Console;

use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Reactions\Models\Reaction;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Scaffolds a chat panel (D2/D3/D13): a consumer-owned ChatPanelProvider class
 * plus the CONCRETE per-panel models its tables need. The provider goes to
 * app/Chatom/Panels and the models to app/Chatom/Models, both from stubs, so the
 * consumer immediately has thin classes to edit (feature flags, casts, hooks) —
 * never a runtime $table footgun.
 *
 * It does NOT touch the published config or generate migrations: registering the
 * provider FQCN in config('chatom.panels') and running chatom:panel:migrations
 * are deliberate next steps printed at the end.
 */
final class MakePanelCommand extends Command
{
    protected $signature = 'chatom:make-panel
        {name : The panel id (snake/kebab), e.g. crm_tasks}
        {--host= : The host model FQCN this chat embeds into}
        {--prefix= : Table name prefix (defaults to <name>_chat)}
        {--no-participants : Generate a participant-less panel (no members model)}
        {--id= : Primary key strategy for this panel (uuid7|ulid|bigint)}
        {--force : Overwrite files that already exist}';

    protected $description = 'Scaffold a chatom panel provider plus its per-panel models';

    /**
     * Entity key => [model suffix, base model class]. The participant-less flag
     * drops the members entity. channels/messages/mentions are always generated;
     * reactions/pins follow the panel feature defaults (on).
     *
     * @var array<string, array{0: string, 1: class-string}>
     */
    private const array ENTITIES = [
        'channels' => ['Channel', Channel::class],
        'members' => ['Member', ChannelMember::class],
        'messages' => ['Message', Message::class],
        'reactions' => ['Reaction', Reaction::class],
        'pins' => ['Pin', Pin::class],
        'mentions' => ['Mention', Mention::class],
    ];

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        /** @var string $rawName */
        $rawName = $this->argument('name');
        $id = Str::snake(Str::lower($rawName));
        $studly = Str::studly($id);

        $prefix = $this->resolvePrefix(id: $id);
        $withParticipants = ! (bool) $this->option('no-participants');
        $force = (bool) $this->option('force');

        $entities = $this->entitiesFor(withParticipants: $withParticipants);

        $models = $this->writeModels(
            studly: $studly,
            id: $id,
            entities: $entities,
            force: $force,
        );

        if ($models === null) {
            return self::FAILURE;
        }

        $provider = $this->writeProvider(
            studly: $studly,
            id: $id,
            prefix: $prefix,
            withParticipants: $withParticipants,
            modelMap: $models,
            force: $force,
        );

        if ($provider === null) {
            return self::FAILURE;
        }

        $this->printNextSteps(studly: $studly, id: $id);

        return self::SUCCESS;
    }

    private function resolvePrefix(string $id): string
    {
        /** @var string|null $prefix */
        $prefix = $this->option('prefix');

        return $prefix !== null && $prefix !== ''
            ? Str::snake($prefix)
            : "{$id}_chat";
    }

    /** @return array<string,array{0:string,1:class-string}> */
    private function entities(): array
    {
        // Contributed child models precede the pin and mention models in the scaffold.
        return array_slice(self::ENTITIES, 0, 4, true)
            + LegacyRegistration::panelEntities(app())
            + array_slice(self::ENTITIES, 4, null, true);
    }

    /** @return list<string> */
    private function entitiesFor(bool $withParticipants): array
    {
        $keys = array_keys($this->entities());

        if ($withParticipants) {
            return $keys;
        }

        return array_values(array_filter($keys, static fn (string $key): bool => $key !== 'members'));
    }

    /**
     * Scaffold every per-panel model and return the entity => model FQCN map for
     * the provider, or null when a file exists and --force was not passed.
     *
     * @param  array<int, string>  $entities
     * @return array<string, class-string>|null
     */
    private function writeModels(string $studly, string $id, array $entities, bool $force): ?array
    {
        $namespace = 'App\\Chatom\\Models';
        $directory = app_path('Chatom/Models');
        $this->files->ensureDirectoryExists($directory);

        $stub = $this->files->get($this->stubPath('panel-model'));

        /** @var array<string, class-string> $map */
        $map = [];

        foreach ($entities as $entity) {
            [$suffix, $baseModel] = $this->entities()[$entity];
            $class = "{$studly}{$suffix}";
            $path = "{$directory}/{$class}.php";

            if (! $force && $this->files->exists($path)) {
                $this->components->error("Model [{$namespace}\\{$class}] already exists. Pass --force to overwrite.");

                return null;
            }

            $this->files->put($path, $this->renderModel(
                stub: $stub,
                namespace: $namespace,
                class: $class,
                baseModel: $baseModel,
                panel: $id,
                entity: $entity,
            ));

            $this->components->task("Model app/Chatom/Models/{$class}.php");

            $map[$entity] = "{$namespace}\\{$class}";
        }

        return $map;
    }

    /**
     * @param  array<string, class-string>  $modelMap
     */
    private function writeProvider(
        string $studly,
        string $id,
        string $prefix,
        bool $withParticipants,
        array $modelMap,
        bool $force,
    ): ?string {
        $namespace = 'App\\Chatom\\Panels';
        $class = "{$studly}ChatPanel";
        $directory = app_path('Chatom/Panels');
        $this->files->ensureDirectoryExists($directory);

        $path = "{$directory}/{$class}.php";

        if (! $force && $this->files->exists($path)) {
            $this->components->error("Panel provider [{$namespace}\\{$class}] already exists. Pass --force to overwrite.");

            return null;
        }

        $this->files->put($path, $this->renderProvider(
            namespace: $namespace,
            class: $class,
            id: $id,
            prefix: $prefix,
            withParticipants: $withParticipants,
            modelMap: $modelMap,
        ));

        $this->components->task("Panel provider app/Chatom/Panels/{$class}.php");

        return $path;
    }

    private function renderModel(
        string $stub,
        string $namespace,
        string $class,
        string $baseModel,
        string $panel,
        string $entity,
    ): string {
        return str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ baseModel }}', '{{ baseClass }}', '{{ panel }}', '{{ entity }}'],
            [$namespace, $class, ltrim($baseModel, '\\'), class_basename($baseModel), $panel, $entity],
            $stub,
        );
    }

    /**
     * @param  array<string, class-string>  $modelMap
     */
    private function renderProvider(
        string $namespace,
        string $class,
        string $id,
        string $prefix,
        bool $withParticipants,
        array $modelMap,
    ): string {
        $stub = $this->files->get($this->stubPath('chat-panel-provider'));

        $idStrategy = $this->resolveIdStrategy();
        $host = $this->option('host') !== null && $this->option('host') !== ''
            ? PHP_EOL.'            ->host(\\'.ltrim((string) $this->option('host'), '\\').'::class)'
            : '';
        $participants = $withParticipants ? '' : PHP_EOL.'            ->withoutParticipants()';

        return str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ id }}', '{{ prefix }}', '{{ id_strategy }}', '{{ host }}', '{{ models }}', '{{ participants }}'],
            [$namespace, $class, $id, $prefix, $idStrategy, $host, $this->renderModelMap(map: $modelMap), $participants],
            $stub,
        );
    }

    /**
     * @param  array<string, class-string>  $map
     */
    private function renderModelMap(array $map): string
    {
        $lines = [];

        foreach ($map as $entity => $class) {
            $lines[] = "                '{$entity}' => \\{$class}::class,";
        }

        return implode(PHP_EOL, $lines);
    }

    private function resolveIdStrategy(): string
    {
        /** @var string|null $id */
        $id = $this->option('id');

        return $id !== null && $id !== ''
            ? $id
            : (string) config('chatom.ids.default', 'uuid7');
    }

    private function printNextSteps(string $studly, string $id): void
    {
        $providerFqcn = "App\\Chatom\\Panels\\{$studly}ChatPanel";

        $this->newLine();
        $this->components->info("Panel [{$id}] scaffolded.");
        $this->line('Next steps:');
        $this->line("  1. Register the provider in <info>config/chatom.php</info> under 'panels':");
        $this->line("         \\{$providerFqcn}::class,");
        $this->line('  2. Edit the provider: feature flags, fill/present hooks, pipes.');
        $this->line("  3. Generate the tables: <info>php artisan chatom:panel:migrations {$id}</info>");
        $this->line('  4. Add your custom domain columns in your own follow-up migration.');
    }

    private function stubPath(string $name): string
    {
        return __DIR__."/../../../../stubs/panel/{$name}.stub";
    }
}
