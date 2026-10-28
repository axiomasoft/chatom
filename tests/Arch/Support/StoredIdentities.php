<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Row conventions: protocol aliases are portable; PHP classes and deployment identities are not. */
final class StoredIdentities
{
    private const array POINTERS = ['source_type', 'actor_type', 'sender_type', 'member_type', 'created_by_type', 'owner_type', 'plugin_id', 'owner_id', 'node_slug'];

    /** @param array<string, string> $sources @return list<string> */
    public static function errors(array $sources): array
    {
        $errors = [];
        $finder = new NodeFinder;
        $parser = (new ParserFactory)->createForHostVersion();
        foreach ($sources as $path => $source) {
            $nodes = $parser->parse($source) ?? [];
            foreach ($finder->findInstanceOf($nodes, Node\ArrayItem::class) as $item) {
                if (! $item->key instanceof Node\Scalar\String_ || ! in_array($item->key->value, self::POINTERS, true)) {
                    continue;
                }

                if (self::unsafe($item->value)) {
                    $errors[] = $path.':'.$item->getStartLine().' non-protocol stored '.$item->key->value;
                }
            }
            foreach ($finder->findInstanceOf($nodes, Node\Expr\MethodCall::class) as $call) {
                if (! $call->name instanceof Node\Identifier) {
                    continue;
                }
                $name = $call->name->toString();
                $column = $call->args[0]->value ?? null;

                if (in_array($name, ['string', 'text', 'char', 'uuid', 'ulid', 'integer', 'bigInteger'], true)
                    && $column instanceof Node\Scalar\String_
                    && preg_match('/^(?:package|deployment|fqcn|source_class|model_class)(?:_(?:id|name|type))?$/D', $column->value) === 1) {
                    $errors[] = $path.':'.$call->getStartLine().' deployment identity column '.$column->value;
                }

                if ($name === 'default' && $call->var instanceof Node\Expr\MethodCall
                    && ($call->var->args[0]->value ?? null) instanceof Node\Scalar\String_
                    && in_array($call->var->args[0]->value->value, self::POINTERS, true)
                    && $column instanceof Node\Expr && self::unsafe($column)) {
                    $errors[] = $path.':'.$call->getStartLine().' non-protocol schema default '.$call->var->args[0]->value->value;
                }
            }
        }

        return $errors;
    }

    private static function unsafe(Node\Expr $value): bool
    {
        // Follow values, not receivers: context->get(Sender::class)->ref->type stores a protocol type.
        return match (true) {
            $value instanceof Node\Scalar\String_ => $value->value !== '' && preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $value->value) !== 1,
            $value instanceof Node\Expr\ClassConstFetch => $value->name instanceof Node\Identifier && strtolower($value->name->toString()) === 'class',
            $value instanceof Node\Expr\FuncCall => $value->name instanceof Node\Name && in_array(strtolower($value->name->toString()), ['get_class', 'get_debug_type'], true),
            $value instanceof Node\Expr\Ternary => ($value->if !== null && self::unsafe($value->if)) || self::unsafe($value->else),
            $value instanceof Node\Expr\BinaryOp\Concat, $value instanceof Node\Expr\BinaryOp\Coalesce => self::unsafe($value->left) || self::unsafe($value->right),
            default => false,
        };
    }
}
