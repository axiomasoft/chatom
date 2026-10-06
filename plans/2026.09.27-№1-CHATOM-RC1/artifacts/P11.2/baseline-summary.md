# P11.2 baseline evidence

Benchmarks are scoped to the host profile that produced them (D27). The values below are not a cross-machine performance envelope.

## Host-local evidence

| Host profile | Evidence | Result |
|:--|:--|:--|
| `vostrikov-home-xeon-e5-2683-v4` | Full `ci` catalog committed below; full 22-profile `ref` catalog remains local to that host | 20 `ref` profiles passed the ordinary validity rules. `H-HOT-SEND` and `H-HISTORY` are recorded as local ceiling profiles. |
| `vostrikov-dev-i7-14700k` | Two owner-limited `ref` probes under `bench/results/repro-local/` | `D-HOT-SEND` primary operation stable; `H-SEND-MANY` unstable after five repetitions. No cross-host delta was calculated. |

The ignored host configuration records the exact CPU model, logical CPU count, memory and per-profile `gate`/`ceiling` policy. The baseline tooling refuses results from another host profile. Local baselines live under `bench/baselines/local/<host-id>/<tier>/` and remain outside Git.

### i7-14700K probes

| Profile / operation | p50 ms | p95 ms | p99 ms | ops/s | CV p95 | Status | Errors |
|:--|--:|--:|--:|--:|--:|:--|--:|
| H-SEND-MANY / send | 27.904 | 35.181 | 46.116 | 20.01 | 0.3153 | **unstable** | 0 |
| D-HOT-SEND / send:w8 | 817.752 | 883.289 | 940.259 | 9.74 | 0.1712 | unstable stage | 0 |
| D-HOT-SEND / send:w32 (primary) | 3262.377 | 3489.087 | 3601.573 | 9.67 | 0.0326 | stable | 0 |
| D-HOT-SEND / send:w64 | 6498.800 | 6805.036 | 6883.306 | 9.89 | 0.0778 | stable | 0 |

Both probes used the complete `ref` windows (30 s warm-up + 120 s measurement per repetition) at commit `8d8d12de`; `H-SEND-MANY` ran five repetitions and `D-HOT-SEND` ran three. Neither produced errors, deadlocks or rollbacks. The `D-HOT-SEND` lock sampler observed at most two waiting locks.

## Observations for P11.4 (no verdicts)

- On the i7 host, `D-HOT-SEND` throughput stays around 9.7–9.9 ops/s while median p95 rises from 883 ms at 8 workers to 3.49 s at 32 and 6.81 s at 64. Its largest statement is the member notification-recipient query: 10,312 calls, 132.1 s total, 12.81 ms mean, returning 206,229,688 rows.
- On the Xeon host, the closed `H-HOT-SEND` ladder at 100/500/1000 VU produced about 90–100% 60-second timeouts at every level. The host profile keeps this load as a ceiling finding.
- On the Xeon host, `H-HISTORY` at 30 req/s produced 100% 60-second timeouts in two independent runs, while a sequential request took 70–120 ms and `EXPLAIN ANALYZE` of the query shape took about 3 ms. Around 30 concurrent history statements remained CPU-bound. The host profile keeps this load as a ceiling finding.
- The committed Xeon `ci` catalog shows serialization on hot mutations: maximum waiting locks were 57 for `D-HOT-SEND`, 30 for `D-REACTION-STORM`, 30 for `D-POLL-VOTE`, and 14 for `D-JOIN-STORM`.
- In `D-UNREAD`, the `unread` p95 grows from 66.75 ms at R0 to 108.10 ms at RALL; the aggregate `total_unread` p95 stays between 151.88 and 178.98 ms across recorded backlogs.
- `D-RELAY` throughput grows from 0.5 to 0.9 to 1.9 claims/s at one, two and four processes. `D-SWEEP` records 4.446 s p95 at 0.2 ops/s. `D-BOOT` cached and uncached p95 are 8.72 ms and 8.09 ms in this catalog.
- `D-JOIN-STORM` is the only unstable profile in the committed `ci` catalog (CV 0.125 add, 0.209 remove). The other 21 catalog profiles are stable there.

## Committed CI catalog — Xeon E5-2683 v4

## Tier `ci` — commit `1974767b83`

