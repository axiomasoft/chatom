<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Exceptions\InvalidPluginException;

/**
 * Identity and dependencies of a plugin. Versions are not declared here: Composer is the version authority.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class PluginManifest
{
    public const string ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)+$/';

    private const string PACKAGE_PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/';

    /** @var list<string> */
    public const array DATABASES = ['pgsql', 'mysql', 'mariadb', 'sqlite'];

    /**
     * @param  string  $id  e.g. 'chatom.voice-message', 'acme.badge'
     * @param  string  $package  Composer name, e.g. 'axiomasoft/chatom-voice-message'
     * @param  list<string>  $requires  plugin ids that must be registered and enabled
     * @param  list<string>  $optional  plugin ids integrated when present (ordering only)
     * @param  list<string>  $databases  'pgsql', 'mysql', 'mariadb', 'sqlite'; empty = every supported driver
     *
     * @throws InvalidPluginException
     */
    public function __construct(
        public string $id,
        public string $package,
        public array $requires = [],
        public array $optional = [],
        public array $databases = [],
    ) {
        $problems = [];

        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            $problems[] = "PLUGIN_INVALID_ID [{$id}] must be dot-separated lowercase kebab-case segments, e.g. 'acme.badge'";
        }

        if (preg_match(self::PACKAGE_PATTERN, $package) !== 1) {
            $problems[] = "PLUGIN_INVALID_PACKAGE [{$id}] package [{$package}] is not a Composer package name";
        }

        foreach (['requires' => $requires, 'optional' => $optional] as $field => $ids) {
            foreach ($ids as $other) {
                if (preg_match(self::ID_PATTERN, $other) !== 1) {
                    $problems[] = "PLUGIN_INVALID_ID [{$id}] {$field} names an invalid plugin id";
                } elseif ($other === $id) {
                    $problems[] = "PLUGIN_SELF_REFERENCE [{$id}] {$field} names the plugin itself";
                }
            }
        }

        foreach (array_intersect($requires, $optional) as $both) {
            $problems[] = "PLUGIN_REQUIRES_OPTIONAL [{$id}] [{$both}] is both required and optional";
        }

        foreach ($databases as $database) {
            if (! in_array($database, self::DATABASES, true)) {
                $problems[] = "PLUGIN_INVALID_DATABASE [{$id}] database [{$database}] is not one of ".implode(', ', self::DATABASES);
            }
        }

        if ($problems !== []) {
            throw InvalidPluginException::fromProblems($problems);
        }
    }
}
