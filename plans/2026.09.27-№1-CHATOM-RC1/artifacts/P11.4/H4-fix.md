# H4 accepted fix evidence

| H4 | Before/after D-REACTION-STORM results and [profiles](profiles/); C1/C4/C5 | On transactional 100k-reaction fixture, summaryFor 876/1304 wall samples (67.18%) before, absent after; projection after 34/376 (9.04%). ci remove p95 262.094 -> 116.091 ms (-55.7%), throughput 110.89 -> 165.76/s. CI series unstable. | confirmed | Adjust only affected emoji under existing message/channel locks. No-op transitions do not project; zero emoji removed. Full aggregation remains for repair/read APIs. |

Same-host ci paired runs, warm-up 1s / duration 5s, >=3 repetitions, no profiler. Series remain unstable; no universal or full-catalog no-regression claim. Owner-directed affected checks and limitations: validation.json, validation-amendment.json, measurement-contract.json, verdicts.md.

- [before/D-REACTION-STORM.json](before/D-REACTION-STORM.json)
- [after/D-REACTION-STORM.json](after/D-REACTION-STORM.json)
- [profiles/D-REACTION-STORM-wall.speedscope.json](profiles/D-REACTION-STORM-wall.speedscope.json)
- [profiles/D-REACTION-STORM-after-wall.speedscope.json](profiles/D-REACTION-STORM-after-wall.speedscope.json)
