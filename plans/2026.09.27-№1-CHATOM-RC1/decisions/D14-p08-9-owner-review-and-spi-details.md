---
id: D14
date: 2026-10-03
status: accepted
item: P08.9
items: [P08.9]
supersedes: []
superseded_by: null
---
# D14 — P08.9 owner-selected review and Agent SPI implementation details

**Actor:** owner (review model) + author-choice within P08.9 (implementation details).
**Owner instruction:** «ревью делай на grok 4.7».

## Solution

The independent read-only review uses `xai/grok-4.7`, high effort, in a fresh context, with the item, scoped implementation and Validation evidence. This explicit selection supersedes the advisory reviewer model in the execution sheet for P08.9 only. It grants neither a phase audit nor successor implementation.

The included integration needs the definitions compiler/loader to install the built-in `agents.trigger` stage and validate actor providers before using cached definitions. The stage is an immutable contributed stage after `core.dispatch-events`: the existing core-chain compiler reserves `core.*`, while the specified stage name is `agents.trigger`. Duplicate stage ids remain rejected. The signal catalog adds `agents.loop_stopped`; generated API/pipeline references and the two existing pipeline snapshots follow their source changes.

`AgentDefinition::allowedAgentOrigins` is a list of registered agent actor types, empty by default. Depth lives in message extra data and an operation-local fact; human sends reset depth to zero. The receiving limit bounds the next reply depth. The queued job retains the original immutable trigger, including the source space; its uniqueness key hashes the space/typed agent/message tuple. Receipt keys keep the specified readable form until they exceed 128 bytes, then use an `agent:` SHA-256 form.

A draft is an ordinary send. Revise only targets ids returned by the reply port, uses the current expected revision, and skips an already-identical document. Existing `AgentReply::edit()` remains an alias to preserve the previous call surface. Retry output and send order must be deterministic; there is no durable handler inbox or receipt for external effects or changing intermediate revisions.

The existing document mention contract is human `userId`; P10.1 owns wire changes. This item implements exact typed text mentions `@bot:1` without changing that document contract. The example host maps the logical schema table `bots` to physical `bots`, beside its independently owned `users` table. Root dev autoload exposes the example source/fixture only for monorepo tests; standalone Composer installs exercise the example independently.

## Why

The owner explicitly selected the reviewer. These implementation choices complete the accepted SPI using the existing pipeline, typed identities and receipts, without adding a durable inbox, a streaming protocol or another core schema column.
