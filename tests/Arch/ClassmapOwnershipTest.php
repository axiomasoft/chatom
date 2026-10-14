<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * O3.1 / A5 (R4): one file per FQCN across every non-dev PSR-4 root the shipped manifests declare, roots that do not
 * nest, no module directory left inside the core root, and every class owned by exactly the owner the ownership
 * catalogue gives both its namespace and its file. Longest-prefix autoloading proves none of this: a stale second copy
 * of a moved class would load from whichever root Composer tries first.
 */
const CLASSMAP_MODULE_DIRECTORIES = ['Attachments', 'VoiceMessage', 'Poll', 'Webhooks', 'Forum', 'Testkit'];

/** @return list<array{prefix: string, dir: string, manifest: string}> non-dev PSR-4 roots of the shipped manifests */
function classmapRoots(OwnersCatalogue $catalogue): array
{
    $roots = [];

    foreach ($catalogue->composerManifests() as $manifest) {
        $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);

        foreach ($json['autoload']['psr-4'] ?? [] as $prefix => $paths) {
            foreach ((array) $paths as $path) {
                $roots[] = ['prefix' => $prefix, 'dir' => rtrim(dirname($manifest).'/'.$path, '/'), 'manifest' => substr($manifest, strlen($catalogue->root) + 1)];
            }
        }
    }

    return $roots;
}

/** @return array<string, list<string>> FQCN => repository-relative files declaring it */
function classmapDeclarations(OwnersCatalogue $catalogue, array $roots): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $declared = [];

    foreach ($roots as ['dir' => $dir]) {
        foreach (OwnersCatalogue::phpFiles($dir) as $file) {
            $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($file)) ?? []);

            foreach ((new NodeFinder)->findInstanceOf($ast, ClassLike::class) as $type) {
                if ($type->namespacedName !== null) {
                    $declared[$type->namespacedName->toString()][] = substr($file, strlen($catalogue->root) + 1);
                }
            }
        }
    }
    ksort($declared);

    return $declared;
}

/** The owner whose namespace prefix is the longest match of a FQCN. */
function classmapNamespaceOwner(OwnersCatalogue $catalogue, string $fqcn): ?string
{
    $owner = null;
    $longest = -1;

    foreach ($catalogue->declarations() as $name => $categories) {
        foreach ($categories['namespaces'] as $prefix) {
            if (str_starts_with($fqcn, $prefix) && strlen($prefix) > $longest) {
                $owner = $name;
                $longest = strlen($prefix);
            }
        }
    }

    return $owner;
}

it('declares every class in exactly one file of the shipped PSR-4 roots', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $twice = array_filter(classmapDeclarations($catalogue, classmapRoots($catalogue)), static fn (array $files): bool => count($files) > 1);

    expect($twice)->toBe([]);
});

it('keeps the PSR-4 roots apart', function (): void {
    $roots = classmapRoots(OwnersCatalogue::repository());
    $nested = [];

    foreach ($roots as $a) {
        foreach ($roots as $b) {
            if ($a !== $b && ($a['dir'] === $b['dir'] || str_starts_with($a['dir'].'/', $b['dir'].'/'))) {
                $nested[] = "{$a['prefix']} {$a['dir']} ({$a['manifest']}) inside {$b['prefix']} {$b['dir']} ({$b['manifest']})";
            }
        }
    }

    expect($nested)->toBe([]);
});

it('leaves no module directory inside the core source root', function (): void {
    $root = OwnersCatalogue::repository()->root;
    $present = array_values(array_filter(CLASSMAP_MODULE_DIRECTORIES, static fn (string $directory): bool => is_dir($root.'/packages/core/src/'.$directory)));

    expect($present)->toBe([]);
});

it('gives every class the owner of its namespace and of its file, under the PSR-4 prefix of its root', function (): void {
    $catalogue = OwnersCatalogue::repository();
    $roots = classmapRoots($catalogue);
    $mismatched = [];

    foreach (classmapDeclarations($catalogue, $roots) as $fqcn => $files) {
        $byNamespace = classmapNamespaceOwner($catalogue, $fqcn);

        foreach ($files as $file) {
            $byPath = $catalogue->ownerOfPath($file);
            $root = array_values(array_filter($roots, static fn (array $root): bool => str_starts_with($catalogue->root.'/'.$file, $root['dir'].'/')))[0] ?? null;

            if ($byNamespace === null || $byNamespace !== $byPath || $root === null || ! str_starts_with($fqcn, $root['prefix'])) {
                $mismatched[] = "{$fqcn} in {$file}: namespace owner ".($byNamespace ?? '-').', path owner '.($byPath ?? '-').', root '.($root['prefix'] ?? '-');
            }
        }
    }

    expect($mismatched)->toBe([]);
});
