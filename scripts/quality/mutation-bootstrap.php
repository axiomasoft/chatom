<?php

declare(strict_types=1);

require_once __DIR__.'/mutation-autoload.php';

// The merged JUnit can select files from both roots in a single mutant process.
foreach (json_decode(getenv('CHATOM_MUTATION_PEST_ROOTS') ?: '[]', true, flags: JSON_THROW_ON_ERROR) as $suiteRoot) {
    foreach (['Pest.php', 'Helpers.php', 'Expectations.php'] as $file) {
        if (is_file($suiteRoot.'/'.$file)) {
            require_once $suiteRoot.'/'.$file;
        }
    }
    foreach (['Datasets', 'Helpers', 'Expectations'] as $directory) {
        if (is_dir($suiteRoot.'/'.$directory)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($suiteRoot.'/'.$directory)) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    require_once $file->getPathname();
                }
            }
        }
    }
}
