# P12.9 execution premises

PHPStan - PHP Static Analysis Tool 2.2.16; strict-rules 2.0.12. No dependency update. Installed runtime confirms compatibility through max/strict analysis; existing design captures remain applicable.

- PHPStan PHPDoc types: https://phpstan.org/writing-php-code/phpdoc-types — shapes and generics describe actual builder/parser output.
- Diagnostic identifiers inspected at execution: https://phpstan.org/error-identifiers/cast.string , https://phpstan.org/error-identifiers/cast.useless , https://phpstan.org/error-identifiers/argument.type , https://phpstan.org/error-identifiers/property.uninitialized .
- Runtime-owned primary sources: vendor/laravel/framework/src/Illuminate/Contracts/Database/Query/Expression.php and vendor/laravel/framework/src/Illuminate/Contracts/Encryption/Encrypter.php. Their interfaces allow the fixed, grammar-quoted unread expression and the existing encryption binding without adding package dependencies.
- Grok native CLI docs: ~/.grok/docs/user-guide/14-headless-mode.md and 18-sandbox.md. Linux bubblewrap refused uid mapping before the first launch; actual review uses only read_file, grep, list_dir, with shell/edit/network tools absent and no context flag.

No timed benchmark, historical dataset rewrite or external compatibility change was needed.
