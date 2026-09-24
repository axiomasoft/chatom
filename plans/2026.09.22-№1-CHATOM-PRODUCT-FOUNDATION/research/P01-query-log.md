# P01.1 query log

Session: 2026-09-23. Existing plan research (`research/query-log.md` R01–R15, `research/sources.md` S01–S42) is reused, not repeated. This log records only P01.1 discovery.

Perplexity is discovery provenance. It is not a normative citation. Every external claim used below was either already `D` in `research/sources.md` or re-read at an official URL in this item.

## Queries

| ID | UTC | Tool | Status | Question rows | Verbatim query | Returned source URLs | Truncation / error |
|:--|:--|:--|:--|:--|:--|:--|:--|
| P01-Q01 | 2026-09-23T04:58:00Z | Perplexity `search` | ok | Q-P01-010, Q-P01-016, Q-P01-012 | Primary official URLs only (not summaries) for: PostgreSQL 16 transaction isolation and how snapshot visibility relates to commit order versus sequence allocation; Laravel 12 service container scoped versus instance lifetime for nested calls inside one request or job; Matrix Client-Server API transaction identifiers for retries. List trade-offs of using each as a comparison, not a prescription. Do not recommend a best chat architecture or copy a complete protocol. | `https://www.postgresql.org/docs/16/transaction-iso.html`; `https://www.postgresql.org/docs/16/functions-sequence.html`; `https://laravel.com/docs/12.x/container`; `https://spec.matrix.org/v1.16/client-server-api/` (txnId / PUT send path) | Table of claims returned; URLs inferred from named official docs then fetched directly. No market survey. |

No second Perplexity query: remaining D01–D15 / F01–F10 / F14 questions have local P00 evidence plus already-verified S01–S42, or are explicit bounded unknowns.

## Direct fetches this item

| ID | UTC | URL | HTTP / tool | Used by | Result |
|:--|:--|:--|:--|:--|:--|
| P01-F01 | 2026-09-23T04:58:20Z | `https://www.postgresql.org/docs/16/transaction-iso.html` | Cursor WebFetch ok | Q-P01-016 | Read Committed = per-statement snapshot; Repeatable Read = transaction-start snapshot. Version 16, matching CI Postgres 16 rather than `current` (18). |
| P01-F02 | 2026-09-23T04:58:20Z | `https://www.postgresql.org/docs/16/functions-sequence.html` | Cursor WebFetch ok | Q-P01-016 | `nextval` values are not reclaimed on abort; sequences are not gapless; not a commit-order watermark. |
| P01-F03 | 2026-09-23T04:58:20Z | `https://laravel.com/docs/12.x/container` | Cursor WebFetch ok | Q-P01-010 | `scoped` is request/job lifecycle; `instance` always returns the given object. Nested send inside one lifecycle is not a new scoped flush. |
| P01-F04 | 2026-09-23T04:58:20Z | `https://spec.matrix.org/v1.16/client-server-api/` (`txnId` / PUT send) | Cursor WebFetch ok | Q-P01-012 | Client txnId is retry identity for one device+endpoint; not a Chatom protocol. |

## Rejected leads

- `pg_xact_commit_timestamp` / `track_commit_timestamp` as a product ordering axis: vacuumed, optional, not a public watermark. Do not copy.
- Matrix Client-Server protocol, federation, or event-store as Chatom requirements.
- Any “best chat architecture” from the Perplexity synthesis.

## Reconciliation

Query count in this file: 1 Perplexity + 4 direct fetches. Source register P01-S01–P01-S04 match those four URLs. No generic market survey.
