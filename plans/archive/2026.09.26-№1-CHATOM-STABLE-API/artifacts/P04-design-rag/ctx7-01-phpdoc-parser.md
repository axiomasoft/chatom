# ctx7-01 — context7, 2026-09-27

**Library:** `/phpstan/phpdoc-parser` (resolve-library-id: PHPDoc Parser, 384 snippets, reputation High)
**Query:** Parse a PHPDoc string with ParserConfig, Lexer, TokenIterator, TypeParser, ConstExprParser, PhpDocParser in 2.x; get @param/@return/@var tag values and traverse type nodes (IdentifierTypeNode, GenericTypeNode) to collect class names

**Answer (verbatim excerpts):**

Source: https://github.com/phpstan/phpdoc-parser/blob/2.3.x/_autodocs/README.md
```php
$config = new ParserConfig(usedAttributes: []);
$lexer = new Lexer($config);
$constExprParser = new ConstExprParser($config);
$typeParser = new TypeParser($config, $constExprParser);
$phpDocParser = new PhpDocParser($config, $typeParser, $constExprParser);
$tokens = new TokenIterator($lexer->tokenize('/** @param string $x */'));
$phpDocNode = $phpDocParser->parse($tokens);
```
Source: `_autodocs/quick-start.md` — tag accessors: `getTags()`, `getParamTagValues()`, `getReturnTagValues()`, `getThrowsTagValues()`, `getVarTagValues()`, `getMethodTagValues()`, `getPropertyTagValues()`.
Type nodes: `IdentifierTypeNode` ('string', 'User'), `UnionTypeNode`, `IntersectionTypeNode`, `NullableTypeNode`, `GenericTypeNode` ('Collection<User>'; `type` + `genericTypes`), `ArrayTypeNode`, `CallableTypeNode`, `ArrayShapeNode` ('array{key: string}'), `ObjectShapeNode`, `ConditionalTypeNode`, `ConstTypeNode`, `InvalidTypeNode`. `(string) $node` converts back to PHPDoc syntax.
Source: `_autodocs/types.md` — parsing `array<string, int>` yields GenericTypeNode(type: IdentifierTypeNode('array'), genericTypes: [string, int]).
