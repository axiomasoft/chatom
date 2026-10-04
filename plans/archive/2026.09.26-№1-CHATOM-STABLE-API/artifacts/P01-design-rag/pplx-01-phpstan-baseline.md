# pplx-01 — perplexity search, 2026-09-26

**Query:** PHPStan 2 baseline file format phpstan-baseline.neon entries (message, identifier, count, path), --generate-baseline, how to prevent baseline growth in CI, baseline in PHP format

**Answer (verbatim):**

```
PHPStan 2 baselines are configuration files under parameters.ignoreErrors; entries commonly contain message, identifier, count, and path. Use --generate-baseline to create or refresh one, and treat CI's regular baseline-aware analysis as the main guard against new findings—not as a guarantee that nobody can enlarge the baseline in a pull request.

## Entry format
A NEON baseline entry can look like this:
parameters: ignoreErrors: - message: '#^Call to an undefined method .+#' identifier: method.notFound count: 1 path: src/Example.php
- message is a regular expression matched against the error message.
- identifier narrows the match to a PHPStan error type; when both message and identifier are present, both must match.
- count records the expected number of matching occurrences.
- path limits the ignore to a file. Generated entries are typically file-scoped.

## Generate or refresh
vendor/bin/phpstan analyse --generate-baseline
vendor/bin/phpstan analyse --generate-baseline=phpstan-baseline.neon
If the baseline is already included, pass its same path to --generate-baseline. PHPStan notes that this avoids the baseline being double-used during generation. The command's exit code is unusual: 0 means it generated a non-empty baseline; if there are no errors to put in it, it exits 1 unless you pass --allow-empty-baseline.

## Prevent growth in CI
Run ordinary analysis in CI with the committed baseline included … This makes findings not covered by the baseline fail analysis. PHPStan also reports baseline entries that no longer match, by default …
That does not stop a pull request from changing the baseline to suppress newly introduced errors. To prevent that, add a separate CI policy that compares the proposed baseline against the target branch—for example, reject a baseline change that increases its total count. … A count-only check is simple but can miss substitutions—one old error removed and one new one added—so stricter teams can also compare entries by identifier, path, and message. Keep intentional baseline reductions allowed.
Avoid regenerating and committing the baseline automatically on every CI run …

## PHP-format baseline
vendor/bin/phpstan analyse --generate-baseline=phpstan-baseline.php …

Sources: phpstan.org/user-guide/command-line-usage; phpstan.org/user-guide/baseline
```

Подтверждение формата полей — `http-01` §PHPStan baseline (исходник 2.2.x). Код выхода
`--generate-baseline`/`--allow-empty-baseline` — не подтверждался первично; контракт на него
не опирается (P01.1 проверяет результат по файлу, не по exit code).
