# P12 design research captures

2026-10-07. Perplexity returned “No answer found. Perplexity may have changed its structure.”; primary web/HTTP sources are the evidence. Context7 is not available in this session. Failed HTTP captures are retained and are not relied on. Canonical synthesis: knowledge/research-P12-design.json §S2.

| Capture | Status | Source |
| --- | --- | --- |
| [http-01-infection-composer.json](http-01-infection-composer.json) | HTTP 200 | https://raw.githubusercontent.com/infection/infection/master/composer.json |
| [http-02-infection-schema.json](http-02-infection-schema.json) | HTTP 200 | https://raw.githubusercontent.com/infection/infection/master/resources/schema.json |
| [http-03-roave-readme.json](http-03-roave-readme.json) | HTTP 200 | https://raw.githubusercontent.com/Roave/BackwardCompatibilityCheck/8.15.x/README.md |
| [http-04-infection-packagist.json](http-04-infection-packagist.json) | HTTP 200 | https://repo.packagist.org/p2/infection/infection.json |
| [http-05-roave-packagist.json](http-05-roave-packagist.json) | HTTP 200 | https://repo.packagist.org/p2/roave/backward-compatibility-check.json |
| [http-06-pest-types.json](http-06-pest-types.json) | HTTP 200 | https://raw.githubusercontent.com/pestphp/pest-plugin-type-coverage/5.x/src/Plugin.php |
| [http-07-laravel-rector.json](http-07-laravel-rector.json) | HTTP 200 | https://raw.githubusercontent.com/driftingly/rector-laravel/main/README.md |
| [http-08-knip-exports.json](http-08-knip-exports.json) | HTTP failed | https://knip.dev/guides/handling-exports |
| [http-09-vitest2.json](http-09-vitest2.json) | HTTP 200 | https://v2.vitest.dev/config/ |
| [http-10-roave-main.json](http-10-roave-main.json) | HTTP 200 | https://raw.githubusercontent.com/Roave/BackwardCompatibilityCheck/8.16.x/README.md |
| [http-11-roave-console.json](http-11-roave-console.json) | HTTP failed | https://raw.githubusercontent.com/Roave/BackwardCompatibilityCheck/8.23.0/src/Command/AssertBackwardsCompatibility.php |
| [http-12-infection-framework.json](http-12-infection-framework.json) | HTTP 200 | https://raw.githubusercontent.com/infection/infection/0.35.6/src/TestFramework/PhpUnit/Adapter/PhpUnitAdapter.php |
| [http-13-knip-registry.json](http-13-knip-registry.json) | HTTP 200 | https://registry.npmjs.org/knip/latest |
| [http-14-laravel-rector-packagist.json](http-14-laravel-rector-packagist.json) | HTTP 200 | https://repo.packagist.org/p2/driftingly/rector-laravel.json |
| [http-15-strict-packagist.json](http-15-strict-packagist.json) | HTTP 200 | https://repo.packagist.org/p2/phpstan/phpstan-strict-rules.json |
| [http-16-deprecation-packagist.json](http-16-deprecation-packagist.json) | HTTP 200 | https://repo.packagist.org/p2/phpstan/phpstan-deprecation-rules.json |
| [http-17-roave-tree.json](http-17-roave-tree.json) | HTTP 200 | https://api.github.com/repos/Roave/BackwardCompatibilityCheck/git/trees/8.23.0?recursive=1 |
| [http-18-infection-adapter.json](http-18-infection-adapter.json) | HTTP failed | https://raw.githubusercontent.com/infection/infection/0.35.6/src/TestFramework/PhpUnit/PhpUnitAdapter.php |
| [http-19-knip-source.json](http-19-knip-source.json) | HTTP failed | https://raw.githubusercontent.com/webpro-nl/knip/main/packages/docs/src/content/docs/features/monorepos-and-workspaces.mdx |
| [http-20-roave-options.json](http-20-roave-options.json) | HTTP 200 | https://raw.githubusercontent.com/Roave/BackwardCompatibilityCheck/8.23.0/src/Command/AssertBackwardsCompatible.php |
| [http-21-roave-schema.json](http-21-roave-schema.json) | HTTP 200 | https://raw.githubusercontent.com/Roave/BackwardCompatibilityCheck/8.23.0/Resources/schema.xsd |
| [http-22-infection-pest.json](http-22-infection-pest.json) | HTTP failed | https://infection.github.io/guide/using-with-pest.html |
| [pplx-01-quality.md](pplx-01-quality.md) | failed: no Perplexity answer | Exact query/response in capture |
| [web-01-quality.md](web-01-quality.md) | web.run capture | Exact query/response in capture |
| [web-02-primary-docs.md](web-02-primary-docs.md) | web.run capture | Exact query/response in capture |
| [web-03-options.md](web-03-options.md) | web.run capture | Exact query/response in capture |
| [web-04-pest-adapter.md](web-04-pest-adapter.md) | web.run capture | Exact query/response in capture |
| [web-05-P12.8-traits-and-types.md](web-05-P12.8-traits-and-types.md) | web.run execution capture, 2026-10-07 | PHPStan official trait analysis and PHPDoc types; real consumer scope correction |
| [P12.3 primary-research.json](../P12.3/primary-research.json) | web.run execution capture, 2026-10-07 | Infection official CLI coverage layout and exact 0.35.6 configuration schema; installed adapter and code-coverage APIs checked in execution |
