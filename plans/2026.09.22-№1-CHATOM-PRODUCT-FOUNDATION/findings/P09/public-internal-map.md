# P09 public / internal map

Classes follow D24. Caller-public means a consumer may name it. Implementer-public means a companion may name it. Wire/config/schema means a stored or HTTP spelling. Internal means neither registry lists it. Snapshot gaps below are incompleteness, not a licence to treat a listed symbol as internal. No in-repo call site does not unpublish a registry row.

P02 snapshots these families (`findings/P02/public-contract-baseline.md`): contracts, facade, exceptions, enums, package identity, config, core routes, commands, publish tags, middleware, plus the TypeScript client export list and the shared fixtures. P00 also lists events, envelope, errors, migrations, stubs, cursor, extensions, DTOs, and models as public even where the snapshot extractor is still missing.

| ID | Family | Class | Owner | P09.2–P09.4 rule |
|:--|:--|:--|:--|:--|
| API-CONTRACTS | `Chatom\Contracts\**` | caller-public and implementer-public | PKG-ENGINE | stay; companions use only these plus the facade and the extension points in layering-rules |
| API-FACADE | `Chatom\Facades\Chatom` including `typing()` and `presence()` | caller-public | PKG-ENGINE | proxies stay; Redis/cache bodies move to PKG-PRESENCE |
| API-SERVICES | facade-backed services | caller-public where the facade exposes them | PKG-ENGINE or the companion that receives the body | public method names unchanged |
| API-EVENTS | `Chatom\Events\**` | caller-public | PKG-ENGINE | domain events stay in the engine; PKG-DELIVERY listens |
| API-EVENT-KEYS | `WebhookEvent` wire keys | wire | PKG-DELIVERY after the move | keys stay `message.created` / `message.updated` / `message.read` |
| API-ENVELOPE | chatom event envelope | wire | PKG-ENGINE shape, PKG-DELIVERY transport | no second envelope |
| API-CONFIG | `chatom.php` keys, defaults, `table_names` | config | PKG-ENGINE | key spellings retained; companion packages publish only their own keys |
| API-ROUTES | core, forum route names | wire | engine or PKG-FORUM | paths unchanged; search/attachment/presence routes move with their package and keep the same URI and name |
| API-HTTP | JSON Schema and OpenAPI under `packages/core/resources/contracts/` | wire | PKG-ENGINE | files stay; `links` and `meta.path` stay |
| API-ERRORS | `{error, message}` codes | wire | PKG-ENGINE | `capability_absent` is not "package missing" |
| API-ABSENT | `feature_unavailable` 501 | wire | PKG-ENGINE | reserved, unused; P09 does not start emitting it |
| API-CURSOR | page envelope | wire | PKG-ENGINE | unchanged |
| API-COMMANDS | `chatom:install`, `make-extension`, `make-panel`, `panel:migrations`, `prune`, `relay`; `chatom:forum:rerank` | caller-public | engine, except rerank on PKG-FORUM; relay moves with PKG-DELIVERY and keeps its name | names retained |
| API-MIGRATIONS | published table and column names | schema | table owner in the evolution contract | no historical file edits |
| API-MODELS | Eloquent FQCN and `chatom.models` | caller-public | current package | FQCN retained; Reactions pilot keeps the old FQCN loadable |
| API-DTOS | public DTO properties | caller-public | current package | no second spelling |
| API-ENUMS | closed and open enums | caller-public | current package | cases retained |
| API-EXCEPTIONS | `Chatom\Exceptions\**` | caller-public | PKG-ENGINE | FQCN retained |
| API-MIDDLEWARE | `chatom.user` / `ResolveChatomUser` | caller-public | PKG-ENGINE | alias retained |
| API-EXT | five driver axes, null defaults, pipeline anchors | implementer-public | PKG-ENGINE | real drivers move; contracts and nulls stay |
| API-STUBS | `chatom:make-panel`, `chatom:make-extension` stubs | caller-public | PKG-ENGINE | unchanged |
| API-PUBLISH | `chatom-config`, `chatom-migrations` | caller-public | PKG-ENGINE | tags stay; moved migrations publish from the new package under a new tag the package owns |
| API-ORDER | position, revision, read watermark, receipt | schema and caller-public | PKG-ENGINE | P05 meanings unchanged |
| API-JS | `@chatom/*` exports | caller-public | client workspaces | out of P09.2–P09.4; no PHP rename implies a JS rename |
| API-INTERNAL | classes absent from the P00 inventory and the P02 snapshot | internal | owning package | may move with the Reactions pilot or a companion without a compatibility type |

Implementer boundary: a companion `use` of a core class outside API-CONTRACTS, API-FACADE, API-EXT, and the other rows marked implementer-public is an L3 break. P02's `tests/Arch/PackageBoundaryTest.php` remains the direction gate and is not the whole layering audit.

Snapshot completeness: SURFACE-* rows that P02 already extracts stay the machine registry. Families marked documented-only in that baseline stay caller-public anyway. P09.2 refreshes the package-identity snapshot when Composer names are added. It does not drop a family to make the move easier.
