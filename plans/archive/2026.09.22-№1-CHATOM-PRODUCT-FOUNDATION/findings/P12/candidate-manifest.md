# P12.1 candidate manifest

Machine-readable source: [`candidate-manifest.json`](candidate-manifest.json) and [`SHA256SUMS`](SHA256SUMS).
This page is the human projection. Local archives in `dist/p12.1/` are not Packagist or npm.

## Version decision

The plan target is pre-1.0 **0.5.0**. Packagist and npm returned HTTP 404 for every releasable name on 2026-09-25. `git ls-remote --tags origin` is empty. Composer `^0.1` cannot satisfy `0.5.0`, so lockstep constraints were raised to `^0.5` before freeze. The candidate is not `1.0.0`.

Historical packed receipts remain evidence of **those** bytes:

| Receipt | Identity |
|:--|:--|
| `tests/Consumer/receipts/cell-php84-l13-sqlite-core.json` | PHP `0.1.0` zips |
| `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json` | engine `0.1.0` zip `06525a20…` |
| `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json` | npm `0.0.0` tarballs |

They do not prove the `0.5.0` candidate. P12.2 must install `dist/p12.1` digests.

## Identity

| Field | Value |
|:--|:--|
| Candidate version | `0.5.0` |
| git HEAD | `5975bf4dd1929af60f47dd6fe8540bde813e576c` |
| Worktree | dirty (P09 extraction uncommitted). Candidate bytes are `dist/p12.1`, not HEAD alone |
| Freeze | `scripts/freeze-p12-candidate.sh` |
| Gate | `scripts/p12-candidate-gate.php` |
| PHP CLI | 8.4.1 |
| Node / npm | v24.12.0 / 11.6.2 |

## Support (D03)

PHP `^8.3`, Laravel `^11\|^12\|^13`. Lower packed cells: PHP 8.3 / Laravel 11–12 / SQLite. Upper: PHP 8.4 / Laravel 13 / SQLite and PostgreSQL. ID strategies `uuid7`, `ulid`, `bigint`. Node `>=18`. MySQL unsupported.

## PHP archives

| Package | Artifact | SHA-256 |
|:--|:--|:--|
| `axioma-studio/chatom` | `php/axioma-studio-chatom-0.5.0.zip` | `b8a323f736cf2c928458ef9660d19bdeacc48532da96bc0b74592a3059034817` |
| `axioma-studio/chatom-full` | `php/axioma-studio-chatom-full-0.5.0.zip` | `81904d9e6dcfd5b3faf7921e6f9c43c9782600955a723411356bcdb3cda21e8f` |
| `axioma-studio/chatom-delivery` | `php/axioma-studio-chatom-delivery-0.5.0.zip` | `e9c9afeeaff25a1ab819e21d004dc2ac7002b870f29eb3df6714a14eeecde84e` |
| `axioma-studio/chatom-attachments` | `php/axioma-studio-chatom-attachments-0.5.0.zip` | `7244c235568171924a31501534e8b0b24187d0cd520634e6a959da54846008e2` |
| `axioma-studio/chatom-presence` | `php/axioma-studio-chatom-presence-0.5.0.zip` | `0ef562179f6f385707720fbed0c564bd6c9eab5c6de0db9e380247d7a97da788` |
| `axioma-studio/chatom-search` | `php/axioma-studio-chatom-search-0.5.0.zip` | `977dd024cc0c6ffd0f51ca7409e5d4adf9b6b630b7187aa9b527de9334c2d341` |
| `axioma-studio/chatom-push` | `php/axioma-studio-chatom-push-0.5.0.zip` | `1dc476675d2398c52c05598a9ee5253c2de481d46bdb70deb71df3d237cdc771` |
| `chatom/forum` | `php/chatom-forum-0.5.0.zip` | `798fe9866bf698c6b2ef7e6f253b35595f973070de33a20eb38c3b2331f25792` |
| `chatom/poll` | `php/chatom-poll-0.5.0.zip` | `4f63a8eaeac51cae2ed97783b4f43eb7bf03eae467ebe3b3889e0b8917b31f09` |
| `chatom/voice` | `php/chatom-voice-0.5.0.zip` | `920242b806b07808a0cf972cc1fa029b232094f16c24f82f4b69301344fdca6d` |

## npm tarballs

Workspace `*` dependencies are rewritten to `0.5.0` in the freeze staging copy. Path/workspace resolution is not artifact evidence.

| Package | Artifact | SHA-256 |
|:--|:--|:--|
| `@chatom/client` | `npm/chatom-client-0.5.0.tgz` | `1333153a0b3f87b7660a7ad74f6c07f92080cbf779f8d780e73b49423489cb05` |
| `@chatom/vue` | `npm/chatom-vue-0.5.0.tgz` | `27405c9ba766940f2f5da10c40dcc6df5a27272be7131fc6f0041e08fe6e3690` |
| `@chatom/forum` | `npm/chatom-forum-0.5.0.tgz` | `d4278027d55d2745989ad2b23b29a9f3cbc5be671b4a20a34fc1d192cb1f06d0` |
| `@chatom/react` | `npm/chatom-react-0.5.0.tgz` | `13f416908e42321bbeeeb7249451aeb483e7d90dabef1fad472912cfd6e310e6` |
| `@chatom/poll` | `npm/chatom-poll-0.5.0.tgz` | `b15b49024f8953ffe030189ca0364e3d43cc1fbedffbdf1205cb464a9fe7847d` |
| `@chatom/voice` | `npm/chatom-voice-0.5.0.tgz` | `15471978109e2f085b4058a8d2fa27d823be733ffacce7ebaa75084ba13a3267` |
| `@chatom/widget` | `npm/chatom-widget-0.5.0.tgz` | `df3198f62af0c5691b81b6b9cca9c439f7f1ff9f866918136b9982a170abab1f` |

`@chatom/vue` export `./theme/*.css` points at `./dist/theme/*.css`; the packed consumer resolves both shipped theme files.

Playground and the private `@chatom/clients` workspace root are not releasable.

## Provenance

SBOM absent. Attestation absent. Signing not applicable. Reason: this item freezes local archives. Publication, tags and external signing stay out of scope. Absence is not a supply-chain proof.

## Invalidation

`scripts/p12-candidate-gate.php` binds `SHA256SUMS` to `candidate-manifest.json`, compares every current package source hash, and checks each archive listing hash. A changed artifact, package source, lockfile, generated contract or migration invalidates the dependent rows in [`qualification-map.md`](qualification-map.md). Candidate manifest tests cover the archive, source, and listing identities.
