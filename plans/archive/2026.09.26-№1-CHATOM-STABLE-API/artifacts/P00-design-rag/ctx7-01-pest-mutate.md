# ctx7-01 — context7 query-docs, 2026-09-26

**Library:** `/pestphp/docs` (resolve-library-id для Infection → `/infection/infection`; запрос «testFramework pest» по нему вернул: «No documentation in "/infection/infection" matched this query»)

**Query:** mutation testing CLI options --mutate --everything --covered-only --path --min --parallel

**Answer (verbatim, выдержка релевантных блоков):**

### Mutation Testing CLI Commands
Source: https://github.com/pestphp/docs/blob/5.x/cli-api-reference.md

`pest --mutate [options]`
- `--parallel` - Run mutation testing in parallel.
- `--min` - Set the minimum required mutation score; fails if not met.
- `--id` - Run only the mutation with the specified ID (e.g., --id=ecb35ab30ffd3491).
- `--covered-only` - Only generate mutations for classes covered by tests.
- `--bail` - Stop execution upon the first untested or uncovered mutation.
- `--class` - Generate mutations for specific classes (e.g., --class=App\\Models).
- `--ignore` - Ignore specific classes (e.g., --ignore=App\\Http\\Requests).
- `--clear-cache` - Clear the mutation cache.
- `--no-cache` - Clear the mutation cache.
- `--ignore-min-score-on-zero-mutations` - Ignore minimum score requirements when no mutations exist.
- `--everything` - Generate mutations for all classes, regardless of test coverage.
- `--profile` - Output the top ten slowest mutations to standard output.
- `--retry` - Run untested or uncovered mutations first and stop on the first error or failure.
- `--stop-on-uncovered` - Stop execution upon the first uncovered mutation.
- `--stop-on-untested` - Stop execution upon the first untested mutation.

### Run mutations on all classes
Source: https://github.com/pestphp/docs/blob/5.x/mutation-testing.md

```bash
./vendor/bin/pest --mutate --everything --parallel --covered-only
```

The --everything flag forces mutation generation for all project classes, bypassing standard coverage checks. Because this is resource-intensive, it is recommended to use it in conjunction with --covered-only and --parallel to optimize performance.
