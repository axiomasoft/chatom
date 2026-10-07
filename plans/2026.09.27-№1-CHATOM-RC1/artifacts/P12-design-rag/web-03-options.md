# Primary options verification

Date: 2026-10-07T08:22:42.361Z
Tool: web.run
Query: Primary CLI/config options and export handling

Exact response:

Internal Error ()
citeturn2view0 [wordlim: 200] Source: open({"ref_id":"https://knip.dev/guides/handling-exports","lineno":null}); Total lines: 1
--------------------------------------------------------------------------------
Shared Configs | typescript-eslint (https://typescript-eslint.io/users/configs/)
citeturn2view1 [wordlim: 200] Crawled: today; Content type: text/html; Source: open({"ref_id":"https://typescript-eslint.io/users/configs/","lineno":null}); Total lines: 741
--------------------------------------------------------------------------------
Command Line Options | Infection (https://infection.github.io/guide/command-line-options.html)
citeturn2view2 [wordlim: 200] Crawled: today; Content type: text/html; Source: find({"ref_id":"turn1view5","pattern":"git-diff"}); Total lines: 625
L146: With this option it’s possible to reuse already generated coverage in Infection.
L147: 
L148: For `PHPUnit` and `Codeception`:
L149: 
L150:   * Infection requires both the`xml` and `junit` reports to work
L151:   * If `build/coverage` path is provided, it should contain `coverage-xml` folder and `junit.xml` file
L152:     * `build/coverage/coverage-xml/*`
L153:     * `build/coverage/junit.xml`
L154: 
L155: For `PhpSpec`:
L156: 
L157:   * Infection requires the `xml` report to work
L158:   * If `build/coverage` path is provided, it should contain `phpspec-coverage-xml` folder
L159: Example:
L160: 
L161: shell
L162: 
L163:     `# collect coverage
L164:     vendor/bin/phpunit --coverage-xml=build/coverage/coverage-xml --log-junit=build/coverage/junit.xml
L165: 
L166:     # use coverage
L167:     infection.phar --coverage=build/coverage`
L168: ### `--git-diff-filter` cite39†​ L169: 
L170: Allows filtering files to mutate by using `git diff` with `--diff-filter` option. Sensible values are: `AM` - added and modified files. `A` - only added files.
L171: 
L172: Best to be used during pull request builds on CI, e.g. with GitHub Actions, Travis CI and so on.
L173: 
L174: Usage:
L175: 
L176: shell
L177: 
L178:     `# this is needed on GitHub Actions to fetch the base branch to make a diff
L179:     git fetch --depth=1 origin $GITHUB_BASE_REF
L180: 
L181:     infection.phar --git-diff-filter=A`
L182: This command will mutate only those files that were added in the Pull Request. The diff is done between the current branch and a common ancestor of it and the base branch. If there is no common ancestor available, perhaps because your CI server used a shallow checkout, or you have unrelated branches, infection will use a direct diff between branches as a fallback.
L183: 
L184: > It’s possible to configure the base branch, see cite40†`--git-diff-base` option
L185: > It’s possible to mutate only touched lines, see cite41†`--git-diff-lines` option
L186: 
L187: You can check the result of the filter applied by using `infection config:list-sources` and/or debug the
L188: git values used by using the infection git commands. They can be listed with `infection list git`.
L189: ### `--git-diff-base` cite40†​ L190: 
L191: Supposed to be used only with cite39†`--git-diff-filter` option. Configures the base branch for `git diff` command.
L192: 
L193: Usage:
L194: 
L195: shell
L196: 
L197:     `# this is needed on GitHub Actions to fetch the base branch to make a diff
L198:     git fetch --depth=1 origin $GITHUB_BASE_REF
L199: 
L200:     infection.phar --git-diff-base=origin/$GITHUB_BASE_REF --git-diff-filter=AM`
L201: You can check the result of the filter applied by using `infection config:list-sources` and/or debug the
L202: git values used by using the infection git commands. They can be listed with `infection list git`.
L203: ### `--git-diff-lines` cite41†​ L204: 
L205: Allows mutating only touched lines of code. Under the hood, this option mutates only added and changed files, comparing your current branch with `master` branch by default.
L206: 
L207: Base branch can be changed by using `--git-diff-base=main` option. In this case, your current branch will be compared with `main` branch.
L208: Useful to check how your changes impacts MSI in a feature branch. Useful for those who do not want / can’t write tests for the whole touched legacy file, but wants to cover their own changes (only modified lines).
L209: 
L210: Can significantly improve performance since fewer Mutants are generated in comparison to using `--git-diff-filter=AM` or mutating all files.
L211: You can check the result of the filter applied by using `infection config:list-sources` and/or debug the
L212: git values used by using the infection git commands. They can be listed with `infection list git`.
L213: ### `--map-source-class-to-test` cite42†​ L214: 
L215: > Meant to be used together with `--git-diff-lines` / `--git-diff-filter` / `--filter`
L216: 
L217: This option can dramatically decrease the time needed for “Initial Tests Run” stage.
L218: If project has `N` tests files and we run Infection with, for example, `infection --git-diff-lines` and only 1 file `Foo.php` is updated/added in a Pull Request - it doesn’t make sense to run all the `N` tests to generate code coverage if we know that only 1 file of `N` covers the source code file - `FooTest.php`.
L219: 
L220: In practice, `PHPUnit` even has different methods that help define which test file covers which class:
L221:   * cite43†`requireCoverageMetadata`†docs.phpunit.de configuration attribute
L222:   * cite44†`#[CoversClass(...)]`†docs.phpunit.de attribute
L223: 
L224: In the example above, Infection would run only `FooTest.php` to generate coverage for `Foo.php`.
L225: 
L226: Without this option, Infection will attempt to run all the project’s tests, as it doesn’t know which tests cover `Foo.php`.
L227: Currently, `--map-source-class-to-test` supports the only one strategy of mapping source class to test file: by adding `*Test` postfix to a file name. If source class is named `Foo`, Infection will try to run `FooTest`.
L228: 
L229: Under the hood, it builds a regex for `--filter` option: `--filter='FooTest|BarTest'`.
L230: ### `--id` cite45†​ L231: 
L232: Available in Infection 0.30.0+
L233: 
L234: Run only one Mutant by its ID. Can be used multiple times. If source code is changed, this value can be invalidated. Pass all previous options with this one.
L235: 
L236: Example of usage: you completed a feature and wrote tests, then you run
L237: 
L238: shell
L239: 
L240:     `infection --git-diff-lines`
L241: 
L242: to get all mutations for the new and changed lines. But if there are too many mutations, it can be more convenient to focus on just 1 mutant at a time.
L243: Imagine you want to work on this Mutant:
L244: 
L245: diff
L246: 
L247:     `11) src/SourceClass.php:9    [M] Minus [ID] 6fa7eadad5b9fd1a72e4d80c83a61cc3
L248: 
L249:     @@ @@
L250:      {
L251:     -    public function hello(): string
L252:     +    protected function hello(): string
L253:          {
L254:              return 'hello';
L255:          }
L256:      }`
L257: 
L258: So you copy `6fa7eadad5b9fd1a72e4d80c83a61cc3` value and run the same command as previously, just adding `--id=6fa7eadad5b9fd1a72e4d80c83a61cc3`:
L259: shell
L260: 
L261:     `infection --git-diff-lines --id=6fa7eadad5b9fd1a72e4d80c83a61cc3`
L262: 
L263: With this, Infection will only produce one mutant, and you can update your tests and re-run this command to check if it’s killed or still not.
L264: ### `--logger-github` cite46†​ L265: 
L266: Supposed to be used only with GitHub Actions. This logger prints GitHub Annotation warnings for escaped Mutants right in the Pull Request.
L267: 
L268: Use `--logger-github=true` to force-enable or `--logger-github=false` to force-disable it.
L269: 
L270: Note that the GitHub Actions environment is automatically detected and this switch isn’t actually necessary when executed there.
L271: 
L272: cite47†Image: GitHub Annotation Escaped Mutant L273: 
L274: Usage:
L275: shell
L276: 
L277:     `# this is needed on GitHub Actions to fetch the base branch to make a diff
L278:     git fetch --depth=1 origin $GITHUB_BASE_REF
L279: 
L280:     infection.phar --logger-github --git-diff-filter=A`
L281: 
L282: Here is cite48†a real example†github.com how Infection uses it itself.
L283: 
L284: > Note: Infection automatically detects `GITHUB_WORKSPACE` environment variable for report linking.
L285: ### `--logger-gitlab` cite49†​ L286: 
L287: This option is used to provide a path to the generated GitLab (Code Climate) Code Quality Report:
L288: 
L289: shell
L290: 
L291:     `infection.phar --logger-gitlab='gitlab-coverage.json'`
L292: 
L293: After Infection completes its job, the `gitlab-coverage.json` file will be generated. This file can than be included as a `codequality` report artifact.
L294: Takes precedence over `logger.gitlab` setting inside `infection.json5` file. If you want to always generate the GitLab Coverage report it’s better to configure it inside `infection.json5`, see cite11†here .
L295: 
L296: > See cite50†this sample repository†gitlab.com as an example of how to configure Code Quality with Infection
L297: 
L298: This is how it works on PR main page:
L299: 
L300: cite51†Image: GitHub Annotation Escaped Mutant L301: 
L302: This is how it works on diff view:
L303: 
L304: cite52†Image: GitHub Annotation Escaped Mutant L305: > Note that “See findings in merge request diff view” is cite53†not available†docs.gitlab.com on free tier
L306: 
L307: > Note: Infection automatically detects `CI_PROJECT_DIR` environment variable for report linking.
L308: ### `--logger-project-root-directory` cite54†​ L309: 
L310: While generating GitHub and GitLab reports, Infection need to replace some links to their correct path according to your
L311: repository. To do so, it will auto-detect `GITHUB_WORKSPACE` GitHub environment variable, and `CI_PROJECT_DIR` GitLab
L312: environment variable as project root directory.
L313: If this auto-detection does not fit your needs (for instance, while using custom Docker image and custom project path in
L419: ### `--max-timeouts` cite69†​ L420: 
L421: Fails the build if the number of timed-out mutants exceeds the specified threshold. This is a hard limit that does not affect MSI calculation.
L422: 
L423: shell
L424: 
L425:     `# Fail if any timeouts occur (strict mode for PRs)
L426:     infection --git-diff-lines --max-timeouts=0
L427: 
L428:     # Allow some timeouts but set a ceiling
L429:     infection --max-timeouts=10
L430: 
L431:     # Combined: strict MSI + hard ceiling
L432:     infection --with-timeouts --max-timeouts=5 --min-msi=75`
--------------------------------------------------------------------------------
Command Line Options | Infection (https://infection.github.io/guide/command-line-options.html)
citeturn2view3 [wordlim: 200] Crawled: today; Content type: text/html; Source: find({"ref_id":"turn1view5","pattern":"pest"}); Total lines: 625
No matching text found for "pest"--------------------------------------------------------------------------------
Configuring Vitest | Vitest (https://v2.vitest.dev/config/)
citeturn2view4 [wordlim: 200] Crawled: today; Content type: text/html; Source: find({"ref_id":"turn1view9","pattern":"coverage.thresholds"}); Total lines: 2320
L1235: #### coverage.excludeAfterRemap 2.1.0+ cite158†​ L1236: 
L1237:   * Type: `boolean`
L1238:   * Default: `false`
L1239:   * Available for providers: `'v8' | 'istanbul'`
L1240:   * CLI: `--coverage.excludeAfterRemap`, `--coverage.excludeAfterRemap=false`
L1241: 
L1242: Apply exclusions again after coverage has been remapped to original sources. This is useful when your source files are transpiled and may contain source maps of non-source files.
L1243: Use this option when you are seeing files that show up in report even if they match your `coverage.exclude` patterns.
L1244: #### coverage.skipFull cite159†​ L1245: 
L1246:   * Type: `boolean`
L1247:   * Default: `false`
L1248:   * Available for providers: `'v8' | 'istanbul'`
L1249:   * CLI: `--coverage.skipFull`, `--coverage.skipFull=false`
L1250: 
L1251: Do not show files with 100% statement, branch, and function coverage.
L1252: 
L1253: #### coverage.thresholds cite160†​ L1254: 
L1255: Options for coverage thresholds
L1256: ##### coverage.thresholds.lines cite161†​ L1257: 
L1258:   * Type: `number`
L1259:   * Available for providers: `'v8' | 'istanbul'`
L1260:   * CLI: `--coverage.thresholds.lines=<number>`
L1261: 
L1262: Global threshold for lines. See cite162†istanbul documentation†github.com for more information.
L1263: ##### coverage.thresholds.functions cite163†​ L1264: 
L1265:   * Type: `number`
L1266:   * Available for providers: `'v8' | 'istanbul'`
L1267:   * CLI: `--coverage.thresholds.functions=<number>`
L1268: 
L1269: Global threshold for functions. See cite162†istanbul documentation†github.com for more information.
L1270: ##### coverage.thresholds.branches cite164†​ L1271: 
L1272:   * Type: `number`
L1273:   * Available for providers: `'v8' | 'istanbul'`
L1274:   * CLI: `--coverage.thresholds.branches=<number>`
L1275: 
L1276: Global threshold for branches. See cite162†istanbul documentation†github.com for more information.
L1277: ##### coverage.thresholds.statements cite165†​ L1278: 
L1279:   * Type: `number`
L1280:   * Available for providers: `'v8' | 'istanbul'`
L1281:   * CLI: `--coverage.thresholds.statements=<number>`
L1282: 
L1283: Global threshold for statements. See cite162†istanbul documentation†github.com for more information.
L1284: 
L1285: ##### coverage.thresholds.perFile cite166†​ L1286: 
L1287:   * Type: `boolean`
L1288:   * Default: `false`
L1289:   * Available for providers: `'v8' | 'istanbul'`
L1290:   * CLI: `--coverage.thresholds.perFile`, `--coverage.thresholds.perFile=false`
L1291: 
L1292: Check thresholds per file.
L1293: ##### coverage.thresholds.autoUpdate cite167†​ L1294: 
L1295:   * Type: `boolean`
L1296:   * Default: `false`
L1297:   * Available for providers: `'v8' | 'istanbul'`
L1298:   * CLI: `--coverage.thresholds.autoUpdate=<boolean>`
L1299: 
L1300: Update all threshold values `lines`, `functions`, `branches` and `statements` to configuration file when current coverage is above the configured thresholds. This option helps to maintain thresholds when coverage is improved.
L1301: ##### coverage.thresholds.100 cite168†​ L1302: 
L1303:   * Type: `boolean`
L1304:   * Default: `false`
L1305:   * Available for providers: `'v8' | 'istanbul'`
L1306:   * CLI: `--coverage.thresholds.100`, `--coverage.thresholds.100=false`
L1307: 
L1308: Sets global thresholds to 100. Shortcut for `--coverage.thresholds.lines 100 --coverage.thresholds.functions 100 --coverage.thresholds.branches 100 --coverage.thresholds.statements 100`.
L1309: ##### coverage.thresholds[glob-pattern] cite169†​ L1310: 
L1311:   * Type: `{ statements?: number functions?: number branches?: number lines?: number }`
L1312:   * Default: `undefined`
L1313:   * Available for providers: `'v8' | 'istanbul'`
L1314: 
L1315: Sets thresholds for files matching the glob pattern.
L1316: 
L1317: NOTE
L1318: 
L1319: Vitest counts all files, including those covered by glob-patterns, into the global coverage thresholds. This is different from Jest behavior.
L1320: ts
L1321: 
L1322:     `{
L1323:       coverage: {
L1324:         thresholds: {
L1325:           // Thresholds for all files
L1326:           functions: 95,
L1327:           branches: 70,
L1328: 
L1329:           // Thresholds for matching glob pattern
L1330:           'src/utils/**.ts': {
L1331:             statements: 95,
L1332:             functions: 90,
L1333:             branches: 85,
L1334:             lines: 80,
L1335:           },
L1336: 
L1337:           // Files matching this pattern will only have lines thresholds set.
L1338:           // Global thresholds are not inherited.
L1339:           '**/math.ts': {
L1340:             lines: 100,
L1341:           }
L1342:         }
L1343:       }
L1344:     }`
L1345: ##### coverage.thresholds[glob-pattern].100 2.1.0+ cite170†​ L1346: 
L1347:   * Type: `boolean`
L1348:   * Default: `false`
L1349:   * Available for providers: `'v8' | 'istanbul'`
L1350: 
L1351: Sets thresholds to 100 for files matching the glob pattern.
L1352: ts
L1353: 
L1354:     `{
L1355:       coverage: {
L1356:         thresholds: {
L1357:           // Thresholds for all files
L1358:           functions: 95,
L1359:           branches: 70,
L1360: 
L1361:           // Thresholds for matching glob pattern
L1362:           'src/utils/**.ts': { 100: true },
L1363:           '**/math.ts': { 100: true }
L1364:         }
L1365:       }
L1366:     }`
L1367: #### coverage.ignoreEmptyLines cite171†​ L1368: 
L1369:   * Type: `boolean`
L1370:   * Default: `true` (`false` in v1)
L1371:   * Available for providers: `'v8'`
L1372:   * CLI: `--coverage.ignoreEmptyLines=<boolean>`
L1373: 
L1374: Ignore empty lines, comments and other non-runtime code, e.g. Typescript types.
L1375: 
L1376: This option works only if the used compiler removes comments and other non-runtime code from the transpiled code. By default Vite uses ESBuild which removes comments and Typescript types from `.ts`, `.tsx` and `.jsx` files.
L1377: If you want to apply ESBuild to other files as well, define them in cite172†`esbuild` options†vitejs.dev :
L1378: ts
L1379: 
L1380:     `import { defineConfig } from 'vitest/config'
L1381: 
L1382:     export default defineConfig({
L1383:       esbuild: {
L1384:         // Transpile all files with ESBuild to remove comments from code coverage.
L1385:         // Required for `test.coverage.ignoreEmptyLines` to work:
L1386:         include: ['**/*.js', '**/*.jsx', '**/*.mjs', '**/*.ts', '**/*.tsx'],
L1387:       },
L1388:       test: {
L1389:         coverage: {
L1390:           provider: 'v8',
L1391:           ignoreEmptyLines: true,
L1392:         },
L1393:       },
L1394:     })`
L1395: #### coverage.ignoreClassMethods cite173†​ L1396: 
L1397:   * Type: `string[]`
L1398:   * Default: `[]`
L1399:   * Available for providers: `'istanbul'`
L1400:   * CLI: `--coverage.ignoreClassMethods=<method>`
L1401: 
L1402: Set to array of class method names to ignore for coverage. See cite174†istanbul documentation†github.com for more information.
L1403: #### coverage.watermarks cite175†​ L1404: 
L1405:   * Type:
L1406: 
L1407: ts
L1408: 
L1409:     `{
L1410:       statements?: [number, number],
L1411:       functions?: [number, number],
L1412:       branches?: [number, number],
L1413:       lines?: [number, number]
L1414:     }`
L1415: 
L1416:   * Default:
L1417: 
L1418: ts
L1419: 
L1420:     `{
L1421:       statements: [50, 80],
L1422:       functions: [50, 80],
L1423:       branches: [50, 80],
L1424:       lines: [50, 80]
L1425:     }`
L1426: 
L1427:   * Available for providers: `'v8' | 'istanbul'`
L1428:   * CLI: `--coverage.watermarks.statements=50,80`, `--coverage.watermarks.branches=50,80`
L1429: Watermarks for statements, lines, branches and functions. See cite176†istanbul documentation†github.com for more information.
L1430: #### coverage.processingConcurrency cite177†​ L1431: 
L1432:   * Type: `boolean`
L1433:   * Default: `Math.min(20, os.availableParallelism?.() ?? os.cpus().length)`
L1434:   * Available for providers: `'v8' | 'istanbul'`
L1435:   * CLI: `--coverage.processingConcurrency=<number>`
L1436: 
L1437: Concurrency limit used when processing the coverage results.
--------------------------------------------------------------------------------
Monorepos & Workspaces | Knip (https://knip.dev/features/monorepos-and-workspaces)
citeturn2view5 [wordlim: 200] Crawled: today; Content type: text/html; Source: find({"ref_id":"turn1view8","pattern":"entry"}); Total lines: 247
L51:     * cite35†Rules & Filters L52:     * cite36†JSDoc & TSDoc Tags L53:     * cite37†Reporters & Preprocessors L54:     * cite38†Plugins (191) L55:     * cite39†Features L56:     * cite40†Comparison & Migration L57:     * cite41†Playground L58:   * Contributing
L59:     * cite42†Contributing to Knip L60:     * cite43†Issue Reproduction L61:     * Writing A Plugin
L62:       * cite44†Writing A Plugin L63:       * cite45†Inputs L64:       * cite46†Argument Parsing L65: cite1†Blog L66: 
L67: Select theme[Select]
L68: 
L69: On this page
L70: 
L71:   * cite47†Overview L72:   * cite48†Configuration L73:   * cite49†Workspaces L74:   * cite50†Additional workspaces L75:   * cite51†Source mapping L76:   * cite52†Additional options L77:   * cite53†Filter workspaces L78: ## On this page
L79: 
L80:   * cite47†Overview L81:   * cite48†Configuration L82:   * cite49†Workspaces L83:   * cite50†Additional workspaces L84:   * cite51†Source mapping L85:   * cite52†Additional options L86:   * cite53†Filter workspaces L87: 
L88: # Monorepos & Workspaces
L89: 
L90: Workspaces are handled out-of-the-box by Knip.
L91: 
L92: Workspaces are sometimes also referred to as package-based monorepos, or as packages in a monorepo. Knip uses the term workspace exclusively to indicate a directory that has a `package.json`.
L93: ## Configuration
L94: 
L95: cite48†Section titled “Configuration” L96: 
L97: Here’s example configuration with custom `entry` and `project` patterns:
L98: knip.json
L99: 
L100:     `
L101: 
L102:     {
L103: 
L104:       "workspaces": {
L105: 
L106:         ".": {
L107: 
L108:           "entry": "scripts/*.js",
L109: 
L110:           "project": "scripts/**/*.js"
L111: 
L112:         },
L113: 
L114:         "packages/*": {
L115: 
L116:           "entry": "{index,cli}.ts",
L117: 
L118:           "project": "**/*.ts"
L119: 
L120:         },
L121: 
L122:         "packages/cli": {
L123: 
L124:           "entry": "bin/cli.js"
L125: 
L126:         }
L127: 
L128:       }
L129: 
L130:     }
L131: 
L132:     `
L133: 
L134: Tip
L135: Run Knip without any configuration to see if and where custom `entry` and/or `project` files are necessary per workspace.
L136: 
L137: Each workspace has the same cite54†default configuration .
L138: 
L139: The root workspace is named `"."` under `workspaces` (like in the example above).
L140: 
L141: Caution
L142: 
L143: In a project with workspaces, the `entry` and `project` options at the root level are ignored. Use the workspace named `"."` for those (like in the example above).
L144: ## Workspaces
L145: 
L146: cite49†Section titled “Workspaces” L147: 
L148: Knip reads workspaces from four possible locations:
L149: 
L150:   1. The `workspaces` array in `package.json` (npm, Bun, Yarn, Lerna)
L151:   2. The `packages` array in `pnpm-workspace.yaml` (pnpm)
L152:   3. The `workspaces.packages` array in `package.json` (legacy)
L153:   4. The `workspaces` object in Knip configuration
L154: 
L155: The `workspaces` in Knip configuration (4) not already defined in the root `package.json` or `pnpm-workspace.yaml` (1, 2, 3) are added to the analysis.
L156: 
L157: Caution
L158: A workspace must have a `package.json` file.
L159: 
L160: For projects with only a root `package.json`, please see cite19†integrated monorepos .
L161: ## Additional workspaces
L162: 
L163: cite50†Section titled “Additional workspaces” L164: 
L165: If a workspace is not configured as such in `package.json#workspaces` (or `pnpm-workspace.yaml`) it can be added to the Knip configuration manually. Add their path to the `workspaces` configuration object the same way as `"packages/cli": {}` in the example above.
L166: 
L167: ## Source mapping
L168: 
L169: cite51†Section titled “Source mapping” L170: 
L171: See cite14†Source Mapping .
L172: ## Additional options
L173: 
L174: cite52†Section titled “Additional options” L175: 
L176: The following options are available inside workspace configurations:
L177: 
L178:   * cite55†ignore L179:   * cite56†ignoreBinaries L180:   * cite57†ignoreDependencies L181:   * cite58†ignoreIssues L182:   * cite59†ignoreMembers L183:   * cite60†ignoreUnresolved L184:   * cite61†includeEntryExports L185: 
L186: cite62†Plugins can be configured separately per workspace.
L187: 
L188: Use `--debug` for verbose output and see the workspaces Knip includes, their configurations, enabled plugins, glob options and resolved files.
--------------------------------------------------------------------------------
GitHub - Roave/BackwardCompatibilityCheck: :ab: Tool to compare two revisions of a class API to check for BC breaks · GitHub (https://github.com/Roave/BackwardCompatibilityCheck)
citeturn2view6 [wordlim: 200] Crawled: today; Content type: text/html; Source: find({"ref_id":"turn1view6","pattern":"Configuration"}); Total lines: 361
L271: `.github/workflows/main.yml`:
L272: 
L273:     on: [push]
L274:     name: Test
L275:     jobs:
L276:       roave-backwards-compatibility-check:
L277:         name: Roave Backwards Compatibility Check
L278:         runs-on: ubuntu-latest
L279:         steps:
L280:           - uses: actions/checkout@v2
L281:             with:
L282:               fetch-depth: 0
L283:           - name: "Check for BC breaks"
L284:             uses: docker://nyholm/roave-bc-check-ga
L285: ### Running manually
L286: 
L287: To generate additional documentation for changelogs:
L288: 
L289:     vendor/bin/roave-backward-compatibility-check --format=markdown > results.md
L290: 
L291: ### GitHub Actions
L292: 
L293: When running in GitHub Actions, it is endorsed to use the `--format=github-actions` output format:
L294: 
L295:     vendor/bin/roave-backward-compatibility-check --format=github-actions
L296: 
L297: ### Documentation
L298: 
L299: If you need further guidance:
L300: 
L301:     vendor/bin/roave-backward-compatibility-check --help
L302: ## Configuration
L303: 
L304: The file `.roave-backward-compatibility-check.xml` is read from the current working directory (when it exists) and sets configuration for the command.
L305: 
L306: It's expected to be an XML file that follows our cite103†schema :
L307: Example:
L308: 
L309:     <?xml version="1.0" encoding="UTF-8" ?>
L310:     <roave-bc-check
L311:         xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
L312:         xsi:noNamespaceSchemaLocation="vendor/roave/backward-compatibility-check/Resources/schema.xsd">
L313:         <baseline>
L314:             <ignored-regex>#\[BC\] CHANGED: The parameter \$a of TestArtifact\\TheClass\#method\(\)#</ignored-regex>
L315:             <ignored-regex>#\[BC\] CHANGED: The parameter \$b of TestArtifact\\TheClass\#method2\(\)#</ignored-regex>
L316:         </baseline>
L317:     </roave-bc-check>
L318: ## About
L319: 
L320: 🆎 Tool to compare two revisions of a class API to check for BC breaks
L321: 
L322: ### Topics
L323: 
L324: cite70†backward-compatibility cite71†bc cite72†reflection cite73†static-analysis L325: 
L326: ### Resources
L327: 
L328: cite74†Readme L329: 
L330: cite75†MIT license L331: 
L332: cite76†Activity L333: 
L334: cite77†Custom properties L335: 
L336: ### Stars
L337: 
L338: 603 stars
L339: 
L340: ### Watchers
L341: 
L342: 9 watching
L343: 
L344: ### Forks
L345: 
L346: cite78†67 forks L347: 
L348: cite79†Report repository L349: 
L350: ## Releases
L351: 
L352: ## Packages
L353: 
L354: ## Used by
L355: 
L356: ## Contributors
L357: 
L358: ## Languages
L359: 
L360: You can’t perform that action at this time.


