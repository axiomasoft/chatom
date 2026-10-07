# Larastan instance forwarding

`larastan-instance-methods.patch` repairs Larastan 3.12.2's method reflection at
its source. `EloquentBuilderMethodReflection::isStatic()` otherwise returns true
for instance calls forwarded by Eloquent's builder, including query-builder
methods and local scopes. PHPStan strict rules then report those valid calls as
`staticMethod.dynamicCall`.

The patch marks only reflections produced by
`EloquentBuilderForwardsCallsExtension` as instance methods. Model forwarding
through `Model::__callStatic` receives a separate static reflection. Native
methods and macros keep their existing reflections, parameters and return types.

Root Composer install/update runs `scripts/patch-analysis.sh`. The script accepts
only a clean applicable patch or the already applied patch; changed upstream
source fails. No product package depends on this tooling, and no rule, baseline,
source exclusion or diagnostic ignore is added.

After a Larastan upgrade, qualify or remove the patch with:

```bash
php8.4 vendor/bin/pest tests/Unit/Quality/LarastanInstanceMethodsTest.php
```

The control accepts instance chains, scopes, soft deletes and static model
forwarding. It rejects a native static method called on a builder instance,
incorrect scope arguments, missing methods and incorrect model return types.
