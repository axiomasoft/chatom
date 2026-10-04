# http-01-registry-probes — primary registry checks (Packagist p2 / npm)

- **Tool:** curl `https://repo.packagist.org/p2/<pkg>.json` (latest entry) and `npm view`
- **Date:** 2026-10-01

| Package | Latest | Released | Relevant `require` |
|:--|:--|:--|:--|
| laravel/framework | v13.34.0 | 2026-09-29 | php ^8.3, composer-runtime-api ^2.2 — **no composer/semver** |
| composer/semver | 3.5.0 | 2026-09-24 | php ^5.3.2\|^7\|^8 |
| spatie/laravel-package-tools | 1.93.3 | 2026-09-28 | php ^8.1, illuminate/contracts ^10–^13 |
| pestphp/pest | v5.3.0 | 2026-10-01 | php ^8.4, phpunit/phpunit ^13.3.6 |
| orchestra/testbench | v11.3.0 | 2026-09-24 | php ^8.3, laravel/framework ^13.32.0, phpunit ^11.5.50\|^12.5.8\|^13 |
| json-schema-to-typescript (npm) | 16.0.0 | modified 2026-08-28 | — |
| vue (npm) | 3.5.43 | — | — |
| react (npm) | 19.3.0 | — | — |

Repository cross-check (RAG:—): root `composer.lock` contains `composer/semver` 3.5.0 only as a dev/tooling transitive; `packages/core/composer.json` does not require it.

Reproduce:
```bash
for p in laravel/framework composer/semver spatie/laravel-package-tools pestphp/pest orchestra/testbench; do
  curl -s "https://repo.packagist.org/p2/$p.json" | python3 -c "import json,sys;v=json.load(sys.stdin)['packages']['$p'][0];print('$p',v['version'],v['time'],v.get('require'))"; done
npm view json-schema-to-typescript version; npm view vue version; npm view react version
grep -n '"name": "composer/semver"' composer.lock; python3 -c "import json;print(json.load(open('packages/core/composer.json'))['require'])"
```
