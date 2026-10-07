# P12.8: trait consumers and generic PHPDoc evidence

Date: 2026-10-07. Tool: web.run. Query: official trait-analysis and PHPDoc-types documentation.

How PHPStan analyses traits | PHPStan (https://phpstan.org/blog/how-phpstan-analyses-traits)
citeturn1view0 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://phpstan.org/blog/how-phpstan-analyses-traits","lineno":null}); Total lines: 68
L0: Blog
L1: 
L2:   * cite0†All Articles L3:   * cite1†Releases L4:   * cite2†Guides L5:   * cite3†Other L6: 
L7: Other Sections
L8: 
L9:   * cite4†RSS L10: 
L11: cite5†Sponsor PHPStan! L12: 
L13: cite6†Menu L14: # How PHPStan analyses traits
L15: 
L16: May 16, 2021 · 2 min read
L17: 
L18: Traits are a mechanism to reuse code. They’re copy-paste implemented at the language level. Contents of a used trait become part of the class that uses it.
L19: 
L20: Consider the following code:
L21: 
L22:     `trait FooTrait
L23:     {
L24: 
L25:     	public function doFoo(): int
L26:     	{
L27:     		// Access to an undefined property FooTrait::$foo.
L28:     		// Or is it?
L29:     		return $this->foo;
L30:     	}
L31: 
L32:     }`
L33: If PHPStan would approach trait analysis in a traditional way, it would report the error. But whether the error is real or not depends on the class that uses the trait:
L34: 
L35:     `class Foo
L36:     {
L37: 
L38:     	// there's no property $this–>foo, error should be reported
L39:     	use FooTrait;
L40: 
L41:     }
L42: 
L43:     class Bar
L44:     {
L45: 
L46:     	// the property exists, do not report the error
L47:     	use FooTrait;
L48: 
L49:     	private int $foo;
L50: 
L51:     }`
L52: PHPStan does not analyse traits in isolation, it analyses them only as part of a class that uses them. In order for a trait to be analysed, both the using class and the trait need to be in analysed paths. Traits that are used zero times will not be analysed at all. Trait that is used 10 times will be analysed 10 times.
L53: 
L54: Let’s say we have file `Foo.php` that contains class `Foo` and then `FooTrait.php` that contains trait `FooTrait` that’s used by class `Foo`.
L55:   * If we run `vendor/bin/phpstan analyse Foo.php`, the trait will not be analysed.
L56:   * If we run `vendor/bin/phpstan analyse FooTrait.php`, the trait will not be analysed.
L57:   * If we run `vendor/bin/phpstan analyse Foo.php FooTrait.php`, the trait will be analysed.
L58: 
L59: This is also one of the reasons cite7†why you should always analyse your whole project .
L60: 
L61: Theme
L62: 
L63: A
L64: 
L65: cite8†Twitter†twitter.com cite9†Mastodon†phpc.social cite10†YouTube†www.youtube.com cite4†RSS L66: 
L67: © 2026 PHPStan s.r.o.
--------------------------------------------------------------------------------
PHPDoc Types | PHPStan (https://phpstan.org/writing-php-code/phpdoc-types)
citeturn1view1 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://phpstan.org/writing-php-code/phpdoc-types","lineno":null}); Total lines: 490
L0: cite0†All Documentation L1: 
L2: Writing PHP Code
L3: 
L4:   * cite1†PHPDocs Basics L5:   * cite2†PHPDoc Types L6:   * cite3†Solving Undefined Variables L7:   * cite4†Narrowing Types L8: 
L9: Other Sections
L10: 
L11:   * cite5†User Guide L12:   * cite6†Config Reference L13:   * cite7†Developing Extensions L14: 
L15: cite8†Sponsor PHPStan! L16: 
L17: cite9†Menu L18: # PHPDoc Types
L19: 
L20: A PHPDoc type is what’s written in place of `[Type]` in annotations like `@var [Type]` or `@param [Type] $foo`. cite1†Learn more about PHPDoc basics » L21: 
L22: Would you like to use advanced PHPDoc types in 3^{rd} party code you have in /vendor? You can! Check out cite10†Stub Files » L23: ## Basic types cite11†# L24: 
L25:   * `int`, `integer`
L26:   * `string`
L27:   * `array-key`
L28:   * `bool`, `boolean`
L29:   * `true`
L30:   * `false`
L31:   * `null`
L32:   * `float`
L33:   * `double`
L34:   * `number`
L35:   * `numeric`
L36:   * `scalar`, `empty-scalar`, `non-empty-scalar`
L37:   * `empty`
L38:   * `array`, `associative-array`
L39:   * `iterable`
L40:   * `callable`, `pure-callable`, `pure-Closure`
L41:   * `resource`, `closed-resource`, `open-resource`
L42:   * `void`
L43:   * `object`, `callable-object`, `callable-array`
L44: ## Mixed cite12†# L45: 
L46: `mixed` type can be used if we don’t want to define a more specific type. PHPStan doesn’t check anything on the `mixed` type - any property or method can be called on it and it can be passed to any type in a function/method call.
L47: 
L48: `non-empty-mixed` is a `mixed` that excludes cite13†falsy values†www.php.net (`false`, `0`, `0.0`, `''`, `'0'`, `[]`, and `null`).
L49: PHPStan has a concept of implicit and explicit `mixed`. Missing typehint is implicit `mixed` - no type was specified as a parameter type or a return type. Explicit `mixed` is written in the PHPDoc. PHPStan’s cite14†rule level 6 isn’t satisfied with implicit `mixed`, but an explicit one is sufficient.
L50: 
L51: cite14†Rule level 9 is stricter about the `mixed` type. The only allowed operation you can do with it is to pass it to another `mixed`.
L52: ## Classes and interfaces cite15†# L53: 
L54: A fully-qualified name (FQN) like `\Foo\Bar\Baz`, or a relative name like `Baz` resolved based on the current namespace and `use` statements can be used.
L55: 
L56: `self` refers to the current class and `parent` refers to the parent class, just like in PHP itself.
L57: 
L58: Trait names cannot be used in PHPDocs, as they cite16†don’t work as native PHP typehints†3v4l.org either.
L59: ## Integer ranges cite17†# L60: 
L61:   * `positive-int`
L62:   * `negative-int`
L63:   * `non-positive-int`
L64:   * `non-negative-int`
L65:   * `non-zero-int`
L66:   * `int<0, 100>`
L67:   * `int<min, 100>`
L68:   * `int<50, max>`
L69: 
L70: ## General arrays cite18†# L71: 
L72:   * `Type[]`
L73:   * `array<Type>`
L74:   * `array<int, Type>`
L75:   * `non-empty-array<Type>`
L76:   * `non-empty-array<int, Type>`
L77: 
L78: ## Lists cite19†# L79: 
L80:   * `list<Type>`
L81:   * `non-empty-list<Type>`
L82: 
L83: Lists are arrays with sequential integer keys starting at 0.
L84: ## Key and value types of arrays and iterables cite20†# L85: 
L86:   * `key-of<Type::ARRAY_CONST>`
L87:   * `value-of<Type::ARRAY_CONST>`
L88: 
L89:     `class Foo {
L90:        public const WHEELER = [
L91:           'car' => 4,
L92:           'bike' => 2,
L93:        ];
L94:     }
L95: 
L96:     /**
L97:      * @param key-of<Foo::WHEELER> $type
L98:      * @param value-of<Foo::WHEELER> $wheels
L99:      */
L100:     function repair(string $type, int $wheels): void
L101:     {
L102:         // $type is 'bike'|'car'
L103:         // $wheels is 2|4
L104:     }`
L105: Additionally `value-of<BackedEnum>` is supported:
L106: 
L107:     `enum Suit: string
L108:     {
L109:         case Hearts = 'H';
L110:         case Spades = 'S';
L111:     }
L112: 
L113:     /**
L114:      * @param array<value-of<Suit>, int> $count
L115:      */
L116:     function foo(array $count): void
L117:     {
L118:         // $count is array<'H'|'S', int>
L119:     }`
L120: ## Iterables cite21†# L121: 
L122:   * `iterable<ValueType>`
L123:   * `iterable<KeyType, ValueType>`
L124:   * `Collection<Type>`
L125:   * `Collection<int, Type>`
L126:   * `Collection|Type[]`
L127: 
L128: These notations specify the iterable key and value types in a foreach statement.
L129: 
L130: These iterable rules are applied only when the `Collection` type isn’t generic. When it’s generic, cite22†generics rules for class-level type variables are applied.
L131: 
L132: If PHPStan encounters `Collection|Foo[]`, two possible paths are taken:
L133:   1. `Collection` implements `Traversable` so `Collection|Foo[]` is interpreted as a `Collection` object that iterates over `Foo`. The array part isn’t applied.
L134:   2. `Collection` does not implement `Traversable` so `Collection|Foo[]` is interpreted as a `Collection` object or an array of `Foo` objects.
L135: 
L136: If `Collection|Foo[]` means “`Collection` or array” in your case even if `Collection` implements `Traversable`, you need to disambiguate the type by using `Collection|array<Foo>` instead.
L137: ## Union types cite23†# L138: 
L139: Written as `Type1|Type2`. cite24†Read more about union types here » L140: 
L141: ## Intersection types cite25†# L142: 
L143: Written as `Type1&Type2`. cite24†Read more about intersection types here » L144: 
L145: ## Parentheses cite26†# L146: 
L147: Parentheses can be used to disambiguate types: `(Type1&Type2)|Type3`
L148: ## static and $this cite27†# L149: 
L150: To denote that a method returns the same type it’s called on, use `@return static` or `@return $this`.
L151: 
L152: This is useful if we want to tell that a method from a parent class will return an object of the child class when the parent class is extended (cite28†see example ).
L153: 
L154: A narrower `@return $this` instead of `@return static` can also be used, and PHPStan will check if you’re really returning the same object instance and not just an object of the child class.
L155: When used inside a cite22†generic class, `static<T>` can be used to specify type arguments for the returned `static` type:
L156: 
L157:     `/**
L158:      * @template T
L159:      */
L160:     class Collection
L161:     {
L162:     	/**
L163:     	 * @param T $item
L164:     	 * @return static<T>
L165:     	 */
L166:     	public function add($item): static
L167:     	{
L168:     		// ...
L169:     	}
L170:     }`
L171: ## Generics cite29†# L172: 
L173: When a class or function is cite22†generic , you specify its type arguments in angle brackets: `Collection<int>`, `Map<string, User>`. These types flow through the analysis and PHPStan verifies they are used consistently.
L174: 
L175: Generic type syntax:
L176:   * `Collection<Type>` — a generic class with a single type argument
L177:   * `Map<string, Type>` — a generic class with multiple type arguments
L178:   * `Collection<covariant Type>` — cite30†call-site covariance (accepts subtypes)
L179:   * `Collection<contravariant Type>` — call-site contravariance (accepts supertypes)
L180:   * `Collection<*>` — cite31†star projection (any type argument, both read and write restricted)
L181: Many built-in PHP classes like `ArrayIterator`, `SplObjectStorage`, `ReflectionClass`, `WeakMap`, and others are made generic through PHPStan’s cite32†stub files†github.com . For example, `ReflectionClass<Foo>` knows it reflects the `Foo` class and `ReflectionClass::newInstance()` returns `Foo`.
L182: 
L183: See also cite33†Generics By Examples » .
L184: ## Conditional return types cite34†# L185: 
L186: A simpler alternative to generics if you just want to infer the return type based on if-else logic.
L187: 
L188:     `/**
L189:      * @return ($size is positive-int ? non-empty-array : array)
L190:      */
L191:     function fillArray(int $size): array
L192:     {
L193:     	...
L194:     }`
L195: 
L196: The condition can also be negated with `is not`:
L197: 
L198:     `/**
L199:      * @return ($value is not null ? string : never)
L200:      */
L201:     function stringify(mixed $value): string
L202:     {
L203:     	...
L204:     }`
L205: It can be combined with generics as well in both the condition and the if-else types:
L206: 
L207:     `/**
L208:      * @template T of int|array<int>
L209:      * @param T $id
L210:      * @return (T is int ? static : array<static>)
L211:      */
L212:     public function fetch(int|array $id)
L213:     {
L214:     	...
L215:     }`
L216: ## Utility types for generics cite35†# L217: 
L218: `template-type` can be used to cite36†get `@template` type from a passed object argument . Related discussion cite37†here†github.com .
L219: 
L220: `new` can be used to cite38†create an object type from a class-string type .
L221: ## class-string cite39†# L222: 
L223: `class-string` type can be used wherever a valid class name string is expected. cite22†Generic variant `class-string<T>` also works, or you can use `class-string<Foo>` to only accept valid class names that are subtypes of Foo.
L224: 
L225: `interface-string` and `trait-string` are aliases for `class-string`. The generic variant `interface-string<T>` also works.
L226: `enum-string` accepts class name strings of enums (equivalent to `class-string<UnitEnum>`). The generic variant `enum-string<T>` further narrows the accepted enum type.
L227: 
L228:     `/**
L229:      * @param class-string $className
L230:      */
L231:     function foo(string $className): void { ... }`
L232: 
L233: Both literal strings with valid class names (`'stdClass'`) and `class` constants (`\stdClass::class`) are accepted as `class-string` arguments.
L234: If you have a general `string` and want to pass it as a `class-string` argument, you need to make sure the string contains a valid class name:
L235: 
L236:     `function bar(string $name): void
L237:     {
L238:         if (class_exists($name)) { // or interface_exists()
L239:             // $name is class-string here


Application: analyse existing concrete trait users in scoped V1; use list, shape, class-string and checked generic assertions without baseline exclusions. Installed versions are verified separately from composer.lock and the local CLIs.

