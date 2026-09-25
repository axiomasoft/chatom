# P12 qualification and rerun map

Finite gate map for P12.2–P12.4. Candidate identity: [`candidate-manifest.json`](candidate-manifest.json) version `0.5.0`, artifacts `dist/p12.1`. Historical `0.1.0` / `0.0.0` receipts retain only their historical meaning.

Change control: a different source, listing, or archive digest requires the matching freeze and qualification rows to run again.

## Release-blocking gates

| ID | Obligation | Owner | Gate | Candidate status |
|:--|:--|:--|:--|:--|
| VER-050 | Every releasable package is `0.5.0` with digest and lockstep `^0.5` | P12.1 | candidate gate | green |
| ART-PHP | Composer archives install without path/VCS | P12.2 | packed qualifier | green across declared SQLite/PostgreSQL and package profiles |
| ART-NPM | npm tarballs install without workspace/file/link | P12.2 | packed qualifier | green |
| PUB-PHP | Public PHP/HTTP/event/command/schema snapshots | P07 / P12.2 | API snapshot; packed contracts | green |
| PUB-TS | TypeScript exports | P07 / P12.2 | packed export map and consumer | green, including Vue theme CSS and forum Vue |
| UX01 | Minimal comments install | P11.2 / P12.2 | Laravel comments consumer | green |
| UX02 | Retry/reconnect/gap/revoke | P11.3 / P12.2 | TS consumer | green |
| UX03 | Two-panel isolation | P11.2/P11.3 / P12.2 | packed consumers | green |
| UX04 | Forum flow | P11.3 / P12.2 | ForumClient + packed `./vue` | green |
| UX05 | Public extension points | P11.2 / P12.2 | comments example surface | green |
| UX06 | Crash/recovery diagnostics | P10 / P12.3 | packed doctor/repair/redrive/restore | green |
| UX07 | Migration + mixed versions + restore | P09 / P12.2 | populated upgrade; mixed-version rejection | green |
| F12 | Security negatives and membership races | P03/P05/P06/P08 / P12.3 | focused security and PostgreSQL race tests | green |
| F13 | Query/load/doctor/repair | P10 / P12.3 | existing budgets; packed commands | green |
| F14 | Artifact + BC + docs | P02/P09/P11 / P12.2 | docs claim gate + packed installs | green on P12 `0.5.0` receipts |
| CH-308 | Repo governance | P11.4 | governance inventory | green; no publish |

## Declared limits

| ID | Disposition | Owner |
|:--|:--|:--|
| Historical PHP/npm receipts | preserved as those-byte evidence, excluded from current proof | P09 / P11 |
| Dirty freeze worktree | source/listing/archive hashes bind each current package | P12.1 |
| SBOM / attestation / signing | absent / not applicable to local freeze | P12.1 |
| Publication / tags | outside this plan's authorization | owner |
| MySQL | unsupported | D03 |
| PHP 8.2 cells | historical, outside D03 | P02.1 |

## Rerun triggers

| Change | Invalidate | Rerun |
|:--|:--|:--|
| Any package source or `dist/p12.1` digest | matching candidate and packed rows | freeze affected artifacts, candidate gate, dependent packed rows |
| Package lockstep | VER-050 and all dependent install rows | full freeze and packed qualification |
| Client export map or dist | ART-NPM / PUB-TS | freeze npm; export gate; TS consumer |
| P07 snapshot / OpenAPI / JSON Schema | PUB-* | API snapshot; packed export compare |
| Migration SQL / table owner | UX07 | packed upgrade runner |
| Doctor/repair/redrive/restore behavior | UX06 | focused tests; packed operations qualifier |
| Docs executable claim | F14 | docs claim gate against current P12 receipts |
| Security/auth/egress code | F12 | affected negatives and races |

Do not treat a root Pest run as packed-install proof.
