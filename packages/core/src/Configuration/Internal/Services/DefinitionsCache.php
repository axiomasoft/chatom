<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Configuration\Data\CompileContext;
use Composer\InstalledVersions;
use JsonException;
use LogicException;
use Throwable;

/**
 * bootstrap/cache/chatom.php: the compiled RuntimeDefinitions plus the fingerprint of every input they were
 * compiled from, including the installed chatom package versions. A cache whose fingerprint differs from the
 * live inputs, or that no longer decodes against the installed code, is ignored (and definitions are compiled
 * as without a cache), so a forgotten `chatom:optimize` after a config change or package update never serves
 * stale settings.
 */
final readonly class DefinitionsCache
{
    public const int FORMAT = 3;

    public function __construct(
        private string $path,
        private DefinitionsCodec $codec = new DefinitionsCodec,
    ) {}

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @param  array<string, mixed>  $roots
     * @param  list<class-string>  $sectionClasses
     * @param  list<array<string, mixed>>  $schemaInputs  SchemaComponentInputs::fingerprintPayload()
     */
    public static function fingerprint(array $roots, array $sectionClasses, CompileContext $context, array $schemaInputs = []): string
    {
        sort($sectionClasses);

        try {
            $json = json_encode(
                self::canonical(['format' => self::FORMAT, 'code' => self::codeVersions(), 'roots' => $roots, 'sections' => $sectionClasses, 'context' => (new DefinitionsCodec)->encode($context->toArray()), 'schema_components' => $schemaInputs]),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new LogicException('chatom config contains a value that is not config-cache safe (closure or object): '.$e->getMessage(), 0, $e);
        }

        return hash('sha256', $json);
    }

    /** The cached definitions when the file exists and matches $fingerprint; null otherwise. */
    public function read(string $fingerprint): ?RuntimeDefinitions
    {
        if (! is_file($this->path)) {
            return null;
        }
        $data = require $this->path;

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['fingerprint'] ?? null) !== $fingerprint) {
            return null;
        }

        try {
            $definitions = $this->codec->decode($data['definitions'] ?? null);
        } catch (Throwable) {
            // Written by other code (a package update without chatom:optimize): recompile instead of failing boot.
            return null;
        }

        return $definitions instanceof RuntimeDefinitions ? $definitions : null;
    }

    /** Encode, prove the round trip, then replace the file atomically. */
    public function write(RuntimeDefinitions $definitions, string $fingerprint): void
    {
        $encoded = $this->codec->encode($definitions);

        if ($this->codec->decode($encoded) != $definitions) {
            throw new LogicException('Compiled chatom definitions do not survive the cache round trip; refusing to write '.$this->path.'.');
        }
        $php = '<?php return '.var_export(['format' => self::FORMAT, 'fingerprint' => $fingerprint, 'definitions' => $encoded], true).';'.PHP_EOL;
        $dir = dirname($this->path);

        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new LogicException("Cannot create {$dir}.");
        }
        $tmp = tempnam($dir, 'chatom');

        // tempnam() creates 0600; the web server user may differ from the user running chatom:optimize.
        if ($tmp === false || file_put_contents($tmp, $php) === false || ! chmod($tmp, 0666 & ~umask()) || ! rename($tmp, $this->path)) {
            throw new LogicException("Cannot write {$this->path}.");
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->path, true);
        }
    }

    public function clear(): bool
    {
        return ! is_file($this->path) || unlink($this->path);
    }

    /**
     * Version and source reference of every installed chatom package: code-derived defaults (presets, stage
     * graphs, settings shapes) change with them while the raw configuration stays the same.
     *
     * @return array<string, string>
     */
    public static function codeVersions(): array
    {
        if (! class_exists(InstalledVersions::class)) {
            return [];
        }
        $versions = [];
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            if ($package === 'axiomasoft/chatom' || str_starts_with($package, 'axiomasoft/chatom-')) {
                $versions[$package] = (InstalledVersions::getVersion($package) ?? '').'@'.(InstalledVersions::getReference($package) ?? '');
            }
        }
        ksort($versions);

        return $versions;
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            if ($value !== null && ! is_scalar($value)) {
                throw new LogicException('chatom config contains a value that is not config-cache safe: '.get_debug_type($value));
            }

            return $value;
        }
        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
