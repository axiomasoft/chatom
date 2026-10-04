# P08 design RAG captures

Index of raw research for `task:plan-design 2026.09.27-№1-CHATOM-RC1 P08` (2026-10-01). Captures are provenance, not proof;
synthesis and contract impact — `research/P08-design-rag.md`.

| File | Tool | Topic | Used by |
|:--|:--|:--|:--|
| pplx-01-filament-plugins.md | perplexity | Filament Plugin contract; installed ≠ registered | E1, D03 |
| pplx-02-composer-semver.md | perplexity | composer/semver not transitive in Laravel | E2, D03 |
| pplx-03-laravel-optimizes.md | perplexity | `ServiceProvider::optimizes()` since L11 | E3 |
| pplx-04-editor-node-versioning.md | perplexity | node versioning, opaque unknown nodes | E4 |
| pplx-05-upcasters.md | perplexity | lazy upcast vs eager migration | E5 |
| pplx-06-package-tools.md | perplexity | spatie/laravel-package-tools vs own base | E6 |
| pplx-07-bot-loops.md | perplexity | bot loop guards (Slack/Discord/Matrix) | E7 |
| pplx-08-laravel-queue-idempotency.md | perplexity | afterCommit / ShouldBeUnique limits | E8 |
| pplx-09-pest5-contract-suites.md | perplexity | Pest 5; reusable contract suites | E9 |
| pplx-10-renderer-registry.md | perplexity | Vue/React renderer registry, duplicate error | E10 |
| pplx-11-discovery-order.md | perplexity | provider discovery order not a contract | E11 |
| pplx-12-php85.md | perplexity | PHP 8.4/8.5 features | E12 |
| pplx-13-slack-streaming.md | perplexity | Slack streaming API vs chat.update | E13 |
| pplx-14-json-schema-ts.md | perplexity | json-schema-to-typescript 16 limits | E14 |
| pplx-15-path-repo-ci.md | perplexity | path repo `symlink:false` consumer CI | E15 |
| pplx-16-plugin-manifests.md | perplexity | Shopware/Craft/Statamic: Composer is version authority | E2, D03 |
| pplx-17-config-cache-l13.md | perplexity | config:cache, tagged order, L13 changes | E16 |
| ctx7-01-laravel13-packages.md | context7 | L13 packages: optimizes, routes, about | E3 |
| ctx7-02-laravel13-queues.md | context7 | L13 queues: afterCommit, unique | E8 |
| http-01-registry-probes.md | curl Packagist/npm | versions and requires (primary) | E2, E6, E9, E14 |

Reused PLAN2 captures (not stale for P08): `plans/archive/2026.09.26-№1-CHATOM-STABLE-API/artifacts/research-rag/pplx-16-bot-actors.md`,
`ctx7-03-laravel-morph-map.md`, `pplx-14-js-subpath-exports.md`, `pplx-13-js-colocation-deep.md`.
