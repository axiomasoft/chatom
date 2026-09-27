<?php

// Worked example of the P05.1 kernel (pure PHP, no Laravel). Run from the repository root:
//   php plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P05-design/facts/compiler-worked-example.php > …/compiler-worked-example.out
// Stubs: #[Spi]/#[Api] attributes and InvalidConfigurationException (their real code is P04's).

declare(strict_types=1);

namespace {
    spl_autoload_register(static function (string $c): void {
        $f = __DIR__.'/../code/packages/core/src/'.str_replace('\\', '/', substr($c, 7)).'.php';
        if (str_starts_with($c, 'Chatom\\') && is_file($f)) {
            require $f;
        }
    });
}

namespace Chatom\Attributes {
    #[\Attribute] final class Spi { public const IMPLEMENT = 'implement'; public const CALL = 'call'; public function __construct(public string $kind, public string $since) {} }
}

namespace Chatom\Configuration\Exceptions {
    final class InvalidConfigurationException extends \RuntimeException
    {
        /** @var list<string> */
        private array $problems = [];

        /** @param non-empty-list<string> $problems — the real factory is shown in examples.md §P05.1-exception */
        public static function fromProblems(array $problems): self
        {
            $e = new self('Invalid chatom configuration ('.count($problems).' problem'.(count($problems) === 1 ? '' : 's')."):\n- ".implode("\n- ", $problems));
            $e->problems = $problems;

            return $e;
        }

        /** @return list<string> */
        public function problems(): array { return $this->problems; }
    }
}

namespace Demo {
    use Chatom\Configuration\Contracts\ConfigReader;
    use Chatom\Configuration\Contracts\ConfigSection;

    final readonly class RouteSettings { public function __construct(public string $prefix, public array $middleware) {} }
    enum Mode: string { case Flat = 'flat'; case Refs = 'flat_with_reply_refs'; }
    final readonly class ForumSettings { public function __construct(public string $space, public Mode $mode, public ?int $maxLinks, public array $types) {} }
    final class Leaky { public array $cache = []; public function __construct(public int $a) {} }

    final class RouteSection implements ConfigSection
    {
        public function key(): string { return 'chatom.route'; }
        public function settingsClass(): string { return RouteSettings::class; }
        public function compile(ConfigReader $c): RouteSettings
        {
            return new RouteSettings($c->string('prefix', 'api/v1/chatom', pattern: '#^[a-z0-9/_-]+$#'), $c->stringList('middleware', ['api']));
        }
    }

    final class ForumSection implements ConfigSection
    {
        public function key(): string { return 'chatom-forum'; }
        public function settingsClass(): string { return ForumSettings::class; }
        public function compile(ConfigReader $c): ForumSettings
        {
            $space = $c->string('space', 'forum');
            if ($space === 'default') {
                $c->fail('space', 'must name a dedicated space, not "default"');
            }

            return new ForumSettings(
                $space,
                Mode::from($c->oneOf('forum_mode', 'flat', ['flat', 'flat_with_reply_refs'])),
                $c->nullableInt('max_links', null, 0, 1000),
                $c->each('types', static fn (ConfigReader $t): int => $t->int('slow_mode', 0, 0, 3600)),
            );
        }
    }
}

namespace {
    use Chatom\Configuration\Data\CompileContext;
    use Chatom\Configuration\Exceptions\InvalidConfigurationException;
    use Chatom\Configuration\Internal\Sections\MessagesSection;
    use Chatom\Configuration\Internal\Services\DefinitionsCodec;
    use Chatom\Configuration\Internal\Services\DefinitionsCache;
    use Chatom\Configuration\Internal\Services\SectionCompiler;


    $ctx = static fn (string $env = 'local', bool $allow = false): CompileContext => new CompileContext($env, 'sqlite', ['sqlite'], 'App\\Models\\User', $allow);
    $sections = [new Demo\RouteSection, new MessagesSection, new Demo\ForumSection];
    $run = static function (string $title, array $roots, CompileContext $c) use ($sections): void {
        echo "## {$title}\n";
        try {
            $r = (new SectionCompiler)->compile($sections, $roots, $c);
            echo json_encode(array_map(static fn (object $o): array => (array) $o, $r->settings), JSON_UNESCAPED_SLASHES), "\n";
            echo 'unsafe=', json_encode($r->unsafePaths), ' schema_rows=', count($r->schema), "\n";
        } catch (InvalidConfigurationException $e) {
            echo $e->getMessage(), "\n";
        }
    };

    $valid = [
        'chatom' => ['route' => ['prefix' => 'api/v1/chatom', 'middleware' => ['api']], 'messages' => ['max_nodes' => '2000']],
        'chatom-forum' => ['space' => 'forum', 'forum_mode' => 'flat_with_reply_refs', 'max_links' => null, 'types' => ['topic' => ['slow_mode' => 5]]],
    ];
    $run('1 valid (env string "2000" coerced, missing keys -> defaults, null nullable)', $valid, $ctx());

    $bad = [
        'chatom' => ['route' => ['prefx' => 'x', 'middleware' => 'api'], 'messages' => ['max_nodes' => 0, 'max_depth' => 65, 'max_content_bytes' => 'big'], 'webhooks' => []],
        'chatom-forum' => ['space' => 'default', 'forum_mode' => 'tree', 'types' => ['topic' => ['slow_mode' => -1, 'slowmode' => 1]], 'api_token' => 'sekrit'],
    ];
    $run('2 every problem at once, sorted, with suggestions', $bad, $ctx());

    $unsafe = ['chatom' => ['messages' => ['unsafe_unbounded' => true]], 'chatom-forum' => []];
    $run('3 unsafe in local: allowed and reported', $unsafe, $ctx());
    $run('4 unsafe in production without override: refused', $unsafe, $ctx('production'));
    $run('5 unsafe in production with allow_in_production', $unsafe, $ctx('production', true));

    echo "## 6 cache round trip + fingerprint\n";
    $codec = new DefinitionsCodec;
    $settings = (new SectionCompiler)->compile($sections, $valid, $ctx())->settings;
    $encoded = $codec->encode($settings);
    echo 'round_trip_equal=', var_export($codec->decode($encoded) == $settings, true), "\n";
    echo 'var_export_scalar_only=', var_export(! str_contains(var_export($encoded, true), '::__set_state'), true), "\n";
    $fpA = DefinitionsCache::fingerprint($valid, [MessagesSection::class, Demo\RouteSection::class], $ctx());
    $fpB = DefinitionsCache::fingerprint($valid, [Demo\RouteSection::class, MessagesSection::class], $ctx());
    $changed = $valid;
    $changed['chatom']['messages']['max_nodes'] = '2001';
    $fpC = DefinitionsCache::fingerprint($changed, [MessagesSection::class, Demo\RouteSection::class], $ctx());
    $fpD = DefinitionsCache::fingerprint($valid, [MessagesSection::class, Demo\RouteSection::class], $ctx('production'));
    echo 'fingerprint_order_independent=', var_export($fpA === $fpB, true), ' value_sensitive=', var_export($fpA !== $fpC, true), ' env_sensitive=', var_export($fpA !== $fpD, true), "\n";
    try {
        DefinitionsCache::fingerprint(['chatom' => ['x' => static fn () => 1]], [], $ctx());
    } catch (LogicException $e) {
        echo 'closure_refused=', substr($e->getMessage(), 0, 70), "\n";
    }

    echo "## 7 negative control: lossy object refused\n";
    try {
        $codec->encode(new Demo\Leaky(1));
    } catch (LogicException $e) {
        echo $e->getMessage(), "\n";
    }
}
