<?php

declare(strict_types=1);

namespace Chatom\Testkit;

use Chatom\Http\Internal\Contract\ContractFiles;
use Composer\InstalledVersions;
use FilesystemIterator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Uri;
use Opis\JsonSchema\Validator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use stdClass;

final class ContractSchema
{
    public static function assert(string $schemaName, mixed $payload): void
    {
        self::assertFile(ContractFiles::schema($schemaName), $payload);
    }

    public static function assertFile(string $path, mixed $payload): void
    {
        self::assertDefinition(json_decode((string) file_get_contents($path), false, flags: JSON_THROW_ON_ERROR), $payload, basename($path));
    }

    public static function assertDefinition(mixed $schema, mixed $payload, string $label = 'response', ?stdClass $document = null): void
    {
        $validator = self::validator();

        if ($document !== null) {
            $document = clone $document;
            $id = 'urn:chatom:testkit:openapi:'.hash('sha256', json_encode($document, JSON_THROW_ON_ERROR));
            $document->{'$id'} = $id;
            $validator->loader()->resolver()->registerRaw($document);
            $rewrite = function (mixed $value) use (&$rewrite, $id): mixed {
                if ($value instanceof stdClass) {
                    $value = clone $value;
                    foreach (get_object_vars($value) as $key => $child) {
                        $value->{$key} = $key === '$ref' && is_string($child) && str_starts_with($child, '#/')
                            ? $id.$child : $rewrite($child);
                    }
                } elseif (is_array($value)) {
                    $value = array_map($rewrite, $value);
                }

                return $value;
            };
            $schema = $rewrite($schema);
        }
        $data = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), false);
        $result = $validator->validate($data, $schema);

        if ($result->isValid()) {
            return;
        }

        throw new RuntimeException($label.': '.json_encode((new ErrorFormatter)->format($result->error()), JSON_THROW_ON_ERROR));
    }

    /** Published schemas stay open; producers must only emit declared object fields. */
    public static function assertNoUndeclared(string $schema, mixed $payload): void
    {
        $validator = self::validator();
        $definition = json_decode((string) file_get_contents($schema), false, flags: JSON_THROW_ON_ERROR);
        $data = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), false);
        $validator->loader()->loadObjectSchema($definition);
        self::walk($validator, $definition, $data, '$', $definition->{'$id'} ?? 'urn:chatom:test:producer');
    }

    private static function validator(): Validator
    {
        $validator = new Validator;
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $root = InstalledVersions::getInstallPath($package);

            if ($root === null) {
                continue;
            }
            $directory = $root.'/resources/contracts';

            if (! is_dir($directory)) {
                continue;
            }
            $files = [];
            foreach (['events', 'json-schema'] as $group) {
                if (! is_dir($directory.'/'.$group)) {
                    continue;
                }
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory.'/'.$group, FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if ($file->getExtension() === 'json') {
                        $files[] = $file->getPathname();
                    }
                }
            }
            foreach ($files as $file) {
                $schema = json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR);

                if ($schema instanceof stdClass && isset($schema->{'$id'})) {
                    $validator->loader()->resolver()->registerRaw($schema);
                }
            }
        }

        return $validator;
    }

    private static function walk(Validator $validator, mixed $schema, mixed $data, string $path, string $base): void
    {
        if (! $schema instanceof stdClass) {
            return;
        }

        $base = isset($schema->{'$id'}) ? (string) Uri::merge($schema->{'$id'}, $base, true) : $base;

        if (isset($schema->{'$ref'})) {
            $uri = Uri::merge($schema->{'$ref'}, $base, true);
            $resolved = $validator->loader()->loadSchemaById($uri);

            if ($resolved === null) {
                throw new RuntimeException('Unresolved producer schema: '.$schema->{'$ref'});
            }
            self::walk($validator, $resolved->info()->data(), $data, $path, (string) $uri);
        }
        foreach ($schema->allOf ?? [] as $branch) {
            self::walk($validator, $branch, $data, $path, $base);
        }
        foreach (['anyOf', 'oneOf'] as $union) {
            foreach ($schema->{$union} ?? [] as $branch) {
                if ($validator->validate($data, $branch)->isValid()) {
                    self::walk($validator, $branch, $data, $path, $base);

                    break;
                }
            }
        }

        if ($data instanceof stdClass && isset($schema->properties)) {
            foreach (get_object_vars($data) as $key => $value) {
                if (! property_exists($schema->properties, $key)) {
                    throw new RuntimeException('Undeclared producer field '.$path.'.'.$key);
                }
                self::walk($validator, $schema->properties->{$key}, $value, $path.'.'.$key, $base);
            }
        }

        if (is_array($data) && isset($schema->items)) {
            foreach ($data as $index => $value) {
                self::walk($validator, $schema->items, $value, $path.'['.$index.']', $base);
            }
        }
    }
}
