---
title: Monitoring
description: What to watch in a running chatom installation — doctor findings, backlog and age of the outbox, dead deliveries, projection drift and the telemetry signals chatom emits.
---

# Monitoring

<!-- source: packages/core/src/Diagnostics/Internal/Services/DoctorReportBuilder.php, packages/core/modules/webhooks/src/Internal/Plugin/WebhookBacklogDoctorSlice.php, packages/core/src/Telemetry/Signals.php, packages/core/src/Telemetry/Enums/SignalName.php, packages/core/src/Telemetry/Contracts/SignalRecorder.php -->

chatom gives you two monitoring surfaces: a read-only health report you can poll, and a small set of telemetry signals that you route into the metrics system you already run. chatom does not ship an exporter, a dashboard or alert rules; you decide those.

## The health report

```sh
php artisan chatom:doctor --format=json --space=default
```

The report is read-only. It never writes to the database and leaves secrets, signing keys and message bodies out. The JSON has `ok`, `space`, `generated_at`, a list of `findings` and one entry per slice with its numbers. The command exits `0` when `ok` is true, that is when no finding has the `error` severity. Warnings do not change the exit code, so alert on the findings, not on the exit code alone. An exit status of `0` also does not mean your workers are running.

| Slice | What it checks |
| --- | --- |
| `DOC-CONFIG` | The configured telemetry and audit recorder classes exist. |
| `DOC-CONNECT` | The space's database connection answers. |
| `DOC-SCHEMA` | The live schema matches the compiled one (findings are named `schema.<kind>`). |
| `DOC-INDEX` | The indexes that serve the hot queries exist. |
| `DOC-BACKLOG` | Outbox and delivery backlog (needs the webhooks package). |
| `DOC-DRIFT` | Denormalized counters still agree with the rows they summarize. |
| `DOC-STORED` | Stored values that predate a write rule, such as extension pointers that name a class instead of a morph alias. |
| `DOC-WORKER` | `chatom:relay` and `chatom:prune` are on the scheduler. |

### Findings worth alerting on

| Code | Severity | Meaning | What to do |
| --- | --- | --- | --- |
| `DOC-CONNECT-001` | error | The connection probe failed. Database slices are skipped. | Check the database and the space's connection name. |
| `DOC-CONFIG-001`, `DOC-CONFIG-002` | error | A configured recorder class does not exist. | Fix `chatom.operations`. |
| `DOC-INDEX-001` | error | A hot-path index is missing. | Run `chatom:schema:status` and sync the schema. |
| `schema.*` | error, or warning for `*-unverified` | Live schema differs from the expected one. | See [Schema commands](/operations/schema). |
| `DOC-BACKLOG-001` | warning | Dead-letter deliveries exist. | Inspect and redrive; see [Recovery](/operations/recovery). |
| `DOC-DRIFT-001` | warning | The member count of a channel disagrees with its active members. | Dry-run `chatom:repair`; see [Recovery](/operations/recovery). |
| `DOC-STORED-001` | info | Stored extension rows name their source by class name instead of a morph alias. | They keep reading as stored; update `source_type` to the model's morph alias by hand. |
| `DOC-WORKER-010` | info | `chatom:relay` is not scheduled. | Schedule it when you use webhooks; see [Run workers](/guides/run-workers). |

Codes ending in `-010` are informational: a capability is off or a companion package is not installed.

The `DOC-BACKLOG` slice reports `due`, `leased`, `dead`, `suppressed` and `outbox_age_seconds`. A growing `due` count with a rising `outbox_age_seconds` means the relay or the queue workers are not keeping up. `leased` that never falls points at crashed workers: the relay re-dispatches expired leases on its next tick.

Do not paste doctor output that contains seeded or production content into public issues. See [Diagnosis](/operations/diagnosis) for how to read the report during an incident.

## Telemetry signals

Core emits signals through `Chatom\Telemetry\Contracts\SignalRecorder`. The default recorder does nothing. To collect them, implement the interface (`count()`, `gauge()` and `trace()`) and name your class in `chatom.operations.signal_recorder`:

```php class=illustrative
// config/chatom.php
'operations' => [
    'signal_recorder' => App\Telemetry\ChatomSignals::class,
    'audit_recorder' => null,
],
```

The set of signals is closed, and so are their labels. Labels come from fixed enums, never from message content, ids or user input, so a recorder cannot create unbounded label cardinality.

| Signal | Kind | Labels | Use |
| --- | --- | --- | --- |
| `SIG-SEND-OUTCOME` | counter | `operation`, `outcome` | Send results: created, replayed, rejected, conflict. A rising `conflict` count points at clients reusing keys. |
| `SIG-OUTBOX-AGE` | gauge and counter | `outcome` | Age of the oldest due outbox row, and how many are due. Emitted each time the doctor backlog slice runs, so schedule `chatom:doctor` to sample it. |
| `SIG-DELIVERY-ATTEMPT` | counter | `outcome`, `failure_class` | Webhook attempt results: delivered, retryable, dead, suppressed. |
| `SIG-DLQ` | counter | `failure_class` | Deliveries that reached the dead-letter state. |
| `SIG-PROJ-DRIFT` | counter | `projection` | A projection (such as member count) was found out of step with its source, by the doctor or by a repair run. |
| `SIG-RECOVERY-FAIL` | counter | `outcome` | A recovery snapshot request was refused (`unauthorized`) or carried a checkpoint that was not accepted. |
| `SIG-AFTER-COMMIT-FAIL` | counter | `operation` | A step after commit failed. The write is stored; the side effect may be missing. |
| `agents.loop_stopped` | counter | none | An agent was stopped by the loop guard. |
| `SIG-CORR` | trace | none | Correlation of an operation id with the operation, for traces. |

Traces carry correlation ids but redact bodies, secrets, tokens and viewer projections.

## A starting set of alerts

| Alert | Source |
| --- | --- |
| `ok` is false | `chatom:doctor`, on a schedule |
| Any `DOC-BACKLOG-001` finding | `chatom:doctor` |
| `outbox_age_seconds` above your delivery target | `chatom:doctor` or `SIG-OUTBOX-AGE` |
| Any increase in `SIG-AFTER-COMMIT-FAIL` | recorder |
| `SIG-DLQ` increases | recorder |
| `SIG-PROJ-DRIFT` increases | recorder |

Tune thresholds against your own traffic. The numbers in [measured performance](/reference/performance) are not targets for your host.

## Audit records

The audit recorder (`chatom.operations.audit_recorder`) persists privacy-safe rows on the application connection. It is separate from telemetry and answers "who did what", not "how is the system doing".

## Related

- [Diagnosis](/operations/diagnosis)
- [Recovery](/operations/recovery)
- [Run workers](/guides/run-workers)
