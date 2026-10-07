# H3 accepted fix evidence

| H3 | [before/D-UNREAD.json](before/D-UNREAD.json), [after/D-UNREAD.json](after/D-UNREAD.json); C1/C4 | RALL total p95 82.446 -> 17.179 ms (-79.2%), throughput 47.28 -> 177.5/s. Individual unread R1K/RALL before 7.866/80.176 ms. Both paired series unstable; all repetitions/CVs retained. | confirmed | Exact range counts grow with backlog; old total also scans read history. Replace OR-null join with correlated range counts summed in one statement; PG index plan proves a seek. No cap/fan-out or eligibility change. Correct scale-contract. |

Same-host ci paired runs, warm-up 1s / duration 5s, >=3 repetitions, no profiler. Series remain unstable; no universal or full-catalog no-regression claim. Owner-directed affected checks and limitations: validation.json, validation-amendment.json, measurement-contract.json, verdicts.md.

- [before/D-UNREAD.json](before/D-UNREAD.json)
- [after/D-UNREAD.json](after/D-UNREAD.json)
- [checks/before-D-UNREAD.log](checks/before-D-UNREAD.log)
- [checks/after-D-UNREAD.log](checks/after-D-UNREAD.log)
