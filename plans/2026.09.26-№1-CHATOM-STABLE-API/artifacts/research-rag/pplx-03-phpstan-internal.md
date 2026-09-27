# pplx-03 — perplexity search, 2026-09-26

**Query:** PHPStan 2.x @internal annotation enforcement across packages: does PHPStan report usage of @internal classes from another root namespace? phpstan-strict-rules, level 10 bleeding edge 2026

**Answer (verbatim):**

Yes. In PHPStan 2.1.13+, with Bleeding Edge enabled, @internal usage is enforced by top-level/root namespace, not by Composer package boundaries. If a symbol is declared under Acme\PackageA, code under Acme\PackageB is within the same Acme root namespace, so PHPStan generally treats that use as allowed—even if the code is in a separate package. Code under a different root, such as OtherVendor\App, is reported.
The PHPStan docs’ example marks AwesomeLibrary\Foo\Foo as internal and says use outside the top AwesomeLibrary namespace is an error. That rule is available in PHPStan 2.1.13 with Bleeding Edge; it is not a feature of phpstan-strict-rules or level 10 itself. Level 10 checks strictness around mixed; strict rules and Bleeding Edge are additional checks/configuration.
Practical implication: @internal is useful for enforcing a namespace boundary, but it does not provide independent package-level visibility when packages share the same root namespace. If you need package-to-package enforcement inside that root, you’ll need a separate mechanism—such as a custom rule or architecture test. The docs describe the boundary as the top-level namespace; they don’t document a Composer-package-aware boundary.

Sources:
1. phpstan.org/writing-php-code/phpdocs-basics
