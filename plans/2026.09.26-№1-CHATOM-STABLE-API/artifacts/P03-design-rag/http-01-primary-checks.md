# http-01 — primary checks (2026-09-26)

## Packagist rector/rector (curl https://repo.packagist.org/p2/rector/rector.json)

latest versions: 2.6.7, 2.6.6, 2.6.5

## rector-src@main rules/Renaming/Rector (codeload tarball listing)

```
rules/Renaming/Rector/Cast/RenameCastRector.php
rules/Renaming/Rector/ClassConstFetch/RenameClassConstFetchRector.php
rules/Renaming/Rector/ClassMethod/RenameAnnotationRector.php
rules/Renaming/Rector/Class_/RenameAttributeRector.php
rules/Renaming/Rector/ConstFetch/RenameConstantRector.php
rules/Renaming/Rector/FuncCall/RenameFunctionRector.php
rules/Renaming/Rector/MethodCall/RenameMethodRector.php
rules/Renaming/Rector/Name/RenameClassRector.php
rules/Renaming/Rector/PropertyFetch/RenamePropertyRector.php
rules/Renaming/Rector/StaticCall/RenameStaticMethodRector.php
rules/Renaming/Rector/String_/RenameStringRector.php
```

No parameter / named-argument renaming rule. RenameMethodRector config is per class:
```php
    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Turn method names to new ones', [
            new ConfiguredCodeSample(
                <<<'CODE_SAMPLE'
$someObject = new SomeExampleClass;
$someObject->oldMethod();
CODE_SAMPLE
                ,
                <<<'CODE_SAMPLE'
$someObject = new SomeExampleClass;
$someObject->newMethod();
CODE_SAMPLE
                ,
                [new MethodCallRename('SomeExampleClass', 'oldMethod', 'newMethod')]
            ),
        ]);
    }
```

## ts-morph docs https://ts-morph.com/manipulation/renaming (WebFetch)

- rename(): "will rename all usages of `MyEnum` to `NewEnum` across _all_ files."
- renameInComments / renameInStrings: `false` by default.
- usePrefixAndSuffixText: shorthand `{ a }` becomes `{ a: b }` when renaming `a` to `b`.

## php.net PhpToken::tokenize (WebFetch https://www.php.net/manual/en/phptoken.tokenize.php)

`public static function PhpToken::tokenize(string $code, int $flags = 0): array` — since PHP 8; returns PhpToken objects; flag TOKEN_PARSE recognises reserved words in specific contexts. Token texts concatenate back to the source losslessly.

## getrector.com rule finder — HTTP 500 at fetch time (not used).
