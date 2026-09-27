# pplx-03 — perplexity search, 2026-09-26

**Query:** Does phpunit 12 (used by Pest 4) require nikic/php-parser ^5 as a direct or transitive dependency (sebastian/code-unit, phpunit/php-code-coverage)? 2026

**Answer (verbatim):**

Yes. With PHPUnit 12 / Pest 4, nikic/php-parser is a transitive dependency, not a direct requirement in your project’s composer.json:
- PHPUnit 12 depends on phpunit/php-code-coverage; PHPUnit’s 12.5 PHAR manifest also lists nikic/php-parser among its bundled dependencies.
- phpunit/php-code-coverage 12 requires nikic/php-parser with a ^5 constraint. The exact minimum 5.x version varies by code-coverage release—for example, the 12.0.4 metadata shown in PHPUnit’s lockfile uses ^5.4.0.
- sebastian/code-unit is not the path that brings it in: its package requirements list PHP, but not nikic/php-parser.
- Pest’s upgrade guide confirms Pest 4 is built on PHPUnit 12.
So if the concern is Composer resolution or a version conflict, follow the constraint from the resolved phpunit/php-code-coverage version in your lockfile. Check the actual path and constraint with:
```
composer why nikic/php-parser composer show phpunit/php-code-coverage
```

**Sources:**
1. [phpunit](https://docs.phpunit.de/en/12.5/installation.html)
2. [github](https://github.com/sebastianbergmann/phpunit/blob/main/composer.lock)
3. [packagist](https://packagist.org/packages/sebastian/code-unit)
4. [pestphp](https://pestphp.com/docs/upgrade-guide)
