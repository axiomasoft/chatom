# P10.1 — review disposition

Original independent verdict: **findings:5**, Grok 4.7/high. This is the single broad review requested by the owner; no independent GREEN re-review is claimed. Original full-work.diff/files.json/prompt.md/verdict.md remain the reviewed snapshot and report. launch-receipt.json records the same-session configuration correction to the requested 500k window and the native result; original user/project Grok configs were restored.

| Finding | Disposition | Correction / evidence |
|---|---|---|
| R1 P1 typed-actor event-ID collision | Repaired | Membership/read/reaction-remove facts use existing operation IDs in outbox and broadcast; bootstrap uses the persisted membership-row event ID carried by MembershipMutation. IDs stay <=64 bytes. ActorEventConformanceTest executes actual user:1/bot:1 bootstrap, roles, reads, reactions, remove/rejoin and proves 13 distinct facts and 13 webhook deliveries with matching realtime IDs. |
| R2 P2 poll ID / revision | Repaired | extension.updated and viewer.extension_state use operation ID; schema version stays in data.version; no fake resource revision in realtime or outbox. Two real consecutive votes produce distinct IDs, matching delivery IDs and no chatomrevision. |
| R3 P2 presence audience ID | Repaired | New ID for each channel audience; broadcast name uses EventFamilyRegistry::type. Multi-space/multi-channel transition test proves six unique source+id pairs. |
| R4 P2 offline last seen | Repaired | Capture lastSeen before forget and pass it into emission. Online/offline payloads retain the previous heartbeat timestamp. |
| R5 P3 cache format assertion | Repaired | DefinitionsCacheTest expects format 7; format invalidation behavior stays tested. |

Repair verification: reviewed-regressions log has 17 passed / 321 assertions, covering all review scenarios plus cache invalidation. The broader required carriers are recorded in ../P10.1-validation/completion.md after they finish. Original verdict's incomplete/stale log limits remain honest historical observations, not current GREEN evidence.

The shared-ID check also exposed the adjacent deletion producer using pre-delete expected revision while realtime used the committed revision. Align its outbox ID with committed revision and assert identity parity for actual captured webhook events that also have a realtime producer. No ID is generated inside wrap().

Foreign baseline note: the reviewer observed old concatenated event IDs exceeding 64 bytes on PostgreSQL. Changed collision-prone formulas use short operation IDs (max57 bytes); tests enforce the bound. P10.1 does not migrate DB column types or claim a complete PostgreSQL suite run.
