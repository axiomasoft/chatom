---
title: Privacy and redaction
description: Retention, entitlement and redaction limits already proven by P06, P08 and P10.
release_truth: mixed
---

# Privacy and redaction

Cookbook only. No new retention SLA.

| Limit | What is true | What is not |
| --- | --- | --- |
| Webhook audience | Rechecked before HTTP. Later rights do not unsend bytes (P06) | `delivered` means the current viewer may see the body |
| Recovery snapshot | `replace` or `clear`. Omits revoked / foreign-panel content (P06.5) | The snapshot is an incremental event log |
| Doctor / repair audit | Closed enums and allow-listed A24 keys. No bodies, secrets, actor ids, URLs with userinfo (P10) | Metrics may carry payload text |
| Message retention | Core does not promise `DROP PARTITION` or a retention window ([Data model](/reference/data-model)) | `chatom:prune` deletes chat history |
| Prune | Settled outbox / terminal deliveries past `webhooks.retention_days` on the **delivery** tables | Engine-only install owns those tables (see RED `DOC-CORE-MIGRATION-TABLES`) |
| `extra_data` | Host-owned JSON escape hatch. Core does not decide from it | Documented as PostgreSQL `jsonb` (it is `$table->json()` → `json`) |
| Viewer | Authorization-time projection, not a stored identity ([Glossary](./glossary)) | A `viewers` table |

Forum hide/restore/accept emit `AUD-MODERATE` without moderator notes (P10.3).
