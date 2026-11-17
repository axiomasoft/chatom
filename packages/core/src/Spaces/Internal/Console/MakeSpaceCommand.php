<?php

declare(strict_types=1);

namespace Chatom\Spaces\Internal\Console;

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use ReflectionClass;

/**
 * Scaffolds a chat space: a consumer-owned ChatSpaceProvider class
 * plus the CONCRETE per-space models its tables need. The provider goes to
 * app/Chatom/Spaces and the models to app/Chatom/Models, both from stubs, so the
 * consumer immediately has thin classes to edit (feature flags, casts, hooks) —
 * never a runtime $table footgun.
 *
 * It does NOT touch the published config or generate migrations: registering the
 * provider FQCN in config('chatom.spaces') and running chatom:schema:sync --space=
 * are deliberate next steps printed at the end.
 */
#[Internal]
final class MakeSpaceCommand extends Command
{
    protected $signature = 'chatom:make-space
        {name : The space id (snake/kebab), e.g. crm_tasks}
        {--host= : The host model FQCN this chat embeds into}
        {--prefix= : Table name prefix (defaults to <name>_chat)}
        {--no-members : Generate a member-less space (no members model)}
        {--id= : Primary key strategy for this space (uuid7|ulid|bigint)}
        {--entities-only : Generate only the missing per-space models of an existing space (no provider)}
        {--force : Overwrite files that already exist}';

    protected $description = 'Scaffold a chatom space provider plus its per-space models';

    /**
     * Model key (as in chatom.models and Space::models()) => [class suffix, base model class, table key].
     * The member-less flag drops the member entity; contributed entities sit between reactions and pins.
     *
     * @var array<string, array{0: string, 1: class-string, 2: string}>
     */
    private const array ENTITIES = [
        'channel' => ['Channel', Channel::class, 'channels'],
        'member' => ['Member', ChannelMember::class, 'members'],
        'message' => ['Message', Message::class, 'messages'],
        'reaction' => ['Reaction', Reaction::class, 'reactions'],
        'pin' => ['Pin', Pin::class, 'pins'],
        'mention' => ['Mention', Mention::class, 'mentions'],
    ];

