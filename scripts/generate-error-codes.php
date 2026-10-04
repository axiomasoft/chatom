<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

$root = dirname(__DIR__);
$codes = [];
foreach (glob($root.'/packages/*/src') ?: [] as $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (! str_ends_with($file->getFilename(), 'ErrorCode.php')) {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());

        if (! preg_match('/namespace ([^;]+);/', $source, $namespace) || ! preg_match('/enum (\w+): string/', $source, $enum)) {
            continue;
        }
        $class = $namespace[1].'\\'.$enum[1];
        foreach ($class::cases() as $case) {
            if (isset($codes[$case->value])) {
                throw new RuntimeException("Duplicate error code {$case->value}: {$codes[$case->value]} / {$class}");
            }
            $codes[$case->value] = $class;
        }
    }
}
$values = array_keys($codes);
sort($values);
$content = json_encode([
    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
    '$id' => 'urn:chatom:schema:core:json-schema/error-code',
    'title' => 'ErrorCode', 'type' => 'string', 'enum' => $values,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
$target = $root.'/packages/core/resources/contracts/json-schema/error-code.json';

if (in_array('--check', $argv, true)) {
    if (! is_file($target) || file_get_contents($target) !== $content) {
        fwrite(STDERR, "error-codes: stale json-schema/error-code.json\n");
        exit(1);
    }
} else {
    file_put_contents($target, $content);
}
