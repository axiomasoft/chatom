<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Exact executable case bindings, rather than directory names or a count of test files. */
final class ThreatMatrix
{
    public const array THREATS = [
        'idor', 'space', 'hidden', 'moderator-fields', 'actor-confusion', 'mass-assignment',
        'middleware', 'upload-mime', 'file-model', 'search', 'events', 'ssrf', 'ffprobe',
        'rate-limit', 'cursor', 'revision', 'replay', 'lock-revocation',
    ];

    public static function load(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Architecture/security-matrix.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    public static function errors(array $matrix): array
    {
        $errors = [];
        $rows = $matrix['threats'] ?? [];
        $ids = array_column($rows, 'id');
        foreach (self::THREATS as $id) {
            if (count(array_filter($ids, static fn ($found) => $found === $id)) !== 1) {
                $errors[] = 'missing or duplicate threat: '.$id;
            }
        }
        foreach ($rows as $row) {
            $id = $row['id'];

            if (! in_array($id, self::THREATS, true)) {
                $errors[] = 'unknown threat: '.$id;
            }
            foreach (['threat', 'entrypoint', 'positive', 'negative'] as $field) {
                if (empty($row[$field])) {
                    $errors[] = $id.': missing '.$field;
                }
            }
            foreach ($row['entrypoint'] ?? [] as $entrypoint) {
                if (! is_file(dirname(__DIR__, 3).'/'.$entrypoint)) {
                    $errors[] = $id.': missing entrypoint '.$entrypoint;
                }
            }
            foreach (['positive', 'negative'] as $control) {
                foreach ($row[$control] ?? [] as $ref) {
                    if (! self::hasCase($ref)) {
                        $errors[] = $id.': missing '.$control.' case '.$ref;
                    }
                }
            }
        }

        return $errors;
    }

    /** Resolve the literal test declaration in PHP's AST; a comment mentioning a case is insufficient. */
    public static function hasCase(string $ref): bool
    {
        [$file, $selector] = array_pad(explode('::', $ref, 2), 2, '');

        if ($selector === '' || str_contains($file, '..') || ! str_ends_with($file, 'Test.php')) {
            return false;
        }
        static $cases = [];

        if (! isset($cases[$file])) {
            $path = dirname(__DIR__, 3).'/'.$file;

            if (! is_file($path)) {
                return false;
            }
            $nodes = (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($path)) ?? [];
            $cases[$file] = [];
            foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Expr\FuncCall::class) as $call) {
                if ($call->name instanceof Node\Name && in_array($call->name->toString(), ['it', 'test'], true)
                    && ($call->args[0]->value ?? null) instanceof Node\Scalar\String_
                    && ($call->args[1]->value ?? null) instanceof Node\Expr\Closure
                    && $call->args[1]->value->stmts !== []) {
                    $cases[$file][] = $call->args[0]->value->value;
                }
            }
        }

        return in_array($selector, $cases[$file], true);
    }
}
