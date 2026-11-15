---
title: "ADR-0014: Receipt-only action replay"
description: A committed-receipt read for node actions, its additive route and event id, and the internal contracts that keep it fail-closed.
---

# Receipt-only action replay

Accepted, 2026-11-15. Decision `D-review2026-11-15` supplements [ADR 0011](0011-core-conformance-contract.md) and [ADR 0013](0013-review-owner-read-ports.md). It records the acceptance repair of `e488187d`; it does not reopen historical phase work or the frozen baselines.

## Problem

A client that sends a node action can receive another actor's `extension.updated` broadcast while its own request is in flight. The response carries the actor projection, the broadcast carries shared data, and the broadcast `version` is a definition version, not a commit sequence. The client therefore cannot order the two, and a delayed response could overwrite the newer shared state.

## Decision

| Addition | Classification | Necessity |
| --- | --- | --- |
| `POST messages/{message}/nodes/{instance}/actions/replay` (`chatom.nodes.actions.replay`) | wire, additive | The client asks for the current actor projection of an action that already committed. It accepts the same body as the action route, requires a client key, rechecks access and never runs domain work. A missing receipt, another actor, node version, action or value is refused. |
| Optional `event_id` on action and replay responses | wire, additive | The committed outbox event of the action, `null` for an unchanged action. The client compares it with broadcast ids instead of guessing; older servers omit it and the client falls back to a recovery gap. |

Reusing the ordinary action route with a flag was rejected: a replaceable receipt store that ignores the flag would run the action again. A general read-only action projection was rejected: it needs an action identity and a contract for handlers that cannot replay, which no caller requires.

## Internal contracts

These types stay internal to core. They make the replay path fail closed when a configured store, strategy or gate does not support it.

| Type under `Chatom\Operations\Internal\` | Purpose |
| --- | --- |
| `Contracts\CommittedReceiptReader` | Read an existing committed receipt inside the caller's transaction without claiming or resuming it. |
| `Pipeline\Contracts\CommittedReceiptCommand` | Mark a command that requires an existing receipt instead of running domain work. |
| `Pipeline\Contracts\CommittedReceiptGate` | A receipt gate that refuses such a command unless the result is a committed replay. |
| `Pipeline\Contracts\CommittedReceiptStrategy` | A receipt strategy whose replay path is a read-only projection. |

`OperationRunner` and `StoreReceiptGate` refuse a committed-only command when the policy, gate or store lacks these capabilities, and refuse any outcome in which the work ran.

## Evidence

`tests/Integration/ExtensionActionReviewFixesTest.php` proves that two actors sharing a key receive distinct event ids matching their broadcasts, and that replay returns the original id without a new mutation while refusing another actor and a missing key. Route, OpenAPI and REST Golden conformance cover the route; the core JS client tests cover the in-flight comparison and the recovery fallback.
