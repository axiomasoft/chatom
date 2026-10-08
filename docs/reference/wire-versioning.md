---
title: Wire versioning
description: Compatibility rules for events, REST, problems and webhook delivery.
outline: [2, 3]
---

# Wire versioning

The compatibility boundary starts at `1.0.0-rc.1`, including release candidates. Wire formats are public contracts under [SemVer](/reference/semver-policy). The [generated AsyncAPI](./contracts/asyncapi.json) and [OpenAPI](./contracts/openapi.json) documents describe the current contracts; this page defines how they may evolve.

## Additive and breaking changes

| Change | Release classification |
| --- | --- |
| Add an optional field without changing existing fields | MINOR |
| Add a new event type, problem code or REST operation | MINOR |
| Remove or rename a declared field | Breaking |
| Change a field's type, requiredness or meaning incompatibly | Breaking |
| Change an existing status, operation behavior or recipient guarantee | Breaking |
| Add or remove a value from a declared closed wire enum | Breaking |
| Change human-readable problem detail without changing machine meaning | PATCH |

Consumers must ignore unknown fields and event types and accommodate new problem codes. Published object schemas remain open to additive fields. That openness does not permit producers to change declared meanings; producer conformance checks still reject undeclared output fields.

The problem-code registry is extensible under the dedicated rule below: its generated enum inventories today's codes rather than forbidding future codes. Closed domain enum fields retain their separate compatibility rule.

For example, optional nullable message `sender_kind` is additive: older messages may omit it, existing `sender` stays an ActorRef, and no event type or schema identifier changes.

## Event representations

For v1, the event type is `chatom.<wire-key>` and `dataschema` is `urn:chatom:event:<type>:1`. Additive changes keep both identifiers. The schema version is a major representation version, not an additive counter or resource revision.

A breaking event data change introduces a new type `chatom.<wire-key>.v<N>` and a new `dataschema`, for example:

```text
chatom.message.created.v2
urn:chatom:event:chatom.message.created.v2:2
```

Introducing that separate representation can be MINOR when the existing representation and delivery guarantee remain available. The old type continues to be published throughout 1.x; removing it requires MAJOR and the documented deprecation window. Changing an existing type in place is breaking even if its schema document was updated.

The `.v<N>` naming rule is implemented. There is no dual-publish flag or v2 representation in the current release. The first v2 must introduce the dual-publication mechanism and its flag together with the new representation, preserving the old publication through 1.x. This is a future implementation obligation, not a switch consumers can enable today.

An envelope change that cannot coexist compatibly likewise requires a MAJOR. `chatomrevision` tracks the affected resource, `chatomposition` tracks channel ordering, and a node's `data.version` tracks its own schema; none substitutes for event schema identity.

## REST operations and paths

A new operation at a new relative path or HTTP method is additive if existing operations keep working. Changing the path or method of an existing operation, requiring new input, rejecting previously accepted input, or changing its response semantics is breaking. A new path does not authorize removal of the old one.

Hosts choose the mount prefix, including any API-major segment. Within a compatible line, preserve route names, relative paths, accepted input and existing output fields. A MAJOR may introduce a new mount/version and migration instructions.

Endpoint removal follows the [deprecation policy](/reference/semver-policy#deprecation-policy): announce at least one MINOR before removal, remove only in MAJOR, and provide `Deprecation`, `Sunset` and a migration `Link` when deprecating an endpoint. These are obligations for a future deprecation, not headers emitted on every current request.

## Problem codes

Problem `code` is the machine identity; `type` is `urn:chatom:problem:<code>`. New codes and optional extra fields are additive. Removing or renaming a code, changing its meaning or mapped status, or changing the Problem Details structure is breaking. Human-readable `detail` wording is not a machine contract. The `reason` refinement is open-ended, so consumers must handle unknown refinements.

Use the generated OpenAPI problem schemas and error-code components for the current catalog. PHP exception class names do not determine wire identity.

## Webhook headers and signatures

Required `webhook-id`, `webhook-timestamp` and `webhook-signature` follow Standard Webhooks v1. Changing their meanings, the signed input, secret decoding, signature algorithm or version format incompatibly is breaking. Additional optional informational headers are additive; `chatom-delivery-id`, `chatom-endpoint-revision` and `chatom-key-version` are unsigned and must not be treated as authenticated identity.

The body remains the CloudEvents envelope. Event representation rules apply to webhook bodies as well as realtime. Key rotation changes signing keys, not the event schema: receivers may verify either signature during grace. See [Webhooks](/packages/webhooks/outbox-and-relay) for exact bytes, secret format and reference verifier examples.

## Consumer obligations

- Dispatch by the envelope's `type`; ignore unrecognized fields and types.
- Deduplicate event publications by `(source, id)`. Webhook receivers verify first, then deduplicate `webhook-id` within their consumer scope; retries and redrive retain it.
- Accept unknown problem codes and open refinements without parsing human detail.
- Use resource revisions and channel positions for convergence, rather than schema versions.
- Accept missing optional `sender_kind`, and keep provider identity separate from actor category.

Receivers must not deduplicate different facts by resource ID or message body. Old and new major event representations need their own handling during a future dual-publication window; their payloads must not be merged by assuming identical shapes.
