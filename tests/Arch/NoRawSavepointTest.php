<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/** @return list<string> */
function rawTransactionViolations(string $path): array
{
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $tree = $parser->parse((string) file_get_contents($path));
    $traverser = new NodeTraverser(new ParentConnectingVisitor);
    $tree = $traverser->traverse($tree ?? []);
    $violations = [];
    $store = str_ends_with($path, '/Operations/Internal/Persistence/ConnectionIdempotencyReceiptStore.php');
    $transactionPort = str_ends_with($path, '/Spaces/Internal/Services/ConnectionSpaceTransactions.php')
        || str_ends_with($path, '/Spaces/Internal/Services/ConnectionWork.php')
        || str_ends_with($path, '/Operations/Internal/Pipeline/OperationRunner.php')
        || str_ends_with($path, '/Schema/Internal/Services/SchemaStepRunner.php');

    foreach ((new NodeFinder)->find($tree, static fn (Node $node): bool => $node instanceof String_
        || $node instanceof MethodCall || $node instanceof StaticCall) as $node) {
        if ($node instanceof String_ && preg_match('/\bSAVEPOINT\b/i', $node->value) === 1) {
            $parent = $node->getAttribute('parent');
            $allowed = $store && $parent instanceof Concat && $parent->left === $node
                && $parent->right instanceof ClassConstFetch
                && $parent->right->class instanceof Node\Name && $parent->right->class->toString() === 'self'
                && $parent->right->name instanceof Node\Identifier && $parent->right->name->toString() === 'SAVEPOINT';

            if (! $allowed) {
                $violations[] = $path.':'.$node->getStartLine();
            }
        }

        if (($node instanceof MethodCall || $node instanceof StaticCall) && $node->name instanceof Node\Identifier
            && $node->name->toString() === 'transaction' && ! $transactionPort) {
            $violations[] = $path.':'.$node->getStartLine();
        }
    }

    return $violations;
}

it('keeps raw savepoints and connection transactions inside their owning adapters', function (): void {
    $violations = [];

    foreach ((glob(dirname(__DIR__, 2).'/packages/*/src') ?: []) as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $violations = [...$violations, ...rawTransactionViolations($file->getPathname())];
            }
        }
    }

    expect($violations)->toBe([]);
});

it('reports the exact line of a raw-savepoint fixture', function (): void {
    $path = __DIR__.'/fixtures/savepoint/RawSavepoint.php';

    expect(rawTransactionViolations($path))->toBe([$path.':9']);
});

it('rejects connection transactions outside the owner adapter', function (): void {
    $path = __DIR__.'/fixtures/savepoint/RawTransaction.php';

    expect(rawTransactionViolations($path))->toBe([$path.':9']);
});
