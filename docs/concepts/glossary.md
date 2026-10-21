---
title: Glossary
description: The words chatom uses, one meaning each.
---

# Glossary

The documentation, the PHP API and the wire contracts use these terms with exactly one meaning.

| Term | Meaning | Not to be confused with |
| --- | --- | --- |
| **Space** | A named chat configuration with its own tables, connection, id strategy and features. The `default` space is the ordinary messenger on the `chatom_*` tables. See [Spaces](/concepts/spaces). | A tenant row. |
| **Actor** | Anyone who takes part: a user, a bot, a guest. Your model implements `Actor`; the API refers to it with an `ActorRef` (provider type and id). | A membership or a viewer. |
| **Membership** | One actor's seat in one channel, with a role. The PHP model is `ChannelMember`. | The actor itself. |
| **Member** | An actor while it has an active membership. | A table or an identity model. |
| **Viewer** | The actor a read is rendered for. Authorization and per-viewer state are computed at read time. See [Per-viewer projection](/concepts/per-viewer-projection). | A stored identity. |
| **Channel** | A container of messages, addressed by id. A direct channel has exactly two members; a forum topic is a channel too. | |
| **Channel type** | A key such as `messaging`, `team` or `support` that sets the role grants and features of a channel. | A space. |
| **Message** | One entry in a channel. Its content is a [document](/concepts/documents-and-nodes). A forum post is a message. | |
| **Node** | A typed block inside a message document: a paragraph, a mention, a poll, a voice-message clip. Plugins add node types. | |
| **Operation** | A write (send, edit, add member, react) that runs through an ordered [pipeline](/advanced/pipelines) in one transaction. | |
| **Outbox** | The table where an operation records its events in the same transaction; delivery happens after commit. | A queue. |
| **Plugin** | The registration unit of a feature package: its config, schema, nodes, stages and routes. | A Composer package (one package ships one plugin). |
| **Engine** | The core Composer package, `axiomasoft/chatom`. | |
| **Full stack** | The engine `axiomasoft/chatom` with `axiomasoft/chatom-attachments` and `axiomasoft/chatom-webhooks` installed, plus broadcasting and presence. | Search, forum, poll, voice-message. |

JSON columns use Laravel's `$table->json()`, which is `json` (not `jsonb`) on PostgreSQL.

Table and wire shapes live in the [data model](/reference/data-model), the [REST wire contract](/reference/rest-wire)
and the [events wire contract](/reference/events-wire).
