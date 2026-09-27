# P00.2 — Surface catalog: execution checkpoint @ `87417ea685d767e56146960c192af407a801e52b`

Catalogue generation has not completed. No measured surface-catalog JSON is published.

## Reproduce

PHP 8.4.25, `nikic/php-parser v5.9.0`, script SHA-256 `7295d1902336d90dfc6a954997777005f7d360b13e1651079fd57fbf012f86ca`.
The script and TypeScript collector are byte-identical to design artifacts; PHP lint passes for both script copies.
The tracked product inputs are unchanged from `18fdea8`. Both TypeScript collector runs are byte-identical.

Original prescribed invocation (inside `chatom-php84`, mounted disposable worktree and plan):

```bash
php /plan/artifacts/P00/scripts/surface-catalog.php --root=/app --out=/app/var/p00/cat-1.json --ts=/app/var/p00/ts.json
```

Exit code 255, reproduced twice. Original raw failure:

```text
Fatal error: Uncaught AssertionError: assert(!$this->isPartialFunctionApplication()) in /app/vendor/nikic/php-parser/lib/PhpParser/Node/Expr/CallLike.php:49
Stack trace:
#0 /app/vendor/nikic/php-parser/lib/PhpParser/Node/Expr/CallLike.php(49): assert(false, 'assert(!$this->...')
#1 /plan/artifacts/P00/scripts/surface-catalog.php(280): PhpParser\Node\Expr\CallLike->getArgs()
#2 /plan/artifacts/P00/scripts/surface-catalog.php(349): ownership('/app', Array)
#3 {main}
  thrown in /app/vendor/nikic/php-parser/lib/PhpParser/Node/Expr/CallLike.php on line 49
```

`ownership()` calls `CallLike::getArgs()` unconditionally at line 280; `getArgs()` asserts that the node is not a partial function application (including first-class callables). Assertions are enabled (`zend.assertions=1`) in this execution image.

Runbook F12 requires stopping and escalation for a script/parser discrepancy on unchanged product inputs. Owner decision requested: permit the same script with `php -d zend.assertions=-1`, preserving exact source/expected bytes and accepting only a fully identical expected result. No such exception has been assumed.

Plan-lint also reports the fresh bundle's design-time reference to `surface-catalog.expected.json` (273606 bytes / 59379 estimated tokens) as oversized, and the P00.2 total as 102381 >100000. The expected artifact was used by filesystem comparison; it was not loaded into model context. The immutable spec and expected artifact remain unchanged.

## Independent boundary confirmation

Fresh reviewer `/root/p00_2_boundary_review`, context `isolated-child-return`, verdict **JUSTIFIED**.
The exact-command requirement and F12 stop/escalation boundary are explicit (`phases/P00/P00.2.md:36–41`, `research/P00-design.md:175,188,195`).
Disabling assertions is reversible but changes the prescribed invocation; modifying the source breaches the 1:1 copying requirement.
The boundary concerns authorization, not implementation difficulty or an external outage.
Safe continuation after owner exception: two unchanged-script runs with the permitted PHP flag, deterministic output and full equality to the unchanged expected JSON after removing `.generator`.

`composer why nikic/php-parser` (actual resolve):

```text
pestphp/pest-plugin-mutate          v4.0.1   requires  nikic/php-parser (^5.6.1)            
phpunit/php-code-coverage           12.5.7   requires  nikic/php-parser (^5.7.0)            
psy/psysh                           v0.12.24 requires  nikic/php-parser (^5.0 || ^4.0)      
sebastian/complexity                5.0.0    requires  nikic/php-parser (^5.0)              
sebastian/lines-of-code             4.0.1    requires  nikic/php-parser (^5.7.0)            
symfony/translation                 v8.1.5   conflicts nikic/php-parser (<5.0)              
ta-tikoma/phpunit-architecture-test 0.8.7    requires  nikic/php-parser (^4.18.0 || ^5.0.0)
```

Disposable catalog worktree removed after retaining the failure checkpoint. No catalogue JSON was produced.
