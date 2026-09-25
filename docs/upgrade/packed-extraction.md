---
title: Packed extraction upgrade
description: Version-anchored upgrade from the P09 packed matrix. Not “run migrations”.
release_truth: mixed
---

# Packed extraction upgrade

UX07 cookbook. Proof is P09 `UPGRADE-MATRIX` (`scripts/test-consumer-upgrade.sh`, `tests/Consumer/receipts/upgrade-*.json`). Path-repository `composer update` is not this proof. Publication/tags are P12.

## Source and target

| Role | Identity |
| --- | --- |
| Source | Packed engine `axioma-studio/chatom` **0.1.0** from legacy commit `bf1710d70ec221d29238fe91e82c3dfeea0ca37a` |
| Target | Engine `axioma-studio/chatom` **0.1.1** plus companions that own extracted tables (`axioma-studio/chatom-attachments`, `axioma-studio/chatom-delivery`) at **0.1.1** in the upgrade runner |
| Batteries | `axioma-studio/chatom-full` **0.1.0** = engine + delivery + attachments + presence. Search and push stay separate |

The current P09 core cell and P11.2 comments consumer use the same archive digest. The upgrade runner builds separate source and target archives from the named commits; its receipts identify those bytes independently.

## Prerequisites

1. Same primary-key strategy (`uuid7` / `ulid` / `bigint`) as the source schema. Changing strategy is a different, unsupported rewrite.
2. Backup the panel database. There is **no** promised `down()` for the extraction move.
3. Record `php artisan migrate:status` before the code deploy.

## Forward path

1. Deploy target package code (engine + companions that own the moved tables).
2. Run `php artisan migrate` so **new** companion migrations apply. Moved published migrations **keep filenames and SQL**, so an upgraded app **skips** already recorded names.
3. Populated upgrade evidence: attachment and outbox **rows are preserved**. Named runs cover SQLite lower/upper Laravel profiles, PostgreSQL upper profile, and `uuid7` / `ulid` / `bigint` on the upper profile — not every Cartesian feature combination.

## Restore path

- Rehearse on a disposable connection: `php artisan chatom:restore-rehearse --database=…` (P10.4). It inventories; it does not cut over.
- Do not `migrate:down()` the extraction. Recovery is retained migration identity plus backup/forward repair.

## Post-checks

1. `php artisan migrate:status` — no unexpected pending names.
2. `php artisan chatom:doctor --format=json` on the target installation.
3. Application smoke: send/history on the upgraded panel (P11.2 UX01 pattern).
4. Naming: [P09 naming](./p09-naming) — `ChannelMember`, `accepted_by_member_id`, `chatom/forum` stay.

The engine archive contains no attachment or delivery migrations; `chatom:relay` is supplied by the delivery package. The upgrade receipts must be regenerated from release candidate bytes before publication.
