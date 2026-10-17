---
title: Run workers
description: Which queue workers and scheduled commands a chatom installation needs, and how to schedule the relay, pruning and sweeps.
---

# Run workers

<!-- source: packages/core/modules/webhooks/src/Internal/Console/RelayCommand.php, packages/core/src/Internal/Console/PruneCommand.php, packages/core/modules/attachments/src/Internal/Console/SweepAttachmentsCommand.php, packages/core/modules/forum/src/Internal/Console/RerankTopicsCommand.php, packages/core/src/Diagnostics/Internal/Services/DoctorReportBuilder.php -->

chatom does a lot synchronously, but some work belongs in the background. No chatom package registers schedule entries for you: add the ones you need to your application's scheduler. `chatom:doctor` reports a missing relay tick.

## What needs a worker

| You use | Run | Why |
| --- | --- | --- |
| Webhooks | `php artisan queue:work`, a scheduled `chatom:relay` and `chatom:webhooks:retry` | Delivery attempts are queue jobs. The relay (core) finishes open outbox intents; the retry sweep re-dispatches retries that are due. |
| Any consumer of the outbox | scheduled `chatom:relay` | Completes the open intents of every `OutboxConsumer`, with or without webhooks. |
| Agents (bots) | `php artisan queue:work` | An agent handler runs as a queued job after the triggering send commits. Use a shared cache so the unique-job lock holds across workers. |
| Attachments | scheduled `chatom:attachments:sweep` | Removes abandoned uploads. |
| Forum | scheduled `chatom:forum:rerank` | Recomputes hot and top scores of changed topics. |
| Any installation | scheduled `chatom:prune` | Removes settled outbox rows and finished deliveries past the retention window. |

A core-only installation with synchronous queues needs only `chatom:prune`.

## Schedule the commands

In `routes/console.php`:

```php class=illustrative
use Illuminate\Support\Facades\Schedule;

// Outbox drain (core) and webhook retries: short ticks, never two at once.
Schedule::command('chatom:relay')->everyMinute()->withoutOverlapping();
Schedule::command('chatom:webhooks:retry')->everyMinute()->withoutOverlapping();

// Housekeeping.
Schedule::command('chatom:prune')->daily();
Schedule::command('chatom:attachments:sweep')->hourly();
Schedule::command('chatom:forum:rerank')->everyFiveMinutes()->withoutOverlapping();
```

Make sure `php artisan schedule:run` runs every minute (cron) or run `php artisan schedule:work`.

`chatom:relay` takes `--limit=` to bound the outbox rows drained in one tick; it is idempotent and knows nothing of webhooks. `chatom:webhooks:retry` (also `--limit=`) is the single owner of webhook retries: a delivery job never re-queues itself. Pair both with `withoutOverlapping()` so two ticks cannot re-arm the same due retry.

`chatom:prune` takes `--days=` to override the configured retention. It never removes pending work or idempotency receipts.

## Queue workers

Run at least one worker on the connection your application uses:

```sh
php artisan queue:work --tries=3
```

Restart workers on deploy (`php artisan queue:restart`), because a worker keeps the code and compiled definitions it booted with. Rebuild the definitions cache with `php artisan chatom:optimize` during the deploy, before the workers restart. Long-running processes are covered in [Octane](/advanced/octane).

## Check the result

```sh
php artisan chatom:doctor --format=json
```

The worker section lists which chatom commands are on the scheduler. A missing `chatom:relay` is reported as an informational finding; it matters as soon as webhooks are in use. The codes are explained in [Diagnosis](/operations/diagnosis) and [Monitoring](/operations/monitoring).

## Related

- [Delivery guarantees](/concepts/delivery-guarantees)
- [Webhooks and the outbox](/packages/webhooks/outbox-and-relay)
- [Recovery](/operations/recovery)
