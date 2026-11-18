<?php

declare(strict_types=1);

namespace Chatom\Tests\Unit\Plugins\Support {
    use Chatom\Plugins\Contracts\ChatomExtension;
    use Chatom\Plugins\PluginManifest;
    use Chatom\Plugins\PluginRegistrar;
    use Closure;
    use LogicException;
    use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
    use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
    use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

    /**
     * A fixture plugin configured per test: the static map holds the manifest and the registrar callback of each
     * concrete class, because the compiler instantiates plugins with `new $class()`.
     */
    abstract class FixturePlugin implements ChatomExtension, ExtensionPlugin
    {
        /** @var array<class-string, array{0: PluginManifest, 1: Closure(PluginRegistrar): void}> */
        public static array $definitions = [];

        /** @var array<class-string, int> */
        public static array $instances = [];

        public function __construct()
        {
            self::$instances[static::class] = (self::$instances[static::class] ?? 0) + 1;
        }

        /** @param  (Closure(PluginRegistrar): void)|null  $register */
        public static function define(PluginManifest $manifest, ?Closure $register = null): string
        {
            self::$definitions[static::class] = [$manifest, $register ?? static function (PluginRegistrar $registrar): void {}];

            return static::class;
        }

        public static function reset(): void
        {
            self::$definitions = [];
            self::$instances = [];
        }

        public function manifest(): PackmanPluginManifest
        {
            $manifest = (self::$definitions[static::class] ?? throw new LogicException('Undefined fixture plugin '.static::class))[0];

            return new PackmanPluginManifest(
                id: $manifest->id,
                version: '1.0.0',
                resourceRoot: $manifest->resourceRoot,
                databases: $manifest->databases,
            );
        }

        public function register(PackmanPluginRegistrar $registrar): void {}

        public function contribute(PluginRegistrar $registrar): void
        {
            (self::$definitions[static::class][1])($registrar);
        }
    }

    /** A first-party-namespaced fixture (reserved ids allowed). */
    final class ChatomNamedPlugin extends FixturePlugin {}

    final class NeedsArguments extends FixturePlugin
    {
        public function __construct(public string $required)
        {
            parent::__construct();
        }
    }
}

namespace Acme\A {
    use Chatom\Channels\Contracts\GrantableAction;
    use Chatom\Operations\Pipeline\OperationContext;
    use Chatom\Operations\Pipeline\Stage;
    use Chatom\Spaces\Space;
    use Chatom\Storage\Contracts\MediaProbe;
    use Chatom\Storage\Contracts\MessageFileSource;
    use Chatom\Storage\Data\MediaProbeResult;
    use Chatom\Storage\Enums\MediaKind;
    use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
    use Illuminate\Http\UploadedFile;

    final class APlugin extends FixturePlugin {}

    final class ImageProbe implements MediaProbe
    {
        public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
        {
            return $current->with('probed_by', 'recording');
        }
    }

    final class FileSource implements MessageFileSource
    {
        public function files(Space $space, array $messageIds): array
        {
            return [];
        }
    }

    enum Actions: string implements GrantableAction
    {
        case Approve = 'approve';
    }

    enum CoreClash: string implements GrantableAction
    {
        case Send = 'send_message';
    }

    final class ValidateStage implements Stage
    {
        public function handle(OperationContext $context): void {}
    }
}

namespace Acme\B {
    use Chatom\Channels\Contracts\GrantableAction;
    use Chatom\Operations\Pipeline\OperationContext;
    use Chatom\Operations\Pipeline\Stage;
    use Chatom\Spaces\Space;
    use Chatom\Storage\Contracts\MediaProbe;
    use Chatom\Storage\Contracts\MessageFileSource;
    use Chatom\Storage\Data\MediaProbeResult;
    use Chatom\Storage\Enums\MediaKind;
    use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
    use Chatom\VoiceMessage\Testing\FakeMediaProbe;
    use Illuminate\Http\UploadedFile;

    final class BPlugin extends FixturePlugin {}

    final class VoiceProbe implements MediaProbe
    {
        public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
        {
            return (new FakeMediaProbe)->probe($file, $kind, $current);
        }
    }

    final class FileSource implements MessageFileSource
    {
        public function files(Space $space, array $messageIds): array
        {
            return [];
        }
    }

    enum Actions: string implements GrantableAction
    {
        case Approve = 'approve';
    }

    final class ValidateStage implements Stage
    {
        public function handle(OperationContext $context): void {}
    }
}

namespace Acme\C {
    use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;

    final class CPlugin extends FixturePlugin {}
}

namespace Acme\X {
    use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;

    final class XPlugin extends FixturePlugin {}
}

namespace Acme\Native {
    use Closure;
    use LogicException;
    use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;
    use Packman\Doctor\Data\DoctorContext;
    use Packman\Doctor\Data\DoctorFinding;
    use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
    use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
    use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

    final class NativeHealthCheck implements PackmanHealthCheck
    {
        public function code(): string
        {
            return 'acme.native.health';
        }

        public function requiresDatabase(): bool
        {
            return false;
        }

        public function slice(DoctorContext $context): array
        {
            return [
                [
                    DoctorFinding::ok(
                        code: 'acme.native.ok',
                        message: 'Native Packman health check ok.',
                        slice: 'acme.native.health',
                    ),
                ],
                ['ok' => true],
            ];
        }
    }

    abstract class NativeFixturePlugin implements ExtensionPlugin
    {
        /** @var array<class-string, array{0: PackmanPluginManifest, 1: Closure(PackmanPluginRegistrar): void}> */
        public static array $definitions = [];

        /** @param (Closure(PackmanPluginRegistrar): void)|null $register */
        public static function define(PackmanPluginManifest $manifest, ?Closure $register = null): string
        {
            self::$definitions[static::class] = [
                $manifest,
                $register ?? static function (PackmanPluginRegistrar $registrar): void {},
            ];

            return static::class;
        }

        public static function reset(): void
        {
            self::$definitions = [];
        }

        public function manifest(): PackmanPluginManifest
        {
            return (self::$definitions[static::class] ?? throw new LogicException('Undefined native plugin '.static::class))[0];
        }

        public function register(PackmanPluginRegistrar $registrar): void
        {
            (self::$definitions[static::class][1])($registrar);
        }
    }

    final class DependentNativePlugin extends NativeFixturePlugin {}

    final class BaseNativePlugin extends NativeFixturePlugin {}
}
