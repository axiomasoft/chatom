<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\SectionCompiler;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Data\CompileContext;

function p051Context(string $env = 'local', bool $allow = false): CompileContext
{
    return new CompileContext($env, 'sqlite', ['sqlite'], 'App\\Models\\User', $allow);
}

function p051Sections(): array
{
    return [new P051RouteSection, new P051MessagesSection, new P051ForumSection];
}

it('compiles env integers, missing values and nullable defaults without a container', function (): void {
    $compiled = (new SectionCompiler)->compile(p051Sections(), [
        'chatom' => ['route' => ['prefix' => 'api/v1/chatom', 'middleware' => ['api']], 'messages' => ['max_nodes' => '2000']],
        'chatom-forum' => ['space' => 'forum', 'forum_mode' => 'flat_with_reply_refs', 'max_links' => null, 'types' => ['topic' => ['slow_mode' => 5]]],
    ], p051Context());
    expect($compiled->get(P051MessageLimits::class)->maxNodes)->toBe(2000)
        ->and($compiled->get(P051ForumSettings::class)->maxLinks)->toBeNull()
        ->and($compiled->get(P051ForumSettings::class)->types)->toBe(['topic' => 5])
        ->and($compiled->unsafePaths)->toBe([]);
});

it('aggregates all eleven problems by path with suggestions and no secret values', function (): void {
    try {
        (new SectionCompiler)->compile(p051Sections(), [
            'chatom' => ['route' => ['prefx' => 'x', 'middleware' => 'api'], 'messages' => ['max_nodes' => 0, 'max_depth' => 65, 'max_content_bytes' => 'big'], 'webhooks' => []],
            'chatom-forum' => ['space' => 'default', 'forum_mode' => 'tree', 'types' => ['topic' => ['slow_mode' => -1, 'slowmode' => 1]], 'api_token' => 'sekrit'],
        ], p051Context());
        test()->fail('Expected invalid configuration');
    } catch (InvalidConfigurationException $e) {
        expect($e->problems())->toBe([
            'chatom-forum.api_token: unknown key',
            'chatom-forum.forum_mode: must be one of [flat, flat_with_reply_refs], got "tree"',
            'chatom-forum.space: must name a dedicated space, not "default"',
            'chatom-forum.types.topic.slow_mode: must be between 0 and 3600, got -1',
            'chatom-forum.types.topic.slowmode: unknown key',
            'chatom.messages.max_content_bytes: must be an integer, got "big"',
            'chatom.messages.max_depth: must be between 1 and 64, got 65',
            'chatom.messages.max_nodes: must be between 1 and 100000, got 0',
            'chatom.route.middleware: must be a list of strings, got "api"',
            'chatom.route.prefx: unknown key (did you mean "prefix"?)',
            'chatom.webhooks: unknown key',
        ])->and($e->getMessage())->not->toContain('sekrit');
    }
});

it('records unsafe paths in local and explicitly allowed production', function (string $env, bool $allow): void {
    $compiled = (new SectionCompiler)->compile(p051Sections(), ['chatom' => ['messages' => ['unsafe_unbounded' => true]]], p051Context($env, $allow));
    expect($compiled->unsafePaths)->toBe(['chatom.messages.unsafe_unbounded']);
})->with([['local', false], ['production', true]]);

it('refuses unsafe production settings without an override', function (): void {
    try {
        (new SectionCompiler)->compile(p051Sections(), ['chatom' => ['messages' => ['unsafe_unbounded' => true]]], p051Context('production'));
        test()->fail('Expected production guard');
    } catch (InvalidConfigurationException $e) {
        expect($e->problems())->toBe(['chatom.messages.unsafe_unbounded: unsafe setting is not allowed in production (set chatom.unsafe.allow_in_production / CHATOM_ALLOW_UNSAFE=true to accept the risk)']);
    }
});

it('rejects duplicate settings producers', function (): void {
    (new SectionCompiler)->compile([new P051RouteSection, new P051RouteSection], [], p051Context());
})->throws(InvalidConfigurationException::class, 'is produced by two sections');

it('rejects a section returning a different settings class', function (): void {
    $section = new class implements ConfigSection
    {
        public function key(): string
        {
            return 'chatom.route';
        }

        public function settingsClass(): string
        {
            return P051RouteSettings::class;
        }

        public function compile(ConfigReader $c): object
        {
            return new stdClass;
        }
    };
    (new SectionCompiler)->compile([$section], [], p051Context());
})->throws(InvalidConfigurationException::class, '::compile() must return');

