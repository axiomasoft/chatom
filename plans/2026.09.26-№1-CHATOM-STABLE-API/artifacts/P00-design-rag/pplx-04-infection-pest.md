# pplx-04 — perplexity search, 2026-09-26

**Query:** Infection PHP mutation testing 0.31 compatibility with Pest 4 and PHP 8.4 — testFramework pest support status 2026

**Answer (verbatim):**

## Bottom line

Infection 0.31 is not a good fit for PHP 8.4, and Pest is not listed among Infection’s currently supported test frameworks. The official PHP compatibility table requires Infection 0.32.7 or later for PHP 8.3; it gives no 0.31 compatibility assurance for PHP 8.4. The current supported-framework list names PHPUnit, PhpSpec, Codeception, and Testo—not Pest.
For Pest 4 specifically, I couldn’t verify an officially supported Infection adapter from the current documentation. That doesn’t prove an adapter can’t work in a particular setup, but it means I wouldn’t treat testFramework: "pest" as officially supported based on these sources.

## Practical recommendation

- Don’t choose Infection 0.31 for a PHP 8.4 project.
- If you need mutation testing with Pest, first verify the adapter and supported version combination in the project’s current releases or CI; the current official framework list doesn’t establish that combination.
- Pest has its own mutation-testing feature: run ./vendor/bin/pest --mutate. Pest 4 supports PHP 8.3 and later, so PHP 8.4 meets its stated minimum.
The relevant constraint is that Infection’s documented minimum for PHP 8.3 is already 0.32.7—so 0.31 predates that documented compatibility floor.

**Sources:**
1. [infection.github](https://infection.github.io/guide/installation.html)
