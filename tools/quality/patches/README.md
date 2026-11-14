# Larastan instance forwarding

Two source patches qualify the supported Larastan layouts without narrowing the root
`^3.12` dependency constraint:

| Patch | Qualified source |
| --- | --- |
| `larastan-instance-methods.patch` | Original Larastan 3.12.2 layout; also checked on 3.13.0 |
| `larastan-instance-methods-3.15.patch` | Larastan 3.15.0, with its updated generic builder/model return types |

`EloquentBuilderMethodReflection::isStatic()` otherwise returns true for instance calls
forwarded by Eloquent's builder, including query-builder methods and local scopes.
PHPStan strict rules then report valid calls as `staticMethod.dynamicCall`.

The patches mark only reflections produced by `EloquentBuilderForwardsCallsExtension`
as instance methods. Model forwarding through `Model::__callStatic` receives a separate
static reflection. Native methods and macros retain their existing reflections and
signatures. The 3.15 patch preserves upstream's `returnModelType`/`returnType` calculations
and copies the forwarded-query marker when it creates the static model reflection.

Root Composer install/update runs `scripts/patch-analysis.sh`. The script selects an
applicable qualified patch or accepts an already applied one. If neither source layout
matches, installation fails with a qualification message; it does not partially patch
files or suppress a diagnostic. This tooling does not change product dependencies,
rules, baselines or source exclusions.

After a Larastan upgrade, qualify or remove the patch with PHP 8.4 or later:

```bash
bash scripts/patch-analysis.sh
php8.4 vendor/bin/pest tests/Unit/Quality/LarastanInstanceMethodsTest.php
```

The real PHPStan positive control accepts instance chains, scopes, soft deletes, static
model forwarding and the model return types. The negative control must still report
exactly the native static method called on a builder instance, incorrect scope arguments,
missing method and incorrect model return type diagnostics. A disposable source copy
also proves clean application, idempotence and refusal of an unexpected patch context.

The installer was exercised against actual 3.13.0 and 3.15.0 source during acceptance,
including restoration to clean source and a second identical install. The original
3.12.2 patch remains unchanged. Fresh 3.15.0 is qualified by both PHPStan controls;
later upstream source changes still require rechecking those controls.
