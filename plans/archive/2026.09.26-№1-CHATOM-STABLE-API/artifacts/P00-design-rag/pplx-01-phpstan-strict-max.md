# pplx-01 — perplexity search, 2026-09-26

**Query:** phpstan/phpstan-strict-rules latest version compatible with PHPStan 2.x; is PHPStan level "max" equal to level 10 in PHPStan 2 (2026)?

**Answer (verbatim):**

As of September 26, 2026, the latest stable phpstan/phpstan-strict-rules release shown on Packagist is 2.0.12. It requires phpstan/phpstan: ^2.1.52, so it is compatible with PHPStan 2.1.52 and later 2.x versions allowed by that constraint—not necessarily every PHPStan 2.x release.
Yes: in PHPStan 2, --level max currently resolves to level 10, the highest available level. PHPStan’s docs say max aliases the highest level; they also describe level 10 as checking implicit as well as explicit mixed types.
One caveat: max tracks the highest level in future releases, so it could become stricter if PHPStan adds a higher level. Pin --level 10 if you want to keep the level fixed across upgrades.

**Sources:**
1. [packagist](https://packagist.org/packages/phpstan/phpstan-strict-rules)
2. [phpstan](https://phpstan.org/user-guide/rule-levels)
