<?php

declare(strict_types=1);

/** Identity of the benchmark instrumentation and measured PHP/config sources, including uncommitted files. */
$root = dirname(__DIR__, 2);
$files = [];
foreach (['bench/src', 'bench/bin', 'bench/ci', 'bench/schema', 'packages'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && ! str_contains($file->getPathname(), '/node_modules/') && in_array($file->getExtension(), ['php', 'json', 'yaml', 'sh'], true)) {
            $files[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }
}
foreach (['composer.json', 'testbench.yaml', 'bench/profiles.json'] as $path) {
    $files[$path] = hash_file('sha256', $root.'/'.$path);
}
ksort($files);
echo hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))."\n";