    public function __construct(
        private readonly IdStrategySettings $ids,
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
        $withMembers = ! $this->option('no-members');
        $force = $this->option('force');
        $entitiesOnly = $this->option('entities-only');

        $entities = $this->entitiesFor(withMembers: $withMembers);

        if ($entitiesOnly) {
            $space = $this->existingSpace(id: $id);

            if (! $space instanceof Space) {
                $this->components->error("Space [{$id}] is not registered; --entities-only scaffolds models of an existing space. Run without it to scaffold a new one.");

                return self::FAILURE;
            }

            $entities = array_values(array_filter($entities, fn (string $entity): bool => ! $this->isSpaceBound(space: $space, entity: $entity)));

            if ($entities === []) {
                $this->components->info("Space [{$id}] already binds a model of its own for every entity.");

                return self::SUCCESS;
            }
        }

        $models = $this->writeModels(
            studly: $studly,
            id: $id,
            entities: $entities,
            force: $force,
            skipExisting: $entitiesOnly,
        );

        if ($models === null) {
            return self::FAILURE;
        }

        if ($entitiesOnly) {
            $this->printEntityNextSteps(id: $id, models: $models);

            return self::SUCCESS;
        }

        $provider = $this->writeProvider(
            studly: $studly,
            id: $id,
            prefix: $prefix,
            withMembers: $withMembers,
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

    private function existingSpace(string $id): ?Space
    {
        $spaces = resolve(SpaceDefinitions::class);

        return $spaces->has(SpaceId::from($id)) ? $spaces->get(SpaceId::from($id)) : null;
    }

    /**
     * Whether the space already binds a per-space model for the entity (a class with HasChatomSpace). A global default
     * model, which the compiled space falls back to, writes to the default tables and is not a binding.
     */
    private function isSpaceBound(Space $space, string $entity): bool
    {
        if ($entity === 'member' && ! $space->featureEnabled('members')) {
            return true;
        }

        try {
            $class = $space->model($entity);
        } catch (FrozenDefinitionException) {
            return false;
        }

        return in_array(HasChatomSpace::class, class_uses_recursive($class), true);
    }

    /** @return array<string, array{0: string, 1: class-string, 2: string}> */
    private function entities(): array
    {
        // A contributed entity is keyed by its model key; its table key is the base model's declared chatomEntity.
        $contributed = [];
        foreach (resolve(PluginContributions::class)->spaceEntities() as $key => [$suffix, $model]) {
            $table = new ReflectionClass($model)->getDefaultProperties()['chatomEntity'] ?? null;
            $contributed[$key] = [$suffix, $model, is_string($table) && $table !== '' ? $table : $key];
        }

        return array_slice(self::ENTITIES, 0, 4, true) + $contributed + array_slice(self::ENTITIES, 4, null, true);
    }

    /** @return list<string> */
    private function entitiesFor(bool $withMembers): array
    {
        $keys = array_keys($this->entities());

        if ($withMembers) {
            return $keys;
        }

        return array_values(array_filter($keys, static fn (string $key): bool => $key !== 'member'));
    }

    /**
     * Scaffold every per-space model and return the model key => model FQCN map for
     * the provider, or null when a file exists and --force was not passed. With
     * $skipExisting (--entities-only) a file that already exists is kept as it is and
     * still listed in the map: only the missing models are generated.
     *
     * @param  array<int, string>  $entities
     * @return array<string, string>|null
     */
    private function writeModels(string $studly, string $id, array $entities, bool $force, bool $skipExisting = false): ?array
    {
        $namespace = 'App\\Chatom\\Models';
        $directory = app_path('Chatom/Models');
        $this->files->ensureDirectoryExists($directory);

        $stub = $this->files->get($this->stubPath('space-model'));

        /** @var array<string, string> $map */
        $map = [];

        foreach ($entities as $entity) {
            [$suffix, $baseModel, $table] = $this->entities()[$entity];
            $class = "{$studly}{$suffix}";
            $path = "{$directory}/{$class}.php";

            if ($skipExisting && ! $force && $this->files->exists($path)) {
                $this->components->twoColumnDetail("Model app/Chatom/Models/{$class}.php", '<fg=yellow>exists, kept</>');
                $map[$entity] = "{$namespace}\\{$class}";

                continue;
            }

            if (! $force && $this->files->exists($path)) {
                $this->components->error("Model [{$namespace}\\{$class}] already exists. Pass --force to overwrite.");

                return null;
            }

            $this->files->put($path, $this->renderModel(
                stub: $stub,
                namespace: $namespace,
                class: $class,
                baseModel: $baseModel,
                space: $id,
                entity: $table,
            ));

            $this->components->task("Model app/Chatom/Models/{$class}.php");

            $map[$entity] = "{$namespace}\\{$class}";
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $modelMap
     */
    private function writeProvider(
        string $studly,
        string $id,
        string $prefix,
        bool $withMembers,
        array $modelMap,
        bool $force,
    ): ?string {
        $namespace = 'App\\Chatom\\Spaces';
        $class = "{$studly}ChatSpace";
        $directory = app_path('Chatom/Spaces');
        $this->files->ensureDirectoryExists($directory);

        $path = "{$directory}/{$class}.php";

        if (! $force && $this->files->exists($path)) {
            $this->components->error("Space provider [{$namespace}\\{$class}] already exists. Pass --force to overwrite.");

            return null;
        }

        $this->files->put($path, $this->renderProvider(
            namespace: $namespace,
            class: $class,
            id: $id,
            prefix: $prefix,
            withMembers: $withMembers,
            modelMap: $modelMap,
        ));

        $this->components->task("Space provider app/Chatom/Spaces/{$class}.php");

        return $path;
    }

    private function renderModel(
        string $stub,
        string $namespace,
        string $class,
        string $baseModel,
        string $space,
        string $entity,
    ): string {
        return str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ baseModel }}', '{{ baseClass }}', '{{ space }}', '{{ entity }}'],
            [$namespace, $class, ltrim($baseModel, '\\'), class_basename($baseModel), $space, $entity],
            $stub,
        );
    }

    /**
     * @param  array<string, string>  $modelMap
     */
    private function renderProvider(
        string $namespace,
        string $class,
        string $id,
        string $prefix,
        bool $withMembers,
        array $modelMap,
    ): string {
        $stub = $this->files->get($this->stubPath('chat-space-provider'));

        $idStrategy = $this->resolveIdStrategy();
        $host = $this->option('host') !== null && $this->option('host') !== ''
            ? PHP_EOL.'            ->host(\\'.ltrim($this->option('host'), '\\').'::class)'
            : '';
        $members = $withMembers ? '' : PHP_EOL.'            ->withoutMembers()';

        return str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ id }}', '{{ prefix }}', '{{ id_strategy }}', '{{ host }}', '{{ models }}', '{{ members }}'],
            [$namespace, $class, $id, $prefix, $idStrategy, $host, $this->renderModelMap(map: $modelMap), $members],
            $stub,
        );
    }

    /**
     * @param  array<string, string>  $map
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
            : $this->ids->default->value;
    }

    private function printNextSteps(string $studly, string $id): void
    {
        $providerFqcn = "App\\Chatom\\Spaces\\{$studly}ChatSpace";

        $this->newLine();
        $this->components->info("Space [{$id}] scaffolded.");
        $this->line('Next steps:');
        $this->line("  1. Register the provider in <info>config/chatom.php</info> under 'spaces':");
        $this->line("         \\{$providerFqcn}::class,");
        $this->line('  2. Edit the provider: feature flags, fill/present hooks, pipes.');
        $this->line("  3. Generate the tables: <info>php artisan chatom:schema:sync --space={$id}</info>");
        $this->line('  4. Add your custom domain columns in your own follow-up migration.');
    }

    /**
     * @param  array<string, string>  $models
     */
    private function printEntityNextSteps(string $id, array $models): void
    {
        $this->newLine();
        $this->components->info("Entity models for space [{$id}] scaffolded.");
        $this->line('Next steps:');
        $this->line('  1. Bind the models you need in the space provider (or in the models config your space owner declares):');

        foreach ($models as $entity => $class) {
            $this->line("         '{$entity}' => \\{$class}::class,");
        }

        $this->line('  2. Turn the matching features on in the config your space owner declares — tables are not touched here.');
    }

    private function stubPath(string $name): string
    {
        return __DIR__."/../../../../stubs/space/{$name}.stub";
    }
}
