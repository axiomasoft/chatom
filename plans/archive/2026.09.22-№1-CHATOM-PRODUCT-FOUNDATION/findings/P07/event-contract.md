# P07.4 event envelope and audience

D22 envelope is the live broadcast and webhook body. Stored outbox rows stay the
flat shared payload. `DeliverWebhook` wraps that payload at send time. Wire keys
stay the `WebhookEvent` names. P06 family `message.sent` is wire `message.created`,
`message.edited` is `message.updated`, and `messages.read` is `message.read`.

## Registry

Each P06 family has one row in `EventFamilyRegistry`: kind, audience, webhook
bit, schema file, schema version, revision scope, and recovery. Viewer families
`viewer.read` and `viewer.extension_state` are not webhook families. Presence and
typing are ephemeral and are not recovered. `message.sending` is in-process and
is not serialized onto a wire.

## Identity

| Field | Meaning |
|:--|:--|
| `event_id` | Durable fact id, reused by broadcast and webhook |
| `version` | Schema version of `data` |
| `resource_revision` | Entity revision |
| `channel_position` | Channel history position |
| checkpoint | Not an event field. `chatom-recovery.v1…` stays on the snapshot |

`occurred_at` is observability. Unknown wire keys are ignored. A known key with
a shape the schema rejects fails closed.

## Audience

Shared `data` drops `unread_count` and `viewer_state`. Those fields exist only
on the viewer projection. Integration endpoints have no viewer.

## Migration

Mode is `migration/deprecation`. The previous flat broadcast object is now
`data`. Envelope fields `event`, `event_id`, `version`, `occurred_at`, `panel`,
`actor_id`, and `origin` are additive around that object. Webhook HTTP bodies
gain the same envelope; HMAC still signs the raw body. Consumers that read the
old top-level resource fields must read `data` until a later major removes the
window. No event key was renamed.
