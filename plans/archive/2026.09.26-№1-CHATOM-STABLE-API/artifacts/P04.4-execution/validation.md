# P04.4 validation

- `jq '.violations|length' tests/Arch/api-classification-baseline.json` → 0
- `wc -l artifacts/P04/verdicts-P04.4.tsv` → 182
- `vendor/bin/pest tests/Arch/ApiClassificationTest.php` → 2 passed
- `php artifacts/P04-design/scripts/crosscheck-p04.php --final` → unclassified=0 internal_leaks=0 foreign_internal=0 deviations=17
- `php scripts/generate-api-manifest.php --check` → passed
- `php scripts/docs-claim-gate.php` → ok, fences=327 claims=15
- `php scripts/generate-api-reference.php` → ok
- `composer check` → pint, phpstan, rector dry-run, root pest: 4 skipped, 632 passed
- `composer test:packages` → every package suite green, including composer deps
- `composer test:golden` → 1 skipped, 84 passed
