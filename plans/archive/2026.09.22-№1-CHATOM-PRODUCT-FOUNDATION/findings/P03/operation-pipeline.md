# P03.2 operation context and mandatory pipeline

**Item:** P03.2
**Date:** 2026-09-23
**Affirms:** D07

## Passing mechanism

`SendMessagePipeline` constructs a per-send `SendContext` that holds an immutable
`OperationContext` (operation id, panel id, connection name, actor, channel id).
Pipe constructors receive that `SendContext` via `container->make($class, ['context' => $context])`.
The context is **not** installed with `Container::instance`. Nested `MessageService::send`
builds a second pair of objects; the outer pipes keep the outer instance.

`connection` is the compiled panel connection (`Panel::connectionName()`), frozen at compile from `Panel::connection()` or `database.default`.

## Mandatory stages

Before `DB::transaction`, the composed FQCN list must contain, in order:

1. `ValidateContent`
2. `AuthorizeSender`
3. `PersistMessage`

Omission or reordering throws `InvalidPipelineException` and no pipe runs.
Type/panel extra pipes remain append-only named slots after the base list (or after a
full panel replacement that still includes the three stages).

## REG-CH-001 / REG-CH-004

Promoted to green. Nested send returns its own message. Override without persist is
rejected before the recorder pipe runs.
