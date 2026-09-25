# P12.2 upgrade, mixed-version and recovery evidence

Candidate to: `dist/p12.1` `0.5.0`. From: git `bf1710d70ec221d29238fe91e82c3dfeea0ca37a` archived as `axioma-studio-chatom-0.1.0` (not the live `var/consumer-artifacts` 0.1.0 stamp of the extracted tree).

## Populated upgrade (UX07)

| Row | Status | Path |
|:--|:--|:--|
| `upgrade-php84-l13-sqlite-uuid7` | green | 0.1.0 engine → 0.5.0 engine + attachments + delivery |

`tests/Consumer/upgrade.php` seed/verify: attachment URL and outbox event preserved; `channel_id` / `storage_driver` columns present after the extraction migrations. No `down()` was used. Irreversible path: retained migration identity + forward migrate.

SHA-256: legacy `0.1.0` zip `b9f84422…`; candidate engine `b8a323f7…`.

ulid/bigint/pgsql upgrade profiles were not rerun for ceremony. SQLite uuid7 is the representative populated row.

## Mixed versions

`mixed-engine050-forum010`: Composer rejected `axioma-studio/chatom:0.5.0` + `chatom/forum:0.1.0` because forum `0.1.0` requires `axioma-studio/chatom ^0.1`. Lockstep `^0.5` fails closed.

Package-absence: core-only cell loaded the engine provider and did not load delivery/attachments/presence.

## Restoration

Forward recovery is the populated upgrade above. Backup/restore command smoke stays P12.3 (UX06). Fake `down()` is out of scope.

Receipts: `tests/Consumers/P12/receipts/upgrade-php84-l13-sqlite-uuid7.json`, `mixed-engine050-forum010.json`.
