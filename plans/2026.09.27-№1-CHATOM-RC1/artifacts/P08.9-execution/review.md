# Independent Grok 4.7 review

**review: xai/grok-4.7 GREEN**

Acceptance-blocking findings: none. The queued after-commit path, reply receipts, typed actor boundaries, and depth limit match the item and D14.

## Checked, holds

- **After commit.** `agents.trigger` is an `AfterCommit` stage ordered after `core.dispatch-events`. `OperationRunner` runs that phase only when the receipt work ran and the operation changed, and only from `afterCommitOnConnection`. A rolled-back send never registers it. `RunAgentHandler` sets `afterCommit()` as well, and the rollback/commit test locks that behavior. Replays return `ReceiptOutcome::replayed()`, so a repeated client key does not enqueue a second handler.
- **Idempotent replies.** `MessageAgentReply` builds `agent:<type>:<id>:<triggerMessageId>[:<n>]`, hashing to `agent:` + SHA-256 past 128 bytes. The sequence lives on the reply object and restarts from the serialized trigger, so a retry repeats the same keys. `draft()` is a send; `revise()` edits only ids from this reply, keeps the current revision, and skips an identical document. The scenario replay leaves the message count and revision unchanged.
- **Revoked member.** The handler sends through `Messages`. `AuthorizeSender` throws `NotAMemberException` before a row is written. A removed member produces no new message.
- **Loop bound.** The agent origin is taken from `ActorKind`, not from the client. Human sends force depth `0`. The reply port stores `trigger.depth + 1` in `extra_data['chatom.agent.depth']`. An omitted `EditMessage.extraData` leaves extra data untouched, and the draft/revise test still sees depth `1`. The empty allowlist skips agent-origin messages. With `allowedAgentOrigins: ['bot']` and `maxDepth: 2`, the cycle test’s 7 messages and 8 `agents.loop_stopped` counts match the stage rule `depth + 1 > maxDepth` applied to both bot members.
- **Membership scan.** `paginateMembers` returns active rows (`left_at` null), takes an encoded cursor, and stops when `nextCursor()` is null. The page size is clamped; the loop is not open-ended.
- **SPI and compile.** Duplicate actor types, bad `maxDepth`, and non-agent providers are rejected. Provider kind is checked in `DefinitionsLoader::prepare()` before a cache hit. `AgentReply::send`/`draft` returning `MessageId` is the planned pre-RC surface.

Accepted and not treated as defects: the commit-to-dispatch gap, no durable inbox, no revision receipt, host handlers that bypass `AgentReply`, and no wire mention change before P10.1.

## Nits (do not block)

- `packages/core/src/Agents/Triggers/MentionTrigger.php:19` — the trailing class includes `.`, so a sentence-final `@bot:1.` does not match. `@bot:1` and the tested boundaries do.
- `packages/core/src/Plugins/PluginRegistrar.php:159` — the node docblock sits on `agent()`.
