---
title: Privacy and retention
description: What chatom keeps, what it deletes, and what a revoked member or webhook receiver can still see.
---

# Privacy and retention

<!-- source: packages/core/src/Internal/Console/PruneCommand.php, packages/core/modules/webhooks/config/chatom-webhooks.php, packages/core/src/Messages/Internal/Services/RecoveryService.php, packages/core/modules/webhooks/src/Data/Secret.php -->

chatom stores chat data in your database and has no retention window for messages. This page lists the limits
you need to know when you write a privacy policy or answer a deletion request.

## Retention

- **Messages are kept until you delete them.** A deleted message is a soft delete: the row stays as a tombstone
  without content. chatom has no automatic message expiry; delete or archive old data with your own job.
- **`chatom:prune`** deletes only delivery bookkeeping: settled outbox rows and finished webhook deliveries older
  than the retention window, `webhooks.retention_days` (default 30) or `--days`. A core-only installation has no
  delivery tables, so there is less to prune. It never deletes messages.
- **`extra_data`** on channels and messages is your JSON. chatom stores it and does not interpret it, so it is
  your responsibility what goes in it.

## Access after revocation

- **Removed members** lose REST access at once, because every request checks the live membership. A realtime
  subscription that is already open is authorized by your `routes/channels.php` and stays open until the client
  reconnects. A client that recovers a channel it no longer belongs to gets `disposition: clear` and drops the
  channel from its store.
- **Bytes already delivered stay delivered.** A webhook audience is checked right before each HTTP request, but a
  delivery that already happened cannot be recalled.

## What the audit and diagnostics record

`chatom:doctor` output and repair audit records use fixed codes and allow-listed keys. They hold no message
bodies, secrets, actor ids or URLs with credentials. Forum moderation (hide, restore, accept) is audited without
moderator notes.

## Webhook secrets

Signing keys are `Secret` values that cannot be serialized or printed by accident, kept in a replaceable
encrypted store. See [Secret storage](/packages/webhooks/outbox-and-relay#secret-storage) for rotation and
integration with a key management service.
