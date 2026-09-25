# P12.2 artifact and public-contract evidence

Candidate: `0.5.0` / `dist/p12.1`. Command: `scripts/p12-qualify-packed.sh`. Historical `0.1.0`/`0.0.0` receipts remain evidence only for those artifacts.

Installs used Composer `artifact` repositories and npm tarballs. Path, VCS, workspace and `file:` resolution are excluded from artifact proof.

## Packed PHP (ART-PHP)

| Row | Status | Notes |
|:--|:--|:--|
| `cell-php83-l11-sqlite-core` | green | lowest D03 |
| `cell-php84-l13-sqlite-core` | green | highest SQLite |
| `cell-php84-l13-pgsql-core` | green | highest PostgreSQL 16 |
| `cell-php84-l13-sqlite-batteries` | green | `chatom-full` lockstep |
| `cell-php84-l13-sqlite-forum` | green | engine + forum |
| `cell-php84-l13-sqlite-voice` | green | engine + voice + attachments |
| `mysql-unsupported` | green | D03; no support cell promised |

Engine digest in every current PHP receipt: `b8a323f736cf2c928458ef9660d19bdeacc48532da96bc0b74592a3059034817`.

## Packed npm (ART-NPM, UX02, UX04)

`typescript-forum-npm-pack` is green on `chatom-client-0.5.0.tgz` `1333153a…` and `chatom-forum-0.5.0.tgz` `d4278027…`. UX02 reconnect/retry/gap/revoke passed. `@chatom/forum` `./vue` is present in the tarball.

## UX01 / UX03 / UX05

`laravel-comments-php84-l13-sqlite` is green on the candidate engine archive. Core-only resolution excludes delivery/search/push/storage drivers. Two-panel isolation and the public comments surface hold.

## Public contract (PUB-PHP / PUB-TS)

`composer test:api-snapshot` is green. The packed engine archive contains every P07 `php.contracts` file. The export qualifier receipt is [`npm-export-map.json`](../../../../tests/Consumers/P12/receipts/npm-export-map.json), `status: green`, with no classifications.

`@chatom/vue` `./theme/*.css` targets `./dist/theme/*.css`; the packed consumer resolves `tokens.css` and `chatom.css` under `dist/theme`. Other advertised exports also resolve from their tarballs.

The docs claim gate uses the P12 `0.5.0` core/comments receipts and verifies the current candidate manifest and source hashes. P09 historical receipts retain their historical meaning.

Receipts: `tests/Consumers/P12/receipts/`.
