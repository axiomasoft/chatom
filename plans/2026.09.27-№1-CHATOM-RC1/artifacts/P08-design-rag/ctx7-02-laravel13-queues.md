# ctx7-02-laravel13-queues

- **Tool:** context7 (`/laravel/docs/__branch__13.x`, query-docs)
- **Date:** 2026-10-01
- **Query:** queued job afterCommit dispatch, ShouldBeUnique uniqueId uniqueFor, ShouldQueueAfterCommit interface

## Answer (as received; snippets kept, prose condensed)

- `ShouldBeUnique`: job not dispatched if another instance with the same unique id is on the queue and not finished (queues.md).
- `ShouldQueueAfterCommit` on listeners: dispatched only after all open DB transactions commit (events.md).
- `ProcessPodcast::dispatch($podcast)->afterCommit();` (queues.md).
- `#[UniqueFor(3600)]` attribute (`Illuminate\Queue\Attributes\UniqueFor`) + `uniqueId(): string` — 13.x docs. NOTE (designer): the attribute is a 13.x-docs form; chatom supports `^12|^13` — use the `public $uniqueFor` property form, valid on both (RAG:— check at exec: `grep -rn "UniqueFor" vendor/laravel/framework/src/Illuminate/Queue/Attributes`).
- Queued listeners inside transactions may run before commit when the connection's `after_commit` is false.

Source: https://github.com/laravel/docs/blob/13.x/queues.md, https://github.com/laravel/docs/blob/13.x/events.md
