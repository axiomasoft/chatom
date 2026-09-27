# pplx-02 — perplexity search, 2026-09-27

**Query:** phpstan/phpdoc-parser 2.x latest version 2026: how to parse a PHPDoc string with ParserConfig, Lexer, TypeParser, ConstExprParser, PhpDocParser and get @param @return generic types like list<Foo>, array<string, Bar>; API changes from 1.x to 2.0

**Answer (verbatim, code blocks kept):**

As of September 27, 2026, the latest Packagist release is phpstan/phpdoc-parser 2.3.5 (published August 31, 2026). The 2.x parsing flow uses one shared ParserConfig, then Lexer → TokenIterator → PhpDocParser; @param and @return types are returned as AST nodes, and casting a type node to string gives its PHPDoc spelling.

```
composer require phpstan/phpdoc-parser:^2.3
```
```php
$config = new ParserConfig(usedAttributes: []);
$lexer = new Lexer($config);
$constExprParser = new ConstExprParser($config);
$typeParser = new TypeParser($config, $constExprParser);
$phpDocParser = new PhpDocParser($config, $typeParser, $constExprParser);
$tokens = new TokenIterator($lexer->tokenize($doc));
$phpDocNode = $phpDocParser->parse($tokens);
foreach ($phpDocNode->getParamTagValues() as $param) { printf("%s: %s\n", $param->parameterName, (string) $param->type); }
foreach ($phpDocNode->getReturnTagValues() as $return) { printf("@return %s\n", (string) $return->type); }
```

The parser does not turn Foo or Bar into PHP class objects or resolve names. It preserves the type expression as AST; use its nodes for structural inspection, or stringify the type node when you just need the PHPDoc text. The package supports generic type syntax, including types such as array<string> and Collection<covariant T>.

For generic types, the type node is generally a GenericTypeNode. Its type is the base type node and genericTypes contains the argument nodes.

Changes from 1.x to 2.0: constructor configuration consolidated into ParserConfig passed to lexer and parsers; PHP 7.4+ minimum; stricter handling of malformed type syntax (can be reported as invalid tag values); ConstExprStringNode::$value unescaped; ArrayShapeNode factories createSealed()/createUnsealed().

Sources:
1. https://packagist.org/packages/phpstan/phpdoc-parser
2. https://github.com/phpstan/phpdoc-parser/blob/2.0.x/UPGRADING.md
