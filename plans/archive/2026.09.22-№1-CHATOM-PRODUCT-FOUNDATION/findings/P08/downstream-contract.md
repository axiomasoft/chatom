# P08 downstream companion contract

Current handoff from P08 to P09–P12, verified in the 2026-09-25 worktree. See `evidence-index.md` and [`A06`](../execution-audits/A06.md) for the named tests and environment. Compatibility mode is `migration/deprecation`.

| ID | Guarantee | Rerun trigger |
|:--|:--|:--|
| DATA-TOPIC / DATA-POST / DATA-ACTOR | Forum topic is the channel id; post is the message id; `accepted_by_member_id` retains its name and stores the actor key | Identity, accept action or migration change |
| COMP-ACT / FEAT-09 | Forum same-value vote is `unchanged`; `0` explicitly clears it. Poll same-option revote is also unchanged | Vote action or client control change |
| DATA-PANEL / A11 | One forum topic table per connection; named forum connection owns all forum sidecars and transactions | Panel connection/configuration change |
| DATA-RANK / A13 | Hot/top cursor uses the fixed-width rank key plus channel id. Feed is live | Ranking/order change |
| MEDIA-STATE | Upload stages an addressable key, validates bytes and probe, then finalizes only an authorized token. Sweep retries crash cleanup | Storage driver, staging or sweep change |
| MEDIA-PURGE | Physical purge waits for pending/leased delivery, allows suppressed, deletes blob and metadata; failed delete retries | Delivery or purge transition change |
| CONTENT-WRITE | Unknown nodes and unsafe URLs fail writes; unknown stored nodes render as inert text | Document schema or renderer change |
| DATA-JSON | PostgreSQL `$table->json()` remains `json`; forum text index is `tsvector`/GIN | Grammar, docs or search DDL change |
| COMP-ABSENCE | Engine boots without forum/poll/voice or extracted companions; packed installs prove declared combinations | Package graph/provider change |

P09 may move companion bytes only behind public core contracts and must preserve published migration names, table owners and identities. P10 may rely on the race and rank-key correctness evidence, while query-plan tuning and repair tooling remain its own work. P11 may document the safe content and install flows; the installation guide now states the correct PostgreSQL JSON type. P12 may use the packed receipts and upgrade traces as local artifact evidence; publishing and tags need their own release checks.

Do not infer that a root Pest run proves independent installation, that a foreign key alone prevents a taxonomy cycle, that a database rollback removes a blob, or that a live cursor is a stable snapshot. The local PostgreSQL receipts are on test databases, and PHP 8.2 receipts predate the owner's PHP 8.3 support-floor change.
