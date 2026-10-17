<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use BackedEnum;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attachments\Enums\AttachmentsErrorCode;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Capabilities\Enums\Capability;
use Chatom\ChatManager;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Forum\Enums\ForumErrorCode;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Taxonomy\Internal\Enums\ForumTagType;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Realtime\Internal\DefaultChannelNamer;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Console\MakeSpaceCommand;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Data\VoiceMessageData;
use Chatom\VoiceMessage\Enums\VoiceMessageErrorCode;
use Chatom\Webhooks\Enums\WebhookEvent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use RuntimeException;

/**
 * Reads the identities a release freezes from the booted test application and the package resources, never from the plan directory.
 *
 * Every section is `vocabulary => identity => value`. A set-like vocabulary maps each identity to `true`; a valued one
 * maps it to the canonical shape that must not change (command arguments/options, route method+uri, enum values).
 * Plugin ids, schema component ids, node slugs, config roots and npm subpaths are separate vocabularies.
 */
final class IdentityExtractor
{
    /** Options every Symfony command inherits from the application definition; not part of a command identity. */
    private const array APPLICATION_OPTIONS = ['help', 'quiet', 'verbose', 'version', 'ansi', 'no-interaction', 'env', 'silent'];

    public function __construct(private readonly Application $app, private readonly string $root) {}

    /** @return array<string, array<string, array<string, mixed>>> section => vocabulary => identity => value */
    public function extract(): array
    {
        $this->app->make(Kernel::class)->bootstrap();

        return [
            'commands' => ['commands' => $this->commands()],
            'config' => ['keys' => $this->configKeys(), 'nested_keys' => $this->nestedConfigKeys(), 'env' => $this->env()],
            'resources' => $this->resources(),
            'routes' => ['routes' => $this->routes()],
            'events' => $this->events(),
            'errors' => $this->errors(),
            'persisted' => ['values' => $this->persisted(), 'node_data' => $this->nodeData()],
            'npm' => ['exports' => $this->npm()],
            'morph-sources' => $this->morphSources(),
        ];
    }

    /** @return array<string, array{arguments: list<string>, options: list<string>}> */
    private function commands(): array
    {
        $out = [];

        foreach ($this->app->make(Kernel::class)->all() as $name => $command) {
            if (! str_starts_with($name, 'chatom:')) {
                continue;
            }
            $definition = $command->getNativeDefinition();
            $options = array_values(array_diff(array_keys($definition->getOptions()), self::APPLICATION_OPTIONS));
            sort($options);
            $out[$name] = [
                'arguments' => array_keys($definition->getArguments()),
                'options' => array_map(static fn (string $option): string => '--'.$option, $options),
            ];
        }

        return $out;
    }

    /** @return array<string, true> `root.key` for each top-level key of a package's published config file */
    private function configKeys(): array
    {
        $out = [];

        foreach ($this->configFiles() as $file) {
            $values = require $file;

            if (! is_array($values)) {
                throw new RuntimeException('Config file does not return an array: '.$file);
            }

            foreach (array_keys($values) as $key) {
                $out[basename($file, '.php').'.'.$key] = true;
            }
        }

        return $out;
    }

    /**
     * Keys under the config branches the identities name one level deeper (`chatom.plugins.disabled`,
     * `chatom.migrations.path`); every other nested key is owned by the package's config-schema.json.
     *
     * @return array<string, true>
     */
    private function nestedConfigKeys(): array
    {
        $out = [];
        $values = require $this->root.'/packages/core/config/chatom.php';

        foreach (['plugins', 'migrations'] as $branch) {
            foreach (array_keys($values[$branch] ?? []) as $key) {
                $out['chatom.'.$branch.'.'.$key] = true;
            }
        }

        return $out;
    }

