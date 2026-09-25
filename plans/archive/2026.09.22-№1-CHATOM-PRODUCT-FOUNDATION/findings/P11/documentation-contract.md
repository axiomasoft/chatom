# P11 documentation contract

Executable boundary between current release guarantees and illustrative,
experimental, target or historical documentation. Packed Composer/npm
artifacts and their receipts are release proof. Path repositories, npm
workspaces and generated HTML snapshots are not.

Compatibility mode remains `migration/deprecation`.

## Classes

| Class | Enters current suite | Treatment |
|:--|:--|:--|
| `current` | yes | Names one packed artifact (package + archive + receipt SHA-256), one fixture and one observable assertion |
| `experimental` | no | Present in tree, not a release guarantee |
| `target` | no | Visibly unavailable in the current release. Cannot gain a current assertion |
| `historical` | no | Superseded. Cannot gain a current assertion |
| `illustrative` | no | Intentionally partial fence. Extracted, never executed as a guarantee |

Unmarked fences are illustrative. Marking a target or historical claim
`class=current` fails the gate.

## Contract source

`tests/Consumers/Docs/claim-manifest.json` is the only claim inventory.
Fence info-strings (`chatom-claim=ID`, optional `class=`) are pointers into
that file. `findings/P11/claim-manifest.md` is the human projection and must
list the same IDs.

API-reference inputs are `tests/Consumers/Docs/api-reference-inputs.json`.
They are the P07 public inventory (API snapshot + client-surface snapshot)
plus `packages/*/composer.json` and `clients/*/package.json` export names.
They are not a glob of `packages/*/src`.

## Assertions

A current consumer-affecting install/config/extension/API/retry/recovery/upgrade
claim is green only when:

1. the named packed receipt exists and is `green`;
2. the receipt lists the archive SHA-256;
3. the named assertion holds against the P07 inventory or the packed package
   export, not against a path-repository install.

For current core claims, the gate additionally requires the P09 core cell and
P11 Laravel consumer to name identical archive bytes and current package-source
SHA-256. The packed core smoke checks the doctor and repair command registrations.

A missing behaviour stays RED and returns to its owning phase. This item does
not relabel it current.

## Harness

One runner: `scripts/docs-claim-gate.php`. It extracts fences, checks internal
Markdown links, checks current-fence symbols and artisan commands against the
API-reference inputs, runs current assertions, and requires UX01–UX07 to map
to P11.2 / P11.3 or named P06/P09/P10 evidence.

`--` default mode is the current suite. `php scripts/docs-claim-gate.php negative`
proves a broken link, stale symbol, unknown command and target-as-current fence
are detected.

VitePress `docs/` build is a separate freshness check. Its HTML output is not
a packed-consumer receipt.

## Must not infer

| False reading | Actual |
|:--|:--|
| A green docs build proves install | P09 packed receipts prove install |
| An unmarked fence is a current guarantee | Unmarked is illustrative |
| `chatom:relay` on a core-only page is current | Relay is `axioma-studio/chatom-delivery` |
| `axioma-studio/chatom-core` is an install name | D24 rejected it |
| Generated TypeDoc/HTML is the export list | `api-reference-inputs.json` is |

## Rerun

Rerun this gate when docs consumer claims, public snapshot families, Composer
or npm export names, or packed receipts change. Do not rerun P11.2/P11.3 packed
apps to refresh a bookkeeping-only docs classification.
