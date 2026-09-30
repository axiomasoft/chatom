<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

/** Proof only for a narrow CHECK grammar. No SQL-expression equivalence heuristic. */
final class ObjectDefinition
{
    public static function check(string $sql): ?string
    {
        // Strip balanced parentheses enclosing the WHOLE expression, never interior grouping.
        $sql = trim($sql);
        while (str_starts_with($sql, '(') && str_ends_with($sql, ')')) {
            $depth = 0;
            $whole = true;
            for ($i = 0; $i < strlen($sql) - 1; $i++) {
                if ($sql[$i] === '(') {
                    $depth++;
                }

                if ($sql[$i] === ')') {
                    $depth--;
                }

                if ($depth === 0) {
                    $whole = false;

                    break;
                }
            }

            if (! $whole) {
                break;
            }
            $sql = trim(substr($sql, 1, -1));
        }

        // Single ordinary lowercase identifier compared with an integer. Quotes are lexical only.
        if (preg_match('/^(?:([a-z_][a-z0-9_]*)|`([a-z_][a-z0-9_]*)`|"([a-z_][a-z0-9_]*)")\s*(>=|<=|<>|=|>|<)\s*(-?[0-9]+)$/D', $sql, $m)) {
            return ($m[1] ?: ($m[2] ?: $m[3])).' '.$m[4].' '.$m[5];
        }

        // Casts, IN/ANY rewrites, strings, functions, trigger bodies and arbitrary boolean logic are unproven.
        return null;
    }
}