| Profile | Operation | p50 ms | p95 ms | p99 ms | ops/s | CV p95 | Stable | Errors |
|:--|:--|--:|--:|--:|--:|--:|:--|--:|
| D-SEND-MANY | send | 125.99 | 183.25 | 193.14 | 114.9 | 0.003 | yes | 0 |
| D-HOT-SEND | send:w8 | 304.68 | 354.26 | 375.73 | 25.9 | 0.013 | yes | 0 |
| D-HOT-SEND | send:w32 | 1596.94 | 1713.62 | 1766.27 | 19.9 | 0.024 | yes | 0 |
| D-HOT-SEND | send:w64 | 2710.27 | 3685.47 | 3743.87 | 21.3 | 0.089 | yes | 0 |
| D-HISTORY | history_first | 93.65 | 106.69 | 175.63 | 76.9 | 0.236 | yes | 0 |
| D-HISTORY | history_deep | 108.97 | 191.16 | 203.49 | 77.1 | 0.014 | yes | 0 |
| D-UNREAD | unread:R0 | 8.38 | 66.75 | 70.11 | 32.0 | 0.008 | yes | 0 |
| D-UNREAD | total_unread:R0 | 100.13 | 168.49 | 178.16 | 32.0 | 0.009 | yes | 0 |
| D-UNREAD | unread:R1K | 8.96 | 67.92 | 71.93 | 31.6 | 0.004 | yes | 0 |
| D-UNREAD | total_unread:R1K | 100.20 | 167.43 | 178.75 | 31.6 | 0.007 | yes | 0 |
| D-UNREAD | total_unread:R100K | 98.98 | 165.26 | 176.72 | 31.1 | 0.005 | yes | 0 |
| D-UNREAD | unread:R100K | 11.32 | 70.17 | 74.61 | 31.1 | 0.009 | yes | 0 |
| D-UNREAD | unread:R1M | 19.43 | 77.66 | 85.08 | 29.0 | 0.014 | yes | 0 |
| D-UNREAD | total_unread:R1M | 96.81 | 151.88 | 168.99 | 28.9 | 0.121 | yes | 0 |
| D-UNREAD | total_unread:RALL | 104.94 | 178.98 | 190.19 | 19.3 | 0.009 | yes | 0 |
| D-UNREAD | unread:RALL | 95.45 | 108.10 | 169.41 | 19.3 | 0.010 | yes | 0 |
| D-REACTION-STORM | reaction_remove | 607.69 | 654.23 | 660.98 | 26.3 | 0.040 | yes | 0 |
| D-REACTION-STORM | reaction_add | 613.38 | 655.09 | 660.78 | 25.4 | 0.038 | yes | 0 |
| D-POLL-VOTE | vote | 871.29 | 907.62 | 918.57 | 36.5 | 0.004 | yes | 0 |
| D-JOIN-STORM | member_add | 68.48 | 548.10 | 655.43 | 21.9 | 0.125 | **unstable** | 0 |
| D-JOIN-STORM | member_remove | 622.73 | 701.98 | 742.60 | 21.9 | 0.209 | **unstable** | 0 |
| D-RELAY | relay_claim:p1 | 2144.43 | 2238.03 | 2264.02 | 0.5 | 0.007 | yes | 0 |
| D-RELAY | relay_claim:p2 | 2116.13 | 2206.79 | 2251.47 | 0.9 | 0.007 | yes | 0 |
| D-RELAY | relay_claim:p4 | 2138.84 | 2233.71 | 2248.37 | 1.9 | 0.002 | yes | 0 |
| D-WEBHOOK-FANOUT | send:fast | 111.59 | 130.06 | 135.02 | 8.8 | 0.016 | yes | 0 |
| D-WEBHOOK-FANOUT | send:slow | 113.71 | 130.08 | 136.02 | 8.7 | 0.025 | yes | 0 |
| D-WEBHOOK-FANOUT | send:fail | 114.44 | 130.69 | 141.62 | 8.6 | 0.013 | yes | 0 |
| D-BOOT | load:cached | 7.90 | 8.72 | 9.68 | 120.5 | 0.086 | yes | 0 |
| D-BOOT | load:uncached | 7.18 | 8.09 | 10.18 | 132.5 | 0.059 | yes | 0 |
| D-SWEEP | sweep | 4445.76 | 4445.76 | 4445.76 | 0.2 | 0.042 | yes | 0 |
| H-SEND-MANY | send | 144.84 | 167.27 | 177.41 | 20.0 | 0.006 | yes | 0 |
| H-HOT-SEND | send:v100 | 6259.44 | 6520.51 | 6543.65 | 15.2 | 0.117 | yes | 0 |
| H-HOT-SEND | send:v500 | 32010.01 | 32210.90 | 32285.22 | 15.5 | 0.021 | yes | 0 |
| H-HISTORY | history_first | 104.37 | 123.81 | 136.90 | 15.0 | 0.010 | yes | 0 |
| H-HISTORY | history_deep | 134.41 | 157.69 | 165.01 | 15.0 | 0.007 | yes | 0 |
| H-CHANNEL-LIST | channel_list | 74.32 | 88.88 | 95.74 | 20.0 | 0.009 | yes | 0 |
| H-REACTION-STORM | reaction_add | 87.84 | 110.45 | 118.21 | 22.9 | 0.043 | yes | 0 |
| H-REACTION-STORM | reaction_remove | 95.67 | 120.92 | 132.08 | 7.4 | 0.028 | yes | 0 |
| H-POLL-VOTE | vote | 4169.43 | 5651.12 | 5788.10 | 23.2 | 0.017 | yes | 0 |
| H-PRESENCE-HEARTBEAT | heartbeat | 32.91 | 40.31 | 48.26 | 100.1 | 0.004 | yes | 0 |
| H-MIXED | history | 107.34 | 125.01 | 136.86 | 28.1 | 0.009 | yes | 0 |
| H-MIXED | send | 131.03 | 152.19 | 157.20 | 6.1 | 0.025 | yes | 0 |
| H-MIXED | reaction | 84.46 | 104.82 | 109.41 | 2.0 | 0.019 | yes | 0 |
| H-MIXED | unread | 67.42 | 78.12 | 81.41 | 2.0 | 0.014 | yes | 0 |
| H-MIXED | read | 88.61 | 109.85 | 115.23 | 2.0 | 0.008 | yes | 0 |
| H-NOISY-NEIGHBOUR | history_a | 1702.81 | 1765.09 | 1781.62 | 30.1 | 0.013 | yes | 0 |
| H-NOISY-NEIGHBOUR | send_b | 2898.15 | 2990.59 | 3054.95 | 22.3 | 0.016 | yes | 0 |
| H-LARGE-DOC | send_large | 192.90 | 221.21 | 232.16 | 1.1 | 0.037 | yes | 0 |
| H-LARGE-DOC | history_large | 515.05 | 585.85 | 606.68 | 1.1 | 0.282 | yes | 0 |
| H-ATTACHMENT-UPLOAD | upload | 167.04 | 180.49 | 186.76 | 2.0 | 0.005 | yes | 0 |

