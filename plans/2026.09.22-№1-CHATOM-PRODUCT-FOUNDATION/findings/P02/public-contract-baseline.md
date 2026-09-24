# P02.4 public contract baseline

Commit: `git rev-parse HEAD` at generation time (see CI receipts). Mechanical shape gates
are separate from behavioural proof (`ContractFixtureParityTest`, ordinary Pest suites).

## Snapshot categories (PHP)

| SURFACE-* | Inventory row | Golden section | Compare command | Update command |
|:--|:--|:--|:--|:--|
| SURFACE-CONTRACTS | PS-CONTRACTS | `contracts` | `composer test:api-snapshot` | `composer test:api-snapshot:update` |
| SURFACE-FACADE | PS-FACADE | `facade` | same | same |
| SURFACE-EXCEPTIONS | PS-EXCEPTIONS | `exceptions` | same | same |
| SURFACE-ENUMS | PS-ENUMS | `enums` | same | same |
| SURFACE-IDENTITY | PS-IDENTITY | `packages` | same | same |
| SURFACE-CONFIG | PS-CONFIG | `config` | same | same |
| SURFACE-ROUTES-CORE | PS-ROUTES-CORE | `routes` | same | same |
| SURFACE-COMMANDS | PS-COMMANDS | `commands` | same | same |
| SURFACE-PUBLISH | PS-PUBLISH | `publish_tags` | same | same |
| SURFACE-MIDDLEWARE | PS-MIDDLEWARE | `middleware` | same | same |

Documented-only until a follow-up extractor lands: PS-EVENTS, PS-ENVELOPE, PS-ERRORS registry
rows, PS-MIGRATIONS, PS-STUBS, PS-CURSOR envelope literals (see `docs/reference/api-snapshot.md`).

## TypeScript export surface

| SURFACE-* | Entry | Golden | Gate |
|:--|:--|:--|:--|
| SURFACE-JS-CLIENT | `@chatom/client` `src/index.ts` exports | `tests/Arch/__snapshots__/client-surface.snapshot.txt` | `npm test -- --run src/__tests__/clientSurface.test.ts` (client workspace) |

Update: `CHATOM_UPDATE_CLIENT_SURFACE=1 npm test -- --run src/__tests__/clientSurface.test.ts`

## Shared contract fixtures

| FIXTURE-* | Manifest id | Bytes | PHP gate | TS gate |
|:--|:--|:--|:--|:--|
| FIXTURE-MSG-01 | `FIXTURE-MSG-01` | `tests/Fixtures/Contracts/messages.json` | `composer test:contract-fixtures` | `npm test -- --run src/__tests__/contractFixtures.test.ts` |
| FIXTURE-MSG-02 | `FIXTURE-MSG-02` | same file | same | same |
| FIXTURE-ERR-01 | `FIXTURE-ERR-01` | `errors.json` | same | same |
| FIXTURE-EVT-01 | `FIXTURE-EVT-01` | `events.json` | same | same |

Negative control `FIXTURE-NEG-01` is exercised inside both parity tests (mutated expectation must fail).

## Sensitivity receipts (P02.5)

See `findings/P02/gate-sensitivity.md` for controlled defect examples per gate id.

## Must not infer

| Rule | Reason |
|:--|:--|
| Green snapshot ≠ behavioural correctness | Snapshot compares canonical shape only |
| Green fixture parity ≠ PostgreSQL races | Fixtures are language-neutral wire normalizers |
| TS export list ≠ runtime bundle graph | Snapshot parses public `index.ts` exports only |