it('collects each callback exceptions at the item path', function (): void {
    $section = new class implements ConfigSection
    {
        public function key(): string
        {
            return 'chatom';
        }

        public function settingsClass(): string
        {
            return stdClass::class;
        }

        public function compile(ConfigReader $c): object
        {
            $c->each('types', static fn (ConfigReader $child): never => throw InvalidConfigurationException::forMessage('bad type'));

            return new stdClass;
        }
    };
    (new SectionCompiler)->compile([$section], ['chatom' => ['types' => ['topic' => []]]], p051Context());
})->throws(InvalidConfigurationException::class, 'chatom.types.topic: bad type');

it('redacts raw secret values when any nested path segment matches secret keywords', function (): void {
    $rawSecret = 'SUPER_SECRET_RAW_TOKEN_999';
    $section = new class implements ConfigSection
    {
        public function key(): string
        {
            return 'acme.secret';
        }

        public function settingsClass(): string
        {
            return P051SecretSettings::class;
        }

        public function compile(ConfigReader $c): P051SecretSettings
        {
            return new P051SecretSettings(
                $c->string('value', '', pattern: '/^[a-z]+$/'),
            );
        }
    };

    try {
        (new SectionCompiler)->compile([$section], ['acme' => ['secret' => ['value' => $rawSecret]]], p051Context());
        test()->fail('Expected nested secret format failure.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->problems())->toBe(['acme.secret.value: must match /^[a-z]+$/, got <redacted>'])
            ->and($exception->getMessage())->toContain('<redacted>')
            ->and($exception->getMessage())->not->toContain($rawSecret);
    }
});

final readonly class P051SecretSettings
{
    public function __construct(public string $value) {}
}

final readonly class P051RouteSettings
{
    public function __construct(public string $prefix, public array $middleware) {}
}
enum P051Mode: string
{
    case Flat = 'flat';
    case Refs = 'flat_with_reply_refs';
}
final readonly class P051ForumSettings
{
    public function __construct(public string $space, public P051Mode $mode, public ?int $maxLinks, public array $types) {}
}
final class P051Leaky
{
    public array $cache = [];

    public function __construct(public int $a) {}
}

final class P051RouteSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.route';
    }

    public function settingsClass(): string
    {
        return P051RouteSettings::class;
    }

    public function compile(ConfigReader $c): P051RouteSettings
    {
        return new P051RouteSettings($c->string('prefix', 'api/v1/chatom', pattern: '#^[a-z0-9/_-]+$#'), $c->stringList('middleware', ['api']));
    }
}

final class P051ForumSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-forum';
    }

    public function settingsClass(): string
    {
        return P051ForumSettings::class;
    }

    public function compile(ConfigReader $c): P051ForumSettings
    {
        $space = $c->string('space', 'forum');

        if ($space === 'default') {
            $c->fail('space', 'must name a dedicated space, not "default"');
        }

        return new P051ForumSettings(
            $space,
            P051Mode::from($c->oneOf('forum_mode', 'flat', ['flat', 'flat_with_reply_refs'])),
            $c->nullableInt('max_links', null, 0, 1000),
            $c->each('types', static fn (ConfigReader $t): int => $t->int('slow_mode', 0, 0, 3600)),
        );
    }
}
final class P051MessagesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom.messages';
    }

    public function settingsClass(): string
    {
        return P051MessageLimits::class;
    }

    public function compile(ConfigReader $config): P051MessageLimits
    {
        return new P051MessageLimits(
            maxLength: $config->int('max_length', 4000, min: 1, max: 100_000, doc: 'Maximum derived plain-text body length (characters).'),
            maxNodes: $config->int('max_nodes', 5000, min: 1, max: 100_000, doc: 'Maximum number of nodes in a message-document (checked before the deep walk).'),
            maxContentBytes: $config->int('max_content_bytes', 65_536, min: 256, max: 16_777_216, doc: 'Maximum JSON-encoded content size in bytes (also the HTTP edge rule).'),
            maxDepth: $config->int('max_depth', 64, min: 1, max: 64, doc: 'Maximum nesting depth of a message-document (the frontend renders at most 64).'),
            unbounded: $config->unsafeBool('unsafe_unbounded', doc: 'Disable every message limit above. Unsafe: production requires chatom.unsafe.allow_in_production.'),
        );
    }
}

final readonly class P051MessageLimits
{
    public function __construct(
        public int $maxLength,
        public int $maxNodes,
        public int $maxContentBytes,
        public int $maxDepth,
        public bool $unbounded = false,
    ) {}

    public function exceedsLength(int $length): bool
    {
        return ! $this->unbounded && $length > $this->maxLength;
    }

    public function exceedsNodes(int $nodes): bool
    {
        return ! $this->unbounded && $nodes > $this->maxNodes;
    }

    public function exceedsBytes(int $bytes): bool
    {
        return ! $this->unbounded && $bytes > $this->maxContentBytes;
    }

    public function exceedsDepth(int $depth): bool
    {
        return ! $this->unbounded && $depth > $this->maxDepth;
    }
}
