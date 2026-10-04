# pplx-09-pest5-contract-suites

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Pest PHP version 5 release 2026 features; how to ship reusable contract test suites in a Composer package for Pest and PHPUnit (abstract TestCase, traits, datasets), like php-http psr7-integration-tests
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

Pest 5 is a plausible consumer-side test runner for a reusable contract suite, but the contract package should not require Pest. Keep the shared tests as PHPUnit-compatible abstract test cases, let implementers supply the concrete factory or adapter, and let each consuming repository choose PHPUnit or Pest. Pest 5 was released in 2026; it requires PHP 8.4+ and is built on PHPUnit 13. Headline additions: Test Impact Analysis, agent verification, evals, PHPStan and Rector plugins, time-balanced sharding, new expectations.

Layout: src/AdapterContractTestCase.php; require phpunit/phpunit range only if published test classes need it at install.
Abstract test case: name it Abstract…ContractTestCase (not *Test) so runners don't execute the base; abstract protected function createAdapter(); test_* methods + static data providers. Consumers subclass in their own suite and supply the factory. Mirrors php-http/psr7-integration-tests (dev dependency, configure own suite).
Pest consumers can run classic PHPUnit test classes. Pest-specific layer optional; datasets in consumer tests.
Split: abstract PHPUnit test cases for reusable behaviour; traits only for helpers/setup; Pest datasets in consumer tests; consumer-owned concrete subclasses.
Compatibility: Pest 5 is tied to PHPUnit 13 and PHP 8.4+; validate a consumer fixture under each supported combination in CI. The php-http README confirms the workflow; the abstract-case example is a recommended pattern, not a claim about that repo's class structure.

Sources: 1. https://pestphp.com/docs/pest5-now-available 2. https://github.com/php-http/psr7-integration-tests 3. https://pestphp.com/docs/datasets
