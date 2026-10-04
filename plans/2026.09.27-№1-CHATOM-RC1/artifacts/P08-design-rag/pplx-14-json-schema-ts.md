# pplx-14-json-schema-ts

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** json-schema-to-typescript latest version 2026 JSON Schema 2020-12 support; alternatives quicktype, openapi-typescript; generating TS types from JSON Schema in a pnpm monorepo
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

As of October 1, 2026, json-schema-to-typescript is at 16.0.0, but its JSON Schema 2020-12 support is partial: prefixItems ignored (tuples become unknown[]), $dynamicRef/$dynamicAnchor ignored, $anchor, unevaluatedItems, dependentSchemas, $id-based reference resolution unsupported; $schema does not switch to a draft-specific pipeline.
Compare features you actually use with fixtures ($ref/$defs, prefixItems, unevaluatedProperties, conditionals); generate, compile, inspect.
pnpm monorepo: keep JSON Schemas canonical; generation in one package/task; script `json2ts -i schemas/ -o src/generated/ --no-format` and `check:generated` via git diff --exit-code; expose generated types through package exports; verify from packed artifact. openapi-typescript when OpenAPI is the contract; quicktype for multi-language. Generated declarations do not validate data at runtime.

Sources: 1. https://github.com/bcherny/json-schema-to-typescript 2. https://github.com/glideapps/quicktype 3. https://openapi-ts.dev/introduction
