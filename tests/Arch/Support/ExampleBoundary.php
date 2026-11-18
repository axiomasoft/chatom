<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use Packman\Attributes\Api;
use Packman\Attributes\Spi;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/** External examples can reference Chatom only through explicitly classified types. */
final class ExampleBoundary
{
    /** @return list<string> */
    public static function violations(string $directory): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $violations = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $ast = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);
            foreach ((new NodeFinder)->findInstanceOf($ast, Node\Name::class) as $name) {
                $resolved = $name->getAttribute('resolvedName') ?? $name;
                $type = $resolved->toString();

                if (! str_starts_with($type, 'Chatom\\')) {
                    continue;
                }

                if (ApiSurface::isInternal($type)) {
                    $violations[] = $file->getPathname().' references internal '.$type;
                } elseif (! class_exists($type) && ! interface_exists($type) && ! trait_exists($type)) {
                    $violations[] = $file->getPathname().' references unknown '.$type;
                } else {
                    $reflection = new ReflectionClass($type);

                    if ($reflection->getAttributes(Api::class) === [] && $reflection->getAttributes(Spi::class) === []) {
                        $violations[] = $file->getPathname().' references unclassified '.$type;
                    }
                }
            }
        }

        return array_values(array_unique($violations));
    }
}
