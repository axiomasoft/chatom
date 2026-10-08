---
title: Privacy and redaction
description: Retention, entitlement and redaction limits that chatom documents and tests.
release_truth: mixed
---

# Privacy and redaction

Cookbook only. No new retention SLA.

| Limit | What is true | What is not |
| --- | --- | --- |
| Webhook audience | Rechecked before HTTP. Later rights do not unsend bytes | `delivered` means the current viewer may see the body |
| Recovery snapshot | `replace` or `clear`. Omits revoked / foreign-space content | The snapshot is an incremental event log |
| Doctor / repair audit | Closed enums and allow-listed A24 keys. No bodies, secrets, actor ids, URLs with userinfo | Metrics may carry payload text |
| Message retention | Core does not promise `DROP PARTITION` or a retention window ([Data model](/reference/data-model)) | `chatom:prune` deletes chat history |
| Prune | Settled outbox / terminal deliveries past `webhooks.retention_days` on the **delivery** tables | Engine-only install has no delivery tables |
| `extra_data` | Host-owned JSON escape hatch. Core does not decide from it | Documented as PostgreSQL `jsonb` (it is `$table->json()` → `json`) |
| Viewer | Authorization-time projection, not a stored identity ([Glossary](/concepts/glossary)) | A `viewers` table |

Forum hide, restore and accept emit `AUD-MODERATE` without moderator notes.

Webhook signing keys have an opaque, non-serializable value object and a replaceable encrypted
store. See [Secret storage](/packages/webhooks/outbox-and-relay#secret-storage) for rotation, audit and KMS/Vault integration.
