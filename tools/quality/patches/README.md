# Larastan instance forwarding

One source patch, `larastan-instance-methods.patch`, qualifies the Larastan 3.15 layout
(with its generic builder/model return types). The root constraint is `^3.15`; the
earlier 3.12/3.13 layout patch was removed with that constraint, since no supported
install resolves an older Larastan.

`EloquentBuilderMethodReflection::isStatic()` otherwise returns true for instance calls
forwarded by Eloquent's builder, including query-builder methods and local scopes.
PHPStan strict rules then report valid calls as `staticMethod.dynamicCall`.

The patch marks only reflections produced by `EloquentBuilderForwardsCallsExtension`
as instance methods. Model forwarding through `Model::__callStatic` receives a separate
static reflection. Native methods and macros retain their existing reflections and
signatures. The patch preserves upstream's `returnModelType`/`returnType` calculations
and copies the forwarded-query marker when it creates the static model reflection.

Root Composer install/update runs `scripts/patch-analysis.sh`. The script applies the
qualified patch or accepts an already applied one. If neither source layout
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

The installer was exercised against actual 3.15.0 source, including restoration to clean
source and a second identical install; upstream 3.15.0 does not include the fix, so the
patch is still required. Fresh 3.15.0 is qualified by both PHPStan controls; later
upstream source changes still require rechecking those controls.