### Top statements per profile

**D-SEND-MANY** (lock waiters max 0, deadlocks 0, WAL 29.4 MiB)

- 13782 calls, 6728 ms total, 0.49 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 6906 calls, 2372 ms total, 0.34 ms mean — `select "user_id" from "chatom_members" where "channel_id" = $1 and "left_at" is null and "notifications" = $2 `
- 6896 calls, 2011 ms total, 0.29 ms mean — `insert into "chatom_messages" ("channel_id", "sender_type", "sender_id", "type", "content", "body", "status", `
- 6905 calls, 1196 ms total, 0.17 ms mean — `update "chatom_receipts" set "state" = $1, "outcome" = $2, "resource_type" = $3, "resource_id" = $4, "delivery`
- 6889 calls, 1182 ms total, 0.17 ms mean — `insert into "chatom_receipts" ("actor_type", "actor_id", "operation", "target_key", "client_key", "fingerprint`

**D-HOT-SEND** (lock waiters max 57, deadlocks 0, WAL 21.3 MiB)

- 8161 calls, 2331096 ms total, 285.64 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 4085 calls, 14918 ms total, 3.65 ms mean — `select "user_id" from "chatom_members" where "channel_id" = $1 and "left_at" is null and "notifications" = $2 `
- 16269 calls, 4734 ms total, 0.29 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 3901 calls, 3743 ms total, 0.96 ms mean — `update "chatom_channels" set "last_message_id" = $1, "updated_at" = $2 where "id" = $3`
- 4083 calls, 2438 ms total, 0.60 ms mean — `insert into "chatom_messages" ("channel_id", "sender_type", "sender_id", "type", "content", "body", "status", `

