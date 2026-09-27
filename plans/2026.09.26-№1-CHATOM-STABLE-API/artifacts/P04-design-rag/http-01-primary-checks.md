# http-01 — primary sources (WebFetch), 2026-09-27

## 1. https://symfony.com/doc/current/contributing/code/bc.html
Extract (tool summary of the page, quoted rows):
- "Using our Interfaces": type hinting against the interface — Yes; calling a method — Yes.
- "Implementing Interfaces": "If you implement an interface, we promise that we won't ever break your code." Implementing a method — Yes; adding an argument to an implemented method — Yes; adding a default value — Yes; adding a return type to an implemented method — Yes.
- Changing Interfaces table: Add parent interface — Yes [2] "The added parent interface must not introduce any new methods that don't exist in the interface already."; **Add method — No**; Add argument without a default value — No; Add argument with a default value — No; Add return type — No.
- "Interfaces, classes, traits, properties, and methods tagged with `@internal` are excluded from the Backward Compatibility promise and should not be used or implemented."
- "`@final since Symfony x.y`" marks code as final without enforcing it, signalling native final in the next major.

## 2. https://packagist.org/packages/phpstan/phpdoc-parser
Latest stable **2.3.5 (2026-08-31)**; `php: ^7.4 || ^8.0`; MIT; "PHPDoc parser with support for nullable, intersection and generic types".

## 3. https://www.php.net/manual/en/language.attributes.syntax.php
- "Arguments can only be literal values or constant expressions. Both positional and named argument syntax are supported." Examples include class constants `#[MyAttribute(MyAttribute::VALUE)]` and named `#[MyAttribute(value: 1234)]`.
- "Attribute names and their arguments are resolved to a class, and the arguments are passed to its constructor when an instance of the attribute is requested through the Reflection API." (validation happens at `ReflectionAttribute::newInstance()`, not at parse time).