    /** @return array<string, true> */
    private function env(): array
    {
        $out = [];

        foreach ($this->configFiles() as $file) {
            preg_match_all("/\benv\(\s*'(CHATOM_[A-Z0-9_]+)'/", (string) file_get_contents($file), $matches);

            foreach ($matches[1] as $name) {
                $out[$name] = true;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function resources(): array
    {
        $definitions = $this->app->make(RuntimeDefinitions::class);
        $graph = $definitions->plugins;
        $schema = $definitions->compiledSchema;

        $tags = [];
        foreach (ServiceProvider::publishableGroups() as $tag) {
            if (str_starts_with($tag, 'chatom-')) {
                $tags[$tag] = true;
            }
        }

        /** @var Router $router */
        $router = $this->app->make('router');
        $aliases = [];
        foreach (array_keys($router->getMiddleware()) as $alias) {
            if (str_starts_with($alias, 'chatom.')) {
                $aliases[$alias] = true;
            }
        }

        $capabilities = array_fill_keys(array_map(static fn (Capability $c): string => $c->value, Capability::cases()), true);
        foreach ($graph->capabilityIds() as $id) {
            $capabilities[$id] = true;
        }

        $entities = [];
        foreach ((new ReflectionClass(MakeSpaceCommand::class))->getConstant('ENTITIES') as $key => [$suffix]) {
            $entities[$key] = $suffix;
        }
        foreach ($graph->spaceEntities as $key => [$suffix]) {
            $entities[$key] = $suffix;
        }

        $drivers = [];
        foreach ([(new ReflectionClass(ChatManager::class))->getConstant('BUILTINS'), $graph->drivers] as $registry) {
            foreach ($registry as $type => $names) {
                foreach (array_keys($names) as $name) {
                    $drivers[$type.':'.$name] = true;
                }
            }
        }
        $planned = [];
        foreach ($schema->plan('default') as $step) {
            $planned[$step->migration] = $step;
        }
        $migrations = [];
        foreach (array_merge(...array_values(array_map(static fn (string $directory): array => glob($directory.'/migrations/*.php') ?: [], OwnersCatalogue::fromRoot($this->root)->directories('database')))) as $file) {
            $basename = basename($file, '.php');
            $step = $planned[$basename] ?? null;
            $migrations[$basename] = $step instanceof PlannedStep ? $step->component.'/'.$step->step : null;
        }

        $components = [];
        foreach ($schema->components as $id => $component) {
            $components[$id] = ['steps' => array_keys($component['steps']), 'retired' => array_keys($component['retired'] ?? [])];
        }

        return [
            'publish_tags' => $tags,
            'middleware_aliases' => $aliases,
            'plugin_ids' => array_fill_keys([...$graph->order, ...$graph->disabled], true),
            'capability_ids' => $capabilities,
            'node_slugs' => array_fill_keys(array_keys($graph->nodes), true),
            'space_entities' => $entities,
            'drivers' => $drivers,
            'migrations' => $migrations,
            'schema_components' => $components,
        ];
    }

    /** @return array<string, string> route name => `METHOD uri`, the uri relative to chatom.route.prefix */
    private function routes(): array
    {
        $prefix = trim($this->app->make(RouteSettings::class)->prefix, '/');
        /** @var Router $router */
        $router = $this->app->make('router');
        $out = [];

        foreach ($router->getRoutes() as $route) {
            $name = $route->getName();

            if (! is_string($name) || ! str_starts_with($name, 'chatom.')) {
                continue;
            }
            // Laravel adds HEAD to every GET route; HEAD next to any other method is a declared method.
            $methods = $route->methods();

            if (in_array('GET', $methods, true)) {
                $methods = array_values(array_diff($methods, ['HEAD']));
            }
            $out[$name] = implode('|', $methods).' '.ltrim(substr($route->uri(), strlen($prefix)), '/');
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function events(): array
    {
        $families = [];
        foreach ($this->app->make(EventFamilyRegistry::class)->all() as $family) {
            $families[$family->wireKey] = ['type' => $family->type(), 'dataschema' => $family->dataschema()];
        }

        // The prefixes live in the namer (P2.14): a one-character segment shows what the name starts with.
        $namer = new DefaultChannelNamer;
        $prefixes = [
            'channel:'.substr($namer->channel(SpaceId::from('default'), 'x'), 0, -1) => true,
            'user:'.substr($namer->user(ActorRef::of('t', 'x')), 0, -3) => true,
        ];

        return [
            'wire_keys' => $families,
            'envelope_keys' => array_fill_keys(EventEnvelope::ENVELOPE_KEYS, true),
            'broadcast_prefixes' => $prefixes,
            'webhook_events' => self::values(WebhookEvent::class),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function errors(): array
    {
        $contract = json_decode((string) file_get_contents($this->root.'/packages/core/resources/contracts/json-schema/error-code.json'), true, flags: JSON_THROW_ON_ERROR);
        $modules = [];
        foreach ([AttachmentsErrorCode::class => 'attachments', ForumErrorCode::class => 'forum', VoiceMessageErrorCode::class => 'voice-message'] as $enum => $owner) {
            foreach ($enum::cases() as $case) {
                $modules[$case->value] = $owner;
            }
        }

        return [
            'core_codes' => self::values(ErrorCode::class),
            'core_contract_codes' => array_fill_keys($contract['enum'] ?? [], true),
            'module_codes' => $modules,
        ];
    }

    /** @return array<string, list<string>> storage location => stored values */
    private function persisted(): array
    {
        $storage = array_keys($this->app->make(RuntimeDefinitions::class)->plugins->drivers['storage'] ?? []);
        sort($storage);

        return [
            'attachments.type' => self::list(MediaKind::class),
            'attachments.state' => self::list(MediaState::class),
            'attachments.storage_driver' => $storage,
            'members.channel_role' => self::list(MemberRole::class),
            'messages.type' => self::list(MessageType::class),
            'messages.status' => self::list(MessageStatus::class),
            'position_source' => self::list(PositionSource::class),
            'forum.tags.type' => self::list(ForumTagType::class),
            'forum.subscriptions.level' => self::list(ForumSubscriptionLevel::class),
            'forum.subscriptions.target_type' => self::list(ForumSubscriptionTarget::class),
        ];
    }

    /** @return array<string, list<string>> node slug => keys of the persisted node data (F31: the voice-message node keeps the file index) */
    private function nodeData(): array
    {
        $keys = array_keys((new VoiceMessageData(attachmentIndex: 0))->toArray());
        sort($keys);

        return ['chatom.voice-message' => $keys];
    }

    /** @return array<string, true> `package subpath` */
    private function npm(): array
    {
        $out = [];

        $manifests = array_filter(array_unique(array_merge(...array_map(static fn (array $unit): array => array_map(static fn (string $dir): string => $dir.'/package.json', array_keys($unit['dirs'])), array_values(OwnersCatalogue::fromRoot($this->root)->units())))), is_file(...));

        foreach ($manifests as $file) {
            $json = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

            foreach (array_keys($json['exports'] ?? []) as $subpath) {
                $out[$json['name'].' '.$subpath] = true;
            }
        }

        return $out;
    }

    /**
     * Where a type+id pointer is stored and who writes it. Any Eloquent morph API in package code would persist a class
     * name by default, so its absence is part of the inventory; a node whose reference policy is not Snapshot persists
     * the `source.type` its client sends.
     *
     * @return array<string, array<string, mixed>>
     */
    private function morphSources(): array
    {
        $definitions = $this->app->make(RuntimeDefinitions::class);
        $columns = [];
        foreach ($definitions->compiledSchema->components as $id => $component) {
            foreach ($component['steps'] as $step => $class) {
                $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

                foreach (['source_type', 'source_id'] as $column) {
                    if (preg_match("/'{$column}'/", $source) === 1) {
                        $columns[$id.'/'.$step][] = $column;
                    }
                }
            }
        }

        $writers = [];
        $morphApi = [];
        foreach ($this->packageSources() as $file) {
            $relative = substr($file, strlen($this->root) + 1);
            $source = (string) file_get_contents($file);

            if (! str_contains($relative, '/Schema/Steps/') && preg_match("/'source_type'\s*=>/", $source) === 1) {
                $writers[$relative] = true;
            }

            if (preg_match('/\b(morphMap|enforceMorphMap|requireMorphMap|morphTo|morphOne|morphMany|morphToMany|morphedByMany|getMorphClass)\s*\(|->(nullableM|m)orphs\(/', $source) === 1) {
                $morphApi[$relative] = true;
            }
        }

        $referenceNodes = [];
        foreach ($definitions->plugins->nodes as $slug => $node) {
            if ($node->reference !== ReferencePolicy::Snapshot) {
                $referenceNodes[$slug] = $node->reference->value;
            }
        }

        return [
            'columns' => $columns,
            'writers' => $writers,
            'eloquent_morph_api' => $morphApi,
            'reference_nodes' => $referenceNodes,
        ];
    }

    /**
     * Two-way comparison of one fixture section with the extracted section. Every identity on HEAD is classified:
     * `frozen` (value fixed exactly; a list means a set) or `unfrozen` (present, changes in a later phase).
     *
     * @param  array<string, mixed>  $fixture  decoded tests/Fixtures/Identities/<section>.json
     * @param  array<string, array<string, mixed>>  $extracted  vocabulary => identity => value
     * @return list<string> one line per divergence, `section.vocabulary: identity …`
     */
    public static function diff(string $section, array $fixture, array $extracted): array
    {
        $problems = [];
        /** @var array<string, array{frozen: array<array-key, mixed>, unfrozen?: array<string, string>}> $vocabularies */
        $vocabularies = $fixture['vocabularies'] ?? [];

        foreach (array_diff(array_keys($extracted), array_keys($vocabularies)) as $vocabulary) {
            $problems[] = "{$section}.{$vocabulary}: vocabulary extracted from code but absent from the fixture";
        }

        foreach ($vocabularies as $vocabulary => $entry) {
            $where = "{$section}.{$vocabulary}";

            if (! array_key_exists($vocabulary, $extracted)) {
                $problems[] = "{$where}: vocabulary in the fixture but not extracted from code";

                continue;
            }
            $frozen = array_is_list($entry['frozen']) && $entry['frozen'] !== [] && is_string($entry['frozen'][0])
                ? array_fill_keys($entry['frozen'], true)
                : $entry['frozen'];
            $unfrozen = $entry['unfrozen'] ?? [];
            $actual = $extracted[$vocabulary];

            foreach (array_intersect_key($frozen, $unfrozen) as $identity => $_) {
                $problems[] = "{$where}: {$identity} is both frozen and unfrozen";
            }

            foreach ($frozen as $identity => $value) {
                if (! array_key_exists($identity, $actual)) {
                    $problems[] = "{$where}: frozen {$identity} is missing from code";
                } elseif ($actual[$identity] !== $value) {
                    $problems[] = "{$where}: frozen {$identity} is ".json_encode($value, JSON_UNESCAPED_SLASHES).' in the fixture, '.json_encode($actual[$identity], JSON_UNESCAPED_SLASHES).' in code';
                }
            }

            foreach (array_keys($unfrozen) as $identity) {
                if (! array_key_exists($identity, $actual)) {
                    $problems[] = "{$where}: unfrozen {$identity} is missing from code (record its phase change in the fixture)";
                }
            }

            foreach (array_keys(array_diff_key($actual, $frozen, $unfrozen)) as $identity) {
                $problems[] = "{$where}: {$identity} is in code but not classified in the fixture";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function configFiles(): array
    {
        $files = array_merge(...array_values(array_map(static fn (string $directory): array => glob($directory.'/*.php') ?: [], OwnersCatalogue::fromRoot($this->root)->directories('config'))));
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function packageSources(): array
    {
        $files = [];
        foreach (OwnersCatalogue::fromRoot($this->root)->sourceRoots() as $directory) {
            $files = [...$files, ...OwnersCatalogue::phpFiles($directory)];
        }
        sort($files);

        return $files;
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, true>
     */
    private static function values(string $enum): array
    {
        return array_fill_keys(self::list($enum), true);
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     * @return list<string>
     */
    private static function list(string $enum): array
    {
        $values = array_map(static fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
        sort($values);

        return $values;
    }
}