**D-HISTORY** (lock waiters max 0, deadlocks 0, WAL 0 MiB)

- 4538 calls, 140432 ms total, 30.95 ms mean — `select * from "chatom_messages" where "channel_id" = $1 and "status" not in ($2, $3) and ("position" < $4 or (`
- 9029 calls, 3719 ms total, 0.41 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 4519 calls, 2039 ms total, 0.45 ms mean — `select * from "chatom_messages" where "channel_id" = $1 and "status" not in ($2, $3) and "chatom_messages"."de`
- 9067 calls, 188 ms total, 0.02 ms mean — `select * from "chatom_poll_extensions" where "message_id" in ($1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $1`
- 9060 calls, 172 ms total, 0.02 ms mean — `select * from "chatom_attachments" where "chatom_attachments"."message_id" in ($1, $2, $3, $4, $5, $6, $7, $8,`

**D-UNREAD** (lock waiters max 0, deadlocks 0, WAL 0 MiB)

- 8581 calls, 890090 ms total, 103.73 ms mean — `select count(*) as "aggregate" from "chatom_messages" inner join "chatom_members" on "chatom_members"."channel`
- 8556 calls, 195435 ms total, 22.84 ms mean — `select count(*) as "aggregate" from "chatom_messages" where "channel_id" = $1 and ("sender_type" != $2 or "sen`
- 1075 calls, 3440 ms total, 3.20 ms mean — `SELECT count(*) FILTER (WHERE NOT granted) FROM pg_locks WHERE database = (SELECT oid FROM pg_database WHERE d`
- 8548 calls, 1141 ms total, 0.13 ms mean — `select * from "chatom_members" where "channel_id" = $1 and "user_type" = $2 and "user_id" = $3 and "left_at" i`
- 8548 calls, 172 ms total, 0.02 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`

**D-REACTION-STORM** (lock waiters max 30, deadlocks 0, WAL 12.5 MiB)

- 3201 calls, 1840873 ms total, 575.09 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 3174 calls, 10334 ms total, 3.26 ms mean — `select emoji, count(*) as aggregate from "chatom_reactions" where "message_id" = $1 group by "emoji"`
- 3173 calls, 477 ms total, 0.15 ms mean — `update "chatom_messages" set "reaction_summary" = $1, "updated_at" = $2 where "id" = $3`
- 3173 calls, 392 ms total, 0.12 ms mean — `insert into "chatom_outbox" ("id", "event_id", "space", "topic", "event", "payload", "available_at", "status",`
- 3173 calls, 345 ms total, 0.11 ms mean — `update "chatom_outbox" set "status" = $1, "dispatched_at" = $2, "updated_at" = $3 where "event_id" = $4`

**D-POLL-VOTE** (lock waiters max 30, deadlocks 0, WAL 6.6 MiB)

- 2226 calls, 1843321 ms total, 828.09 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 4454 calls, 5834 ms total, 1.31 ms mean — `select option_id, COUNT(*) as aggregate from "chatom_poll_votes" where "poll_instance_id" = $1 group by "optio`
- 2167 calls, 345 ms total, 0.16 ms mean — `insert into "chatom_poll_votes" ("poll_instance_id", "user_type", "user_id", "option_id", "id", "created_at") `
- 2166 calls, 286 ms total, 0.13 ms mean — `insert into "chatom_outbox" ("id", "event_id", "space", "topic", "event", "payload", "available_at", "status",`
- 4432 calls, 249 ms total, 0.06 ms mean — `select * from "chatom_poll_extensions" where "message_id" = $1 and "instance_id" = $2 limit $3`

**D-JOIN-STORM** (lock waiters max 14, deadlocks 0, WAL 17.1 MiB)

- 4791 calls, 1457627 ms total, 304.24 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 4790 calls, 11615 ms total, 2.42 ms mean — `select count(*) as "aggregate" from "chatom_members" where "channel_id" = $1 and "left_at" is null`
- 4789 calls, 603 ms total, 0.13 ms mean — `insert into "chatom_outbox" ("id", "event_id", "space", "topic", "event", "payload", "available_at", "status",`
- 4789 calls, 548 ms total, 0.11 ms mean — `update "chatom_outbox" set "status" = $1, "dispatched_at" = $2, "updated_at" = $3 where "event_id" = $4`
- 2407 calls, 462 ms total, 0.19 ms mean — `update "chatom_members" set "left_at" = $1, "updated_at" = $2 where "id" = $3`

**D-RELAY** (lock waiters max 0, deadlocks 0, WAL 321.2 MiB)

- 450000 calls, 54965 ms total, 0.12 ms mean — `update "chatom_outbox" set "status" = $1, "dispatched_at" = $2, "updated_at" = $3 where "event_id" = $4`
- 921 calls, 40862 ms total, 44.37 ms mean — `select * from "chatom_outbox" where "status" in ($1, $2) and "available_at" <= $3 order by "available_at" asc `
- 450000 calls, 27488 ms total, 0.06 ms mean — `insert into "chatom_outbox" ("id", "event_id", "space", "topic", "event", "payload", "available_at", "status",`
- 450000 calls, 22549 ms total, 0.05 ms mean — `select * from "chatom_outbox" where "event_id" = $1 limit $2 for update`
- 450000 calls, 8795 ms total, 0.02 ms mean — `select * from "chatom_webhook_endpoints" where "is_active" = $1`

**D-WEBHOOK-FANOUT** (lock waiters max 0, deadlocks 0, WAL 89.3 MiB)

- 31846 calls, 4636 ms total, 0.15 ms mean — `insert into "chatom_webhook_deliveries" ("id", "endpoint_id", "event_id", "destination_revision", "event", "pa`
- 115028 calls, 3300 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 12339 calls, 2322 ms total, 0.19 ms mean — `update "chatom_webhook_deliveries" set "status" = $1, "next_retry_at" = $2, "last_error" = $3, "failure_class"`
- 12339 calls, 2212 ms total, 0.18 ms mean — `update "chatom_webhook_deliveries" set "status" = $1, "lease_token" = $2, "lease_expires_at" = $3, "updated_at`
- 58 calls, 1771 ms total, 30.53 ms mean — `select * from "chatom_webhook_deliveries" where (("status" in ($1, $2, $3) and "next_retry_at" <= $4) or ("sta`

**D-BOOT** (lock waiters max 0, deadlocks 0, WAL 7 MiB)

- 38182 calls, 1032 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 2758 calls, 508 ms total, 0.18 ms mean — `update "chatom_webhook_deliveries" set "status" = $1, "next_retry_at" = $2, "last_error" = $3, "failure_class"`
- 2757 calls, 495 ms total, 0.18 ms mean — `update "chatom_webhook_deliveries" set "status" = $1, "lease_token" = $2, "lease_expires_at" = $3, "updated_at`
- 6 calls, 495 ms total, 82.49 ms mean — `select * from "chatom_webhook_deliveries" where (("status" in ($1, $2, $3) and "next_retry_at" <= $4) or ("sta`
- 46732 calls, 146 ms total, 0.00 ms mean — `DEALLOCATE $1`

**D-SWEEP** (lock waiters max 0, deadlocks 0, WAL 2.1 MiB)

- 10026 calls, 284 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 6000 calls, 233 ms total, 0.04 ms mean — `select * from "chatom_attachments" where "chatom_attachments"."id" = $1 limit $2 for update`
- 1000 calls, 182 ms total, 0.18 ms mean — `update "chatom_webhook_deliveries" set "status" = $1, "next_retry_at" = $2, "last_error" = $3, "failure_class"`
- 1000 calls, 173 ms total, 0.17 ms mean — `update "chatom_webhook_deliveries" set "status" = $1, "lease_token" = $2, "lease_expires_at" = $3, "updated_at`
- 2 calls, 168 ms total, 83.79 ms mean — `select * from "chatom_webhook_deliveries" where (("status" in ($1, $2, $3) and "next_retry_at" <= $4) or ("sta`

**H-SEND-MANY** (lock waiters max 1, deadlocks 0, WAL 35.1 MiB)

- 3008 calls, 2307 ms total, 0.77 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 67655 calls, 1796 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 1504 calls, 1293 ms total, 0.86 ms mean — `insert into "chatom_messages" ("channel_id", "sender_type", "sender_id", "type", "content", "body", "status", `
- 1504 calls, 1187 ms total, 0.79 ms mean — `select "user_id" from "chatom_members" where "channel_id" = $1 and "left_at" is null and "notifications" = $2 `
- 21 calls, 1020 ms total, 48.58 ms mean — `select * from "chatom_webhook_deliveries" where (("status" in ($1, $2, $3) and "next_retry_at" <= $4) or ("sta`

**H-HOT-SEND** (lock waiters max 24, deadlocks 0, WAL 43 MiB)

- 11591 calls, 214677 ms total, 18.52 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 5797 calls, 24434 ms total, 4.21 ms mean — `select "user_id" from "chatom_members" where "channel_id" = $1 and "left_at" is null and "notifications" = $2 `
- 294288 calls, 7358 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 5796 calls, 4930 ms total, 0.85 ms mean — `insert into "chatom_messages" ("channel_id", "sender_type", "sender_id", "type", "content", "body", "status", `
- 5796 calls, 2561 ms total, 0.44 ms mean — `insert into "chatom_outbox" ("id", "event_id", "space", "topic", "event", "payload", "available_at", "status",`

**H-HISTORY** (lock waiters max 0, deadlocks 0, WAL 0 MiB)

- 1125 calls, 31650 ms total, 28.13 ms mean — `select * from "chatom_messages" where "channel_id" = $1 and "status" not in ($2, $3) and ("position" < $4 or (`
- 119791 calls, 2959 ms total, 0.02 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 1128 calls, 513 ms total, 0.46 ms mean — `select * from "chatom_messages" where "channel_id" = $1 and "status" not in ($2, $3) and "chatom_messages"."de`
- 141426 calls, 398 ms total, 0.00 ms mean — `DEALLOCATE $1`
- 4506 calls, 323 ms total, 0.07 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`

**H-CHANNEL-LIST** (lock waiters max 0, deadlocks 0, WAL 0 MiB)

- 115304 calls, 2962 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 1505 calls, 1999 ms total, 1.33 ms mean — `select * from "chatom_channels" where exists (select $3 from "chatom_members" where "chatom_members"."channel_`
- 119687 calls, 350 ms total, 0.00 ms mean — `DEALLOCATE $1`
- 380 calls, 121 ms total, 0.32 ms mean — `SELECT count(*) FILTER (WHERE NOT granted) FROM pg_locks WHERE database = (SELECT oid FROM pg_database WHERE d`
- 1619 calls, 40 ms total, 0.02 ms mean — `set search_path to "public"`

**H-REACTION-STORM** (lock waiters max 0, deadlocks 0, WAL 7.7 MiB)

- 118077 calls, 2970 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 2254 calls, 2771 ms total, 1.23 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 598 calls, 1975 ms total, 3.30 ms mean — `select emoji, count(*) as aggregate from "chatom_reactions" where "message_id" = $1 group by "emoji"`
- 146178 calls, 407 ms total, 0.00 ms mean — `DEALLOCATE $1`
- 4508 calls, 262 ms total, 0.06 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`

**H-POLL-VOTE** (lock waiters max 29, deadlocks 0, WAL 9.1 MiB)

- 2146 calls, 2423841 ms total, 1129.47 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 4292 calls, 6837 ms total, 1.59 ms mean — `select option_id, COUNT(*) as aggregate from "chatom_poll_votes" where "poll_instance_id" = $1 group by "optio`
- 140151 calls, 3527 ms total, 0.03 ms mean — `select * from "chatom_webhook_deliveries" where "chatom_webhook_deliveries"."id" = $1 limit $2`
- 1915 calls, 1109 ms total, 0.58 ms mean — `insert into "chatom_poll_votes" ("poll_instance_id", "user_type", "user_id", "option_id", "id", "created_at") `
- 2146 calls, 921 ms total, 0.43 ms mean — `insert into "chatom_receipts" ("actor_type", "actor_id", "operation", "target_key", "client_key", "fingerprint`

**H-PRESENCE-HEARTBEAT** (lock waiters max 0, deadlocks 0, WAL 0 MiB)

- 383 calls, 123 ms total, 0.32 ms mean — `SELECT count(*) FILTER (WHERE NOT granted) FROM pg_locks WHERE database = (SELECT oid FROM pg_database WHERE d`
- 468 calls, 21 ms total, 0.04 ms mean — `select exists (select $1 from pg_class c, pg_namespace n where n.nspname = current_schema() and c.relname = $2`
- 3 calls, 12 ms total, 3.94 ms mean — `SELECT queryid::text AS queryid, calls, total_exec_time, rows, shared_blks_hit, shared_blks_read, wal_bytes, l`
- 117 calls, 11 ms total, 0.09 ms mean — `select * from "chatom_outbox" where "status" in ($1, $2) and "available_at" <= $3 order by "available_at" asc `
- 117 calls, 8 ms total, 0.07 ms mean — `select * from "chatom_webhook_deliveries" where (("status" in ($1, $2, $3) and "next_retry_at" <= $4) or ("sta`

**H-MIXED** (lock waiters max 0, deadlocks 0, WAL 10.1 MiB)

- 2253 calls, 1696 ms total, 0.75 ms mean — `select * from "chatom_messages" where "channel_id" = $1 and "status" not in ($2, $3) and "chatom_messages"."de`
- 450 calls, 379 ms total, 0.84 ms mean — `insert into "chatom_messages" ("channel_id", "sender_type", "sender_id", "type", "content", "body", "status", `
- 450 calls, 353 ms total, 0.78 ms mean — `select "user_id" from "chatom_members" where "channel_id" = $1 and "left_at" is null and "notifications" = $2 `
- 6421 calls, 330 ms total, 0.05 ms mean — `select * from "chatom_members" where "channel_id" = $1 and "user_type" = $2 and "user_id" = $3 and "left_at" i`
- 7286 calls, 318 ms total, 0.04 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`

**H-NOISY-NEIGHBOUR** (lock waiters max 28, deadlocks 0, WAL 9 MiB)

- 3664 calls, 2034113 ms total, 555.16 ms mean — `select * from "chatom_benchb_channels" where "chatom_benchb_channels"."id" = $1 and "chatom_benchb_channels"."`
- 9160 calls, 2864 ms total, 0.31 ms mean — `select * from "chatom_benchb_channels" where "chatom_benchb_channels"."id" = $1 and "chatom_benchb_channels"."`
- 1832 calls, 1905 ms total, 1.04 ms mean — `insert into "chatom_benchb_messages" ("channel_id", "sender_type", "sender_id", "type", "content", "body", "st`
- 1748 calls, 1759 ms total, 1.01 ms mean — `update "chatom_benchb_channels" set "last_message_id" = $1, "updated_at" = $2 where "id" = $3`
- 2256 calls, 1006 ms total, 0.45 ms mean — `select * from "chatom_messages" where "channel_id" = $1 and "status" not in ($2, $3) and "chatom_messages"."de`

**H-LARGE-DOC** (lock waiters max 0, deadlocks 0, WAL 1.9 MiB)

- 75 calls, 300 ms total, 4.00 ms mean — `select * from "chatom_messages" where "channel_id" = $1 and "status" not in ($2, $3) and "chatom_messages"."de`
- 79 calls, 172 ms total, 2.17 ms mean — `insert into "chatom_messages" ("channel_id", "sender_type", "sender_id", "type", "content", "body", "status", `
- 375 calls, 121 ms total, 0.32 ms mean — `SELECT count(*) FILTER (WHERE NOT granted) FROM pg_locks WHERE database = (SELECT oid FROM pg_database WHERE d`
- 158 calls, 70 ms total, 0.45 ms mean — `select * from "chatom_channels" where "chatom_channels"."id" = $1 and "chatom_channels"."deleted_at" is null l`
- 79 calls, 63 ms total, 0.80 ms mean — `select "user_id" from "chatom_members" where "channel_id" = $1 and "left_at" is null and "notifications" = $2 `

**H-ATTACHMENT-UPLOAD** (lock waiters max 0, deadlocks 0, WAL 0.4 MiB)

- 154 calls, 161 ms total, 1.04 ms mean — `insert into "chatom_attachments" ("message_id", "type", "url", "size_bytes", "name", "meta", "state", "channel`
- 373 calls, 124 ms total, 0.33 ms mean — `SELECT count(*) FILTER (WHERE NOT granted) FROM pg_locks WHERE database = (SELECT oid FROM pg_database WHERE d`
- 154 calls, 24 ms total, 0.15 ms mean — `update "chatom_attachments" set "state" = $1, "updated_at" = $2 where "id" = $3`
- 154 calls, 21 ms total, 0.13 ms mean — `update "chatom_attachments" set "url" = $1, "storage_key" = $2, "updated_at" = $3 where "id" = $4`
- 468 calls, 20 ms total, 0.04 ms mean — `select exists (select $1 from pg_class c, pg_namespace n where n.nspname = current_schema() and c.relname = $2`
