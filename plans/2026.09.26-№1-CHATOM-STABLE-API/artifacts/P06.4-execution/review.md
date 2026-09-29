# Independent P06.4 review

Provider: cursor; model selector grok-4.7-high. Initial full review used a fresh read-only context independent of the codex/gpt-6-sol/high executor. Session: 6f19ae9e-fb09-4e82-890d-53dd58c6ed6a. The initial audit found one real stale-document race; review-initial.md preserves it. The same independent reviewer then resumed only to verify its correction and regression. Both processes exited 0. Final reviewed product head: b4bcee590fc085731493cc141a065fe0e0fca142.

Core check, package checks and golden checks all exited 0 again after the correction. PostgreSQL Evidence: 34 passed, 1 profile sentinel skipped, 175 assertions. No remaining material findings.

The locked snapshot closes the stale-document bug. `lockChannelForSend` runs first, then `NodeActions::resolve` loads the message, definition, handler, version, and child row into a new `LockedMessageChannel`. The preflight `ResolvedNode` stays put. `ApplyNodeAction` and both receipt paths read only that locked node, and the handler relation is the post-lock message.

The receipt target still uses `extension.act` and the same key shape. Its version now comes from the locked document, which is the version the handler applies. A waiting `message.edit` cannot commit a newer document until it releases that same channel lock.

The regression is real: `MessageService::edit` holds the lock in the parent transaction, `pg_blocking_pids` shows the worker waited, and the handler reads the message relation. It failed with `Votes` before the fix and passes with `Edited while action waits` after. The focused SQLite and PostgreSQL runs and the full PostgreSQL evidence run match that.

review: cursor/grok-4.7 GREEN
