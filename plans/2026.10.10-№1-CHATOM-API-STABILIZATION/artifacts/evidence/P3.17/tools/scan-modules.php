<?php

declare(strict_types=1);

// Read-only evidence scanner. AST references describe static dependencies, not runtime reachability.
$root = $argv[1];
$output = $argv[2] ?? __DIR__.'/baseline.json';
require $root.'/vendor/autoload.php';
$parser = (new PhpParser\ParserFactory)->createForNewestSupportedVersion();
$finder = new PhpParser\NodeFinder;
$packages = [];
$types = [];
$files = [];
$edges = [];
$target = ['attachments' => 'module:attachments', 'webhooks' => 'module:webhooks', 'poll' => 'module:poll', 'voice-message' => 'module:voice-message', 'forum' => 'module:forum', 'testkit' => 'testkit'];
// P3.17 evidence copy: also the consolidated module roots packages/core/modules/<m> (owner = module name).
$roots = [...array_map(dirname(...), glob($root.'/packages/*/composer.json') ?: []), ...(glob($root.'/packages/core/modules/*', GLOB_ONLYDIR) ?: [])];
foreach ($roots as $dir) {
    $manifest = $dir.'/composer.json';
    $owner = basename($dir);
    $composer = is_file($manifest) ? json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR) : [];
    $npmFile = $dir.'/package.json';
    $npm = is_file($npmFile) ? json_decode(file_get_contents($npmFile), true, flags: JSON_THROW_ON_ERROR) : null;
    $packages[$owner] = ['composer' => array_intersect_key($composer, array_flip(['name', 'require', 'require-dev', 'autoload', 'extra'])), 'npm' => $npm === null ? null : array_intersect_key($npm, array_flip(['name', 'exports', 'peerDependencies', 'peerDependenciesMeta', 'dependencies', 'sideEffects', 'files']))];
    if (! is_dir($dir.'/src')) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir.'/src', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = substr($file->getPathname(), strlen($root) + 1);
        $source = file_get_contents($file->getPathname());
        $ast = $parser->parse($source);
        $traverser = new PhpParser\NodeTraverser(new PhpParser\NodeVisitor\NameResolver);
        $ast = $traverser->traverse($ast ?? []);
        $imports = [];
        foreach ($finder->findInstanceOf($ast, PhpParser\Node\Stmt\Use_::class) as $use) {
            foreach ($use->uses as $item) {
                $imports[] = ['name' => $item->name->toString(), 'alias' => $item->getAlias()->toString(), 'line' => $item->getStartLine()];
            }
        }
        foreach ($finder->findInstanceOf($ast, PhpParser\Node\Stmt\GroupUse::class) as $use) {
            foreach ($use->uses as $item) {
                $imports[] = ['name' => $use->prefix->toString().'\\'.$item->name->toString(), 'alias' => $item->getAlias()->toString(), 'line' => $item->getStartLine()];
            }
        }
        $references = [];
        foreach ($finder->findInstanceOf($ast, PhpParser\Node\Name::class) as $name) {
            $resolved = $name->getAttribute('resolvedName') ?? $name;
            $value = $resolved->toString();
            if (str_starts_with($value, 'Chatom\\')) {
                $references[$value] = true;
            }
        }
        $strings = [];
        foreach ($finder->findInstanceOf($ast, PhpParser\Node\Scalar\String_::class) as $string) {
            if (str_starts_with($string->value, 'Chatom\\')) {
                $strings[] = ['value' => $string->value, 'line' => $string->getStartLine()];
            }
        }
        foreach ($finder->findInstanceOf($ast, PhpParser\Node\Stmt\ClassLike::class) as $type) {
            if ($type->name === null || ! isset($type->namespacedName)) {
                continue;
            }
            $name = $type->namespacedName->toString();
            $marker = 'internal';
            foreach ($type->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    $attributeName = $attribute->name->toString();
                    if ($attributeName === 'Chatom\\Attributes\\Api') {
                        $marker = 'api';
                    } elseif ($attributeName === 'Chatom\\Attributes\\Spi') {
                        $marker = 'spi';
                        foreach ($attribute->args as $arg) {
                            if ($arg->value instanceof PhpParser\Node\Expr\ClassConstFetch) {
                                $marker = 'spi:'.strtolower($arg->value->name->toString());
                            }
                        }
                    }
                }
            }
            $types[$name] = ['owner' => $owner, 'target_owner' => $target[$owner] ?? 'core', 'path' => $path, 'line' => $type->getStartLine(), 'kind' => $type->getType(), 'marker' => $marker];
        }
        $files[$path] = ['owner' => $owner, 'sha256' => hash('sha256', $source), 'imports' => $imports, 'references' => array_keys($references), 'fqcn_strings' => $strings];
    }
}
ksort($types);
ksort($files);
ksort($packages);
foreach ($files as $path => $file) {
    foreach ($file['references'] as $name) {
        $other = $types[$name]['owner'] ?? null;
        if ($other !== null && $other !== $file['owner']) {
            $edges[$file['owner'].' -> '.$other][] = ['path' => $path, 'type' => $name];
        }
    }
}
ksort($edges);
$counts = [];
foreach ($types as $type) {
    $counts[$type['owner']][$type['marker']] = ($counts[$type['owner']][$type['marker']] ?? 0) + 1;
}
$data = ['method' => 'nikic/php-parser AST; imports, resolved names and literal FQCNs; no dynamic call/dataflow analysis', 'baseline' => trim(shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD')), 'packages' => $packages, 'counts' => $counts, 'types' => $types, 'files' => $files, 'cross_owner_edges' => $edges];
file_put_contents($output, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
echo json_encode(['baseline' => $data['baseline'], 'types' => count($types), 'files' => count($files), 'counts' => $counts, 'output' => $output], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
