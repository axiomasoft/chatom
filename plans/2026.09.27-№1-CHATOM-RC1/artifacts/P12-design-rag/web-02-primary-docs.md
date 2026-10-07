# web-02-primary-docs.md

Date: 2026-10-07T08:20:29.223Z
Tool: web.run
Query: ["https://phpstan.org/user-guide/rule-levels","https://phpstan.org/config-reference","https://github.com/phpstan/phpstan-strict-rules","https://pestphp.com/docs/type-coverage","https://github.com/infection/infection","https://infection.github.io/guide/command-line-options.html","https://github.com/Roave/BackwardCompatibilityCheck","https://getrector.com/documentation/set-lists","https://knip.dev/features/monorepos-and-workspaces","https://v2.vitest.dev/config/"]

Exact tool response:

Rule Levels | PHPStan (https://phpstan.org/user-guide/rule-levels)
citeturn1view0 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://phpstan.org/user-guide/rule-levels","lineno":null}); Total lines: 90
L0: cite0†All Documentation L1: 
L2: User Guide
L3: 
L4: Setup
L5: 
L6:   * cite1†Getting Started L7:   * cite2†Command Line Usage L8:   * cite3†Rule Levels L9: 
L10: Handling Errors
L11: 
L12:   * cite4†Ignoring Errors L13:   * cite5†Error Identifiers L14:   * cite6†The Baseline L15:   * cite7†Output Format L16: 
L17: Advanced
L18: 
L19:   * cite8†Discovering Symbols L20:   * cite9†Stub Files L21:   * cite10†Troubleshooting Types L22:   * cite11†Result Cache L23:   * cite12†Extension Library L24:   * cite13†Backward Compatibility Promise L25: 
L26: Other Sections
L27: 
L28:   * cite14†Config Reference L29:   * cite15†Writing PHP Code L30:   * cite16†Developing Extensions L31: cite17†Sponsor PHPStan! L32: 
L33: cite18†Menu L34: # Rule Levels
L35: 
L36: If you want to use PHPStan but your codebase isn’t up to speed with strong typing and PHPStan’s strict checks, you can currently choose from 11 levels (0 is the loosest and 10 is the strictest) by passing `-l|--level` to the `analyse` command.
L37: 
L38:     `vendor/bin/phpstan analyse -l 6 src tests`
L39: 
L40: The default level is 0. Once you specify a configuration file, you also have to specify the level to run.
L41: This feature enables incremental adoption of PHPStan checks. You can start using PHPStan with a lower rule level and increase it when you feel like it.
L42: 
L43: Baseline
L44: 
L45: To be able to run a higher level without fixing all the reported errors first, check out a feature called cite6†the baseline .
L46: 
L47: You can also use `--level max` as an alias for the highest level. This will ensure that you will always use the highest level when upgrading to new versions of PHPStan. ^{cite19†[1] }
L48: Here’s a brief overview of what’s checked on each level. Levels are cumulative - for example running level 5 also gives you all the checks from levels 0-4.
L49:   0. basic checks, unknown classes, unknown functions, unknown methods called on `$this`, wrong number of arguments passed to those methods and functions, always undefined variables
L50:   1. possibly undefined variables, unknown magic methods and properties on classes with `__call` and `__get`
L51:   2. unknown methods checked on all expressions (not just `$this`), validating PHPDocs
L52:   3. return types, types assigned to properties
L53:   4. basic dead code checking - always false `instanceof` and other type checks, dead `else` branches, unreachable code after return; etc.
L54:   5. checking types of arguments passed to methods and functions
L55:   6. report missing typehints
L56:   7. report partially wrong union types - if you call a method that only exists on some types in a union type, level 7 starts to report that; other possibly incorrect situations
L57:   8. report calling methods and accessing properties on nullable types
L58:   9. be strict about explicit `mixed` type - the only allowed operation you can do with it is to pass it to another `mixed`
L59:   10. (New in PHPStan 2.0) be even more strict about the `mixed` type - reports errors even for implicit mixed (missing type), not just explicit mixed
L60: ## Want to go further? cite20†# L61: 
L62: If the level 10 isn’t enough for you and you’re looking for even more strictness and type safety, here are some tips. You can use them even alongside lower rule levels.
L63: 
L64: Use cite21†phpstan-strict-rules†github.com extension. It configures PHPStan in a stricter way and offers additional rules that revolve around strictly and strongly typed code with no loose casting for those who want additional safety in extremely defensive programming.
L65: Enable cite22†Bleeding Edge . It’s a preview of what’s coming in the next major release of PHPStan, but shipping in the current stable release. Bleeding edge users are often rewarded with a more capable analysis sooner than the rest. It can also come with performance improvements. If you enable bleeding edge, and adopt new PHPStan features continuously, you’re gonna have much less work to do when the next major version ships for everyone.
L66: If you use a popular framework like Symfony, Doctrine or Laravel etc., make sure you install a cite12†corresponding extension . It will improve understanding of your code, and also comes with extra rules for correct usage.
L67: 
L68: Go through the extra cite23†configuration options for stricter analysis. Some of them are enabled when you install phpstan-strict-rules, but there are some extra options that aren’t part of any rule level, nor phpstan-strict-rules. A few examples:
L69:   * cite24†`checkUninitializedProperties` : Report typed properties not set in constructor
L70:   * cite25†`checkBenevolentUnionTypes` : Report wrong usage of unknown array keys, and other types
L71:   * cite26†`rememberPossiblyImpureFunctionValues: false` : Do not remember return values of functions that are not marked as pure
L72:   * cite27†`reportPossiblyNonexistentGeneralArrayOffset` : Make sure offset exists before accessing it on a general array
L73:   * cite28†`reportPossiblyNonexistentConstantArrayOffset` : Make sure offset exists before accessing it on an array shape
L74:   * cite29†Bring your exceptions under control with `@throws` L75: * * *
L76: 
L77:   1. Please note that this can create a significant obstacle when upgrading to a newer version because you might have to fix a lot of code to bring the number of errors down to zero. cite30†↩︎ L78: 
L79: cite2†← Previous: Command Line Usage L80: 
L81: cite4†Next: Ignoring Errors → L82: 
L83: Theme
L84: 
L85: A
L86: 
L87: cite31†Twitter†twitter.com cite32†Mastodon†phpc.social cite33†YouTube†www.youtube.com cite34†RSS L88: 
L89: © 2026 PHPStan s.r.o.
--------------------------------------------------------------------------------
Config Reference | PHPStan (https://phpstan.org/config-reference)
citeturn1view1 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://phpstan.org/config-reference","lineno":null}); Total lines: 967
L0: cite0†All Documentation L1: 
L2: Config Reference
L3:   * cite1†NEON format L4:   * cite2†Config file L5:   * cite3†Multiple files L6:   * cite4†Ignoring errors L7:   * cite5†Discovering Symbols L8:   * cite6†Bootstrap L9:   * cite7†Caching L10:   * cite8†Analysed files L11:   * cite9†Rule level L12:   * cite10†Custom ruleset L13:   * cite11†Bleeding edge L14:   * cite12†Solving undefined variables L15:   * cite13†Universal object crates L16:   * cite14†Constants L17:   * cite15†Stub files L18:   * cite16†Stricter analysis L19:   * cite17†Exceptions L20:   * cite18†Vague typehints L21:   * cite19†Type aliases L22:   * cite20†PHPStan Pro L23:   * cite21†Parallel processing L24:   * cite22†Clickable editor URL L25:   * cite23†Miscellaneous parameters L26:   * cite24†Environment variables L27:   * cite25†Expanding paths L28:   * cite26†Custom parameters L29: Other Sections
L30: 
L31:   * cite27†User Guide L32:   * cite28†Writing PHP Code L33:   * cite29†Developing Extensions L34: 
L35: cite30†Sponsor PHPStan! L36: 
L37: cite31†Menu L38: # Config Reference
L39: 
L40: Getting started?
L41: 
L42: This page is about all the configuration options PHPStan has. If you want to learn how to start using PHPStan, head to cite27†Getting Started instead.
L43: 
L44: ## NEON format cite1†# L45: 
L46: PHPStan uses configuration format called cite32†NEON†neon.nette.org . It’s very similar to YAML so if you’re familiar with it, you can also write NEON.
L47: 
L48: This is how a possible example of a config file can look like:
L49: 
L50:     `parameters:
L51:     	level: 6
L52:     	paths:
L53:     		- src
L54:     		- tests`
L55: ## Config file cite2†# L56: 
L57: A config file can be passed to the `phpstan` executable using the `-c|--configuration` option:
L58: 
L59:     `vendor/bin/phpstan analyse -c phpstan.neon`
L60: 
L61: When using a config file, you have to pass the `--level|-l` option to `analyse` command (default value `0` does not apply here), or provide it as a `level` parameter in the config file itself. cite33†Learn more about other command line options » L62: If you do not provide a config file explicitly, PHPStan will look for files named `phpstan.neon`, `phpstan.neon.dist`, or `phpstan.dist.neon` in the current directory.
L63: 
L64: The resolution priority is as such:
L65:   1. If config file is provided as a command line option, it will be used.
L66:   2. Otherwise, if `phpstan.neon` exists in the current working directory, it will be used.
L67:   3. Otherwise, if `phpstan.neon.dist` exists in the current working directory, it will be used.
L68:   4. Otherwise, if `phpstan.dist.neon` exists in the current working directory, it will be used.
L69:   5. If none of the above is true, no config will be used.
L70: The usual practice is to have `phpstan.neon.dist` or `phpstan.dist.neon` under version control, and allow the user to override certain settings in their environment (on their own computer or on a continuous integration server) by creating `phpstan.neon` that’s present in `.gitignore` file. See cite3†Multiple files for more details:
L71: ## Multiple files cite3†# L72: 
L73: The NEON format supports an `includes` section to compose the final configuration from multiple files. Let’s say the `phpstan.neon.dist` project config file looks like this:
L74: 
L75:     `parameters:
L76:     	level: 6
L77:     	paths:
L78:     		- src
L79:     		- tests`
L80: If the user doesn’t have certain PHP extensions, wants to ignore some reported errors from the analysis, and to disable parallel CPU processing, they can create `phpstan.neon` file with this content:
L81: 
L82:     `includes:
L83:     	- phpstan.neon.dist
L84: 
L85:     parameters:
L86:     	ignoreErrors:
L87:     		- '#Function pcntl_open not found\.#'
L88:     	parallel:
L89:     		maximumNumberOfProcesses: 1`
L90: Relative paths in the `includes` section are resolved based on the directory of the config file is in. So in this example, `phpstan.neon.dist` and `phpstan.neon` are next to each other in the same directory.
L91: 
L92: `includes` can also reference PHP files that can be used to define dynamic configurations, see cite34†ignore-by-php-version.neon.php†github.com and cite35†phpstan.neon†github.com as examples.
L93: ## Ignoring errors cite4†# L94: 
L95: Learn more about ignoring errors in the cite36†user guide .
L96: 
L97: Related config keys: cite37†`ignoreErrors` , cite38†`reportUnmatchedIgnoredErrors` , cite39†`reportIgnoresWithoutComments` .
L98: ### `reportIgnoresWithoutComments` cite39†# L99: 
L100: Available in PHPStan 2.1.41
L101: 
L102: default: `false`
L103: When set to `true`, PHPStan reports `@phpstan-ignore` identifiers that don’t have an accompanying comment in parentheses explaining why the error is being ignored. It also disallows `@phpstan-ignore-line` and `@phpstan-ignore-next-line` completely, because these don’t support error identifiers and comments.
L104: 
L105:     `echo $foo; // @phpstan-ignore variable.undefined — reported, no comment
L106:     echo $foo; // @phpstan-ignore variable.undefined (not available at this point) — OK
L107:     // Multiple identifiers: each one needs its own comment
L108:     echo $foo; // @phpstan-ignore variable.undefined, wrong.id — both reported
L109:     echo $foo; // @phpstan-ignore variable.undefined (reason), wrong.id (reason) — OK
L110: 
L111:     echo $foo; // @phpstan-ignore-line — reported, not allowed
L112:     // @phpstan-ignore-next-line — reported, not allowed
L113:     echo $foo;`
L114: ## Discovering symbols cite5†# L115: 
L116: Learn more about discovering symbols in the cite40†user guide .
L117: 
L118: Related config keys: cite41†`scanFiles` , cite41†`scanDirectories` , cite42†`tips.discoveringSymbols` .
L119: ## Bootstrap cite6†# L120: 
L121: If you need to initialize something in PHP runtime before PHPStan runs (like your own autoloader), you can provide your own bootstrap files:
L122: 
L123:     `parameters:
L124:     	bootstrapFiles:
L125:     		- phpstan-bootstrap.php`
L126: 
L127: Relative paths in the `bootstrapFiles` key are resolved based on the directory of the config file is in.
L128: ## Caching cite7†# L129: 
L130: By default, PHPStan stores its cache files in `sys_get_temp_dir() . '/phpstan'` (usually `/tmp/phpstan`). You can override this by setting the `tmpDir` parameter:
L131: 
L132:     `parameters:
L133:     	tmpDir: tmp`
L134: 
L135: Relative path in the `tmpDir` key is resolved based on the directory of the config file is in. In this example PHPStan cache will be stored in `tmp` directory that’s next to the configuration file.
L136: ### `cache.nodesByStringCountMax` cite43†# L137: 
L138: default: `256`
L139: 
L140: Maximum number of parsed PHP files cached in memory by the parser. Increasing this value uses more memory but can speed up analysis by avoiding re-parsing frequently accessed files.
L141: ### `cache.nodesByStringSourceBytesMax` cite44†# L142: 
L143: default: `4194304` (4 MB)
L144: A second cap on the in-memory parser cache, working alongside cite45†`cache.nodesByStringCountMax` . It limits the total size (in bytes) of the source code whose parsed ASTs are kept in memory. Because a parsed AST takes up roughly 50–60× more memory than its source code, this byte-based cap prevents a few large files from pinning hundreds of megabytes in each worker process. When the limit is exceeded, the least-recently-used entries are evicted.
L145: Set it to `0` to disable the byte-based cap and rely solely on the entry-count limit.
L146: ### `cache.resolvedPhpDocBlockCacheCountMax` cite46†# L147: 
L148: default: `2048`
L149: 
L150: Maximum number of resolved PHPDoc blocks cached in memory. PHPDoc resolution is expensive, so this cache improves performance. Increase this for very large codebases with many PHPDoc annotations.
L151: ### `cache.nameScopeMapMemoryCacheCountMax` cite47†# L152: 
L153: default: `2048`
L154: 
L155: Maximum number of file name scope maps (namespace and import context) cached in memory. Used during PHPDoc resolution to look up the correct namespace and `use` statement context.
L156: ### `cache.phpStormStubsNodesCountMax` cite48†# L157: 
L158: default: `128`
L159: 
L160: Maximum number of parsed nodes from the bundled cite49†JetBrains phpstorm-stubs†github.com kept in memory. These stubs provide the signatures of built-in PHP functions, classes, and constants. Increasing this value uses more memory but can avoid re-parsing stub files. Set it to `0` for an unlimited cache.
L161: ### `cache.memberCacheKeysMax` cite50†# L162: 
L163: default: `2048`
L164: 
L165: Maximum number of classes whose reflected members (methods and properties, both native and including annotations) are kept in an in-memory LRU cache. When the limit is exceeded, the members of the least-recently-used class are evicted. Set it to `0` for an unlimited cache, which uses more memory on large codebases.
L166: ### `cache.resolvedLocalTypeAliasesCountMax` cite51†# L167: 
L168: default: `2048`
L169: 
L170: Maximum number of resolved local type aliases (`@phpstan-type` aliases defined in class PHPDocs) kept in an in-memory LRU cache. Because a resolved alias type transitively pins the class reflections it references, the least-recently-used entry is evicted once this limit is exceeded to keep memory usage in check. Set it to `0` for an unlimited cache.
L171: ## Analysed files cite8†# L172: 
L173: PHPStan accepts a list of files and directories on the command line:
L174: 
L175:     `vendor/bin/phpstan analyse -c src tests`
L176: 
L177: You can save some keystrokes each time you run PHPStan by moving the analysed paths to the config file:
L178: 
L179:     `parameters:
L180:     	paths:
L181:     		- src
L182:     		- tests`
L183: 
L184: Relative paths in the `paths` key are resolved based on the directory of the config file is in.
L185: If you provide analysed paths to PHPStan on the command line and in the config file at the same time, they are not merged. Only the paths on the command line will be used.
L186: 
L187: You should only analyse files with the code you’ve written yourself. There’s no need to analyse the `vendor` directory with 3rd party dependencies because it’s not in your power to fix all the mistakes made by the developers you don’t work with directly.
L188: Yes, PHPStan needs to know about all the classes, interfaces, traits, and functions your code uses, but that’s achieved through cite40†discovering symbols , not by including the files in the analysis.
L189: If your codebase contains some files that are broken on purpose (e. g. to test behaviour of your application on files with invalid PHP code), you can exclude them using the `excludePaths` key. Each entry is used as a pattern for the cite52†`fnmatch()`†www.php.net function.
L190: 
L191:     `parameters:
L192:     	excludePaths:
L193:     		- tests/*/data/*`
L194: 
L195: This is a shortcut for:
L196: 
L197:     `parameters:
L198:     	excludePaths:
L199:     	    analyseAndScan:
L200:     		    - tests/*/data/*`
L201: If your project’s directory structure mixes your own code (the one you want to analyse and fix bugs in) and third party code (which you’re using for cite40†discovering symbols , but don’t want to analyse), the file structure might look like this:
L202: 
L203:     `├── phpstan.neon
L204:     └── src
L205:         ├── foo.php
L206:         ├── ...
L207:         └── thirdparty
L208:             └── bar.php
L209:     `
L210: In this case, you want to analyse the whole `src` directory, but want to exclude `src/thirdparty` from analysing. This is how to configure PHPStan:
L211: 
L212:     `parameters:
L213:         excludePaths:
L214:             analyse:
L215:                 - src/thirdparty`
L216: Additionally, there might be a `src/broken` directory which contains files that you don’t want to analyse nor use for discovering symbols. You can modify the configuration to achieve that effect:
L217: 
L218:     `parameters:
L219:         excludePaths:
L220:             analyse:
L221:                 - src/thirdparty
L222:             analyseAndScan:
L223:                 - src/broken`
L224: By default, PHPStan analyses only files with the `.php` extension. To include other extensions, use the `fileExtensions` key:
L225: 
L226:     `parameters:
L227:     	fileExtensions:
L228:     		- php
L229:     		- module
L230:     		- inc`
L231: ## Rule level cite9†# L232: 
L233: Learn more about rule levels in the cite53†user guide .
L234: 
L235: Instead of using the CLI option `--level`, you can save some keystrokes each time you run PHPStan by moving the desired level to the config file:
L236: 
L237:     `parameters:
L238:     	level: 6`
L239: ## Custom ruleset cite10†# L240: 
L241: PHPStan requires you to specify a level to run which means it will choose the enforced rules for you. If you don’t want to follow the predefined rule levels and want to create your own ruleset, tell PHPStan to not require a level by setting `customRulesetUsed` to true:
L242: 
L243:     `parameters:
L244:     	customRulesetUsed: true`
L245: 
L246: You can then choose your own ruleset by copying parts of the cite54†level configuration files†github.com from PHPStan sources, or include your own custom rules.
L247: ## Bleeding edge cite11†# L248: 
L249: Bleeding edge offers a preview of the next major version. When you enable Bleeding edge in your configuration file, you will get new rules, behaviour, and bug fixes that will be enabled for everyone later when the next PHPStan’s major version is released.
L250: 
L251:     `includes:
L252:     	- phar://phpstan.phar/conf/bleedingEdge.neon`
L253: 
L254: cite55†Learn more about bleeding edge.
L255: ## Solving undefined variables cite12†# L256: 
L257: Learn more about solving undefined variables in cite56†Writing PHP Code .
L258: 
L259: Related config keys: cite56†`earlyTerminatingMethodCalls` , cite56†`earlyTerminatingFunctionCalls` .
L260: ## Universal object crates cite13†# L261: Classes without predefined structure are common in PHP applications. They are used as universal holders of data - any property can be set and read on them. Notable examples include `stdClass`, `SimpleXMLElement` (these are enabled by default), objects with results of database queries etc. Use `universalObjectCratesClasses` key to let PHPStan know which classes with these characteristics are used in your codebase:
L262: 
L263:     `parameters:
L264:     	universalObjectCratesClasses:
L265:     		- Dibi\Row
L266:     		- Ratchet\ConnectionInterface`
L267: See also cite57†object shape PHPDoc type for a better alternative that lets you describe types of properties of such objects.
L268: ## Constants cite14†# L269: 
L270: Learn more about letting PHPStan know about your global constants in cite40†the user guide .
L271: Sometimes your constants can have different values in different environments, like `DATABASE_ENGINE` that can have different values like `mysql` or `pgsql`. To let PHPStan know that the value of the constant can be different, and prevent errors like `Strict comparison using === between 'pgsql' and 'mysql' will always evaluate to false.`, add the constant name to `dynamicConstantNames` key:
L272: 
L273:     `parameters:
L274:     	dynamicConstantNames:
L275:     		- DATABASE_ENGINE
L276:     		- Foo::BAR_CONSTANT # class constants are also supported`
L277: In PHPStan 2.1.23 and later, it’s possible to explicitly set the constant type:
L278: 
L279:     `parameters:
L280:     	dynamicConstantNames:
L281:     		DATABASE_ENGINE: string|null
L282:     		Foo::BAR_CONSTANT: int|string|null`
L283: ## Stub files cite15†# L284: 
L285: Learn more about stub files in the cite58†user guide .
L286: 
L287: Related config key: cite58†`stubFiles` .
L288: 
L289: ## Stricter analysis cite16†# L290: 
L291: Existing outside of rule levels there are additional parameters affecting analysis result you can tune.
L292: ### `polluteScopeWithLoopInitialAssignments` cite59†# L293: 
L294: default: `true` (cite60†strict-rules†github.com sets it to `false`)
L295: 
L296: example: cite61†with `true` , cite62†with `false` L297: 
L298: When set to `false` it prevents reading variables set in `for` loop initial statement and `while` loop condition after the loop.
L299: ### `polluteScopeWithAlwaysIterableForeach` cite63†# L300: 
L301: default: `true` (cite60†strict-rules†github.com sets it to `false`)
L302: 
L303: example: cite64†with `true` , cite65†with `false` L304: 
L305: When set to `false` it prevents reading key and value variables set in foreach when iterating over a non-empty array.
L306: ### `polluteScopeWithBlock` cite66†# L307: 
L308: Available in PHPStan 2.0
L309: 
L310: default: `true` (cite60†strict-rules†github.com sets it to `false`)
L311: 
L312: example: cite67†with `true` , cite68†with `false` L313: 
L314: When set to `false` it prevents reading key and value variables set in a separate code block in `{...}`.
L315: ### `checkExplicitMixedMissingReturn` cite69†# L316: 
L317: default: `false` (cite60†strict-rules†github.com sets it to `true`)
L318: 
L319: example: cite70†with `false` , cite71†with `true` L320: 
L321: When set to `true`, it reports code paths with missing `return` statement in functions and methods with `@return mixed` PHPDoc.
L322: ### `checkFunctionNameCase` cite72†# L323: 
L324: default: `false` (cite60†strict-rules†github.com sets it to `true`)
L325: 
L326: example: cite73†with `false` , cite74†with `true` L327: 
L328: When set to `true`, it reports function and method calls with incorrect name case.
L329: 
L330: ### `checkInternalClassCaseSensitivity` cite75†# L331: 
L332: default: `false` (cite60†strict-rules†github.com sets it to `true`)
L333: 
L334: example: cite76†with `false` , cite77†with `true` L335: 
L336: When set to `true`, it reports references to built-in classes with incorrect name case.
L337: ### `reportMaybesInMethodSignatures` cite78†# L338: 
L339: default: `false` (cite60†strict-rules†github.com sets it to `true`)
L340: 
L341: example: cite79†with `false` , cite80†with `true` L342: 
L343: When set to `true`, it reports violations of parameter type contravariance and return type covariance. By default, PHPStan only reports completely incompatible types in signatures, cite81†see this example .
L344: ### `reportMaybesInPropertyPhpDocTypes` cite82†# L345: 
L346: default: `false` (cite60†strict-rules†github.com sets it to `true`)
L347: 
L348: example: cite83†with `false` , cite84†with `true` L349: 
L350: When set to `true`, it reports violations of property type invariance. By default, PHPStan only reports completely incompatible PHPDoc types, cite85†see this example .
L351: ### `reportStaticMethodSignatures` cite86†# L352: 
L353: default: `false` (cite60†strict-rules†github.com sets it to `true`)
L354: 
L355: example: cite87†with `false` , cite88†with `true` L356: 
L357: When set to `true`, it reports violations of parameter type contravariance and return type covariance in static methods.
L358: ### `checkTooWideReturnTypesInProtectedAndPublicMethods` cite89†# L359: 
L360: default: `false`
L361: 
L362: example: cite90†with `false` , cite91†with `true` L363: When set to `true`, it reports return typehints that could be narrowed down because some of the listed types are never returned from a public or protected method. For cite92†private methods PHPStan does this by default.
L364: 
L365:     `public function doFoo(): ?string
L366:     {
L367:     	// Method Foo::doFoo() never returns null so it can be removed from the return typehint.
L368:     	return 'str';
L369:     }`
L370: ### `checkTooWideParameterOutInProtectedAndPublicMethods` cite93†# L371: 
L372: Available in PHPStan 2.1.23
L373: 
L374: default: `false`
L375: 
L376: example: cite94†with `false` , cite95†with `true` --------------------------------------------------------------------------------
GitHub - phpstan/phpstan-strict-rules: Extra strict and opinionated rules for PHPStan · GitHub (https://github.com/phpstan/phpstan-strict-rules)
citeturn1view2 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://github.com/phpstan/phpstan-strict-rules","lineno":null}); Total lines: 358
--------------------------------------------------------------------------------
Type Coverage | Pest - The elegant PHP Testing Framework (https://pestphp.com/docs/type-coverage)
citeturn1view3 [wordlim: 200] Crawled: yesterday; Content type: text/html; Source: open({"ref_id":"https://pestphp.com/docs/type-coverage","lineno":null}); Total lines: 164
--------------------------------------------------------------------------------
GitHub - infection/infection: PHP Mutation Testing library · GitHub (https://github.com/infection/infection)
citeturn1view4 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://github.com/infection/infection","lineno":null}); Total lines: 332
--------------------------------------------------------------------------------
Command Line Options | Infection (https://infection.github.io/guide/command-line-options.html)
citeturn1view5 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://infection.github.io/guide/command-line-options.html","lineno":null}); Total lines: 625
--------------------------------------------------------------------------------
GitHub - Roave/BackwardCompatibilityCheck: :ab: Tool to compare two revisions of a class API to check for BC breaks · GitHub (https://github.com/Roave/BackwardCompatibilityCheck)
citeturn1view6 [wordlim: 200] Crawled: yesterday; Content type: text/html; Source: open({"ref_id":"https://github.com/Roave/BackwardCompatibilityCheck","lineno":null}); Total lines: 320
--------------------------------------------------------------------------------
Set Lists | Rector Documentation (https://getrector.com/documentation/set-lists)
citeturn1view7 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://getrector.com/documentation/set-lists","lineno":null}); Total lines: 163
--------------------------------------------------------------------------------
Monorepos & Workspaces | Knip (https://knip.dev/features/monorepos-and-workspaces)
citeturn1view8 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://knip.dev/features/monorepos-and-workspaces","lineno":null}); Total lines: 247
--------------------------------------------------------------------------------
Configuring Vitest | Vitest (https://v2.vitest.dev/config/)
citeturn1view9 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://v2.vitest.dev/config/","lineno":null}); Total lines: 2320


