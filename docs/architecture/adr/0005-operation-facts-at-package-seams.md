---
title: Operation facts at package seams
---

# ADR-0005: Operation facts at package seams

Status: accepted, 2026-09-29. The owner asked for an examined, coherent solution to a conflict: a feature package needed an operation fact that only an internal type carried.

The operation blackboard indexes facts by their concrete class. Project stages in attachments need the stored message ID and hydrate their contributed relation on the same message instance returned by send. The proposed internal `SentMessage` cannot be imported across the package seam under L3.

`Messages\Pipeline\SentMessage` is a public caller SPI containing the existing public `Messages\Models\Message` model. Core publishes it once after Persist succeeds. Project consumes it within the transaction; AfterCommit consumes it after the outer commit. Receipt replay supplies the result to the caller and skips contributed effects. The wrapper fixes the model reference; it does not promise immutable model state or authorize writes to core-owned tables. Attachments writes its own rows and hydrates its own relation.

Three alternatives were examined independently. An ID projection loses relation hydration on the returned instance and needs another read/refresh interface. A full view created at Persist is incomplete before Project contributions; introducing both identity and completed-view facts expands the surface and mapping responsibilities. An interface over an internal fact needs polymorphic lookup and ambiguity rules that the exact-class blackboard does not have. An accessor over the internal fact adds a forwarding layer without another implementation. The public model-backed fact preserves the already adopted model SPI and send return contract with one typed entry point.

Internal commands, lock contexts, transition codes/results, receipts and finishers remain internal. In particular, the generic `TransitionOutcome(object)` is not a companion contract. Committed effects (AfterCommit stages) must consume deliberately typed public projections using existing public views/event payloads, produced after Project; they must not import internal commands or transaction results. Broadcasting can read send metadata from `SentMessage` and `OperationContext`. This rule constrains later AfterCommit stages; it adds none itself.

Acceptance: public classification and manifest checks, L3 with its negative control, attachment return hydration, atomic rollback, replay suppression, distinct nested contexts, and unchanged event payload fixtures. No architecture allowlist exception or alias is introduced.
