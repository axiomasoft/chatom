---
title: "ADR-0010: Comments readiness"
description: What core 1.0 must offer a reply-tree package, which requirement is closed by which core member, and the test that proves it.
outline: [2, 3]
---

# ADR-0010: Comments readiness

## Status

Accepted, 2026-10-20.

## Context

A comments package is planned after 1.0: comments on host objects (a post, a product, an order) as messages of a channel, answers as messages with a `parent_id`, and the tree of answers stored in a package-owned table. A forum-like package that already runs, and is already full of messages, must be able to adopt it in a minor release. After the 1.0 freeze a seam that core lacks costs a major release, so the design was exercised before the freeze with two fixture packages instead of being argued:

- `tests/Fixtures/Packages/acme-threads` is the comments stand-in: the capability `acme_threads` (off by default), the component `acme_threads` with `acme_thread_subjects` and `acme_thread_nodes`, the ports `ThreadTree` and `ThreadSubjects`, the stages `acme-threads.validate-depth` and `acme-threads.attach-node`, the configuration key `acme-threads.channel_types` and the rebuilder `ThreadNodesRebuilder`. It owns no channel type and no space.
- `tests/Fixtures/Packages/acme-board` is the forum stand-in: its own channel type `board_topic`, its own space `board`, the operation `board.create-topic` and the component `acme_board`. Its next minor release, simulated in the test by the configuration `acme-board.threads` = `true` and the list `acme-threads.channel_types` = `['board_topic']`, requires the threads package, switches the capability on in its space, binds new topics as subjects and adds the integration component `acme_board_threads`.

Both are written against `#[Api]` and `#[Spi]` types only. `PackageGraph::forRoots('tests/Fixtures/Packages')` reads their manifests next to the repository's own and applies the rules of [ADR-0007](/architecture/adr/0007-package-dependency-graph): the board imports only core and the threads contracts, the threads package imports only core, neither names the other's plugin id, and a deep import or a back edge is reported (negative controls in the same test).

The first minor release of the board and the threads package are one codebase here: before the switch the threads package is installed but its component applies to no space, which leaves the same schema, journal and registry as an installation that has not yet received the package. `tests/Integration/Composition/ThreadsSpikeTest.php` walks one installation through the adoption on SQLite, PostgreSQL and MySQL, for each space key strategy (`bigint`, `ulid`, `uuid7`):

1. the board runs and is filled: two topics, answers three levels deep, interleaved so that creation order differs from tree order;
2. the minor release is switched on; `chatom:schema:sync` and `migrate` add the threads tables and the integration table to the board space and nothing else;
3. the rebuilder builds the nodes of the old messages through `chatom:repair --scan`;
4. new answers write their nodes in the transaction of the send;
5. hidden and deleted answers stay in the tree; positions beyond 10^10 still sort as the tree;
6. uninstalling the threads component is refused while the integration component depends on it;
7. the same walk for all three key strategies.

## Decision

### Requirements of core 1.0

The comments design lists eight requirements (a)–(h). Each is closed by an existing public member of core, except (b), which needed one method.

| | Requirement | Closed by | Proved in `ThreadsSpikeTest` |
|:--|:--|:--|:--|
| a | A package acts on messages of a channel type that another package owns | `PluginRegistrar::channelType()` (the board registers `board_topic`); a stage declared without a channel-type filter decides from `OperationContext::channelType()` against the host's list `acme-threads.channel_types` | Step 4: in one space with the capability on, a message of the listed `board_topic` gets a node and a message of the unlisted `team` type gets none |
| b | A Validate stage reads the parent of a reply before anything is stored | **`MessagePipeData::parentId(): ?string`** (Call SPI), implemented by `SendMessageInput` | Step 4: `acme-threads.validate-depth` rejects the ninth level before a row is written; `tests/Unit/Messages/MessagePipeDataParentIdTest.php` pins the contract for the three key shapes |
| c | A Project stage reads the stored message | `SentMessage->message` attributes `parent_id`, `position`, `channel_id` (ADR-0005) | Step 4: the node is written from the stored row in the transaction of the send; a send that fails in Record leaves no message and no node; a replayed send writes no second node |
| d | A component applies to spaces that another package's space provider opted in | `SchemaComponent::appliesTo(SchemaSpace)` reading `SchemaSpace::feature()`; the board's `ChatSpaceProvider` sets the feature | Step 2: the threads tables exist in `board` after the switch, and in no other space |
| e | Foreign keys from a package table to core and to a required package | `SpaceSchema::foreign()` with `dependsOn()`: `acme_thread_nodes → messages`, `acme_thread_subjects → channels`, `acme_board_topic_threads → acme_thread_subjects(channel_id)` | Step 2: the three tables are created; step 4: the board's row can be written only after the subject was bound |
| f | An integration component that adopts an installation filled before the packages met | A component of its own, `acme_board_threads`, whose first step (`2026_10_23_000001`) is dated after the first steps of `acme_board` (`2026_10_22_000001`) and `acme_threads` (`2026_10_21_000001`), the rule `SchemaCompiler` enforces; the historical component is not edited | Step 2: exactly three new journal rows, none removed, no existing component touched; a second `chatom:schema:sync` writes nothing |
| g | A package backfills its own projection | `ProjectionRebuilder` and `EnumeratesProjectionTargets`, driven by `chatom:repair --scan` and `--apply --digest` | Step 3: three scan pages list the old messages, apply builds their nodes, a second pass finds no drift; a reply that arrives before the rebuild writes its missing ancestors itself |
| h | The registry knows the dependency between components | `schema_registry` rows carry `depends_on`; `chatom:schema:uninstall` refuses with `SCHEMA_UNINSTALL_DEPENDENT` | Steps 2 and 6: the registry row of `acme_board_threads` lists `acme_threads`; uninstalling `acme_threads` is refused and changes no table |

### Findings

**One seam was missing: `MessagePipeData::parentId()`.** Before it, the parent of a reply existed only on the internal `SendMessageInput`, so a package could not validate the depth of a reply before Persist. The method returns the id exactly as the command carried it (a key of the space, `null` for a top-level message). It is the only new core method required by this reply-tree spike; the manifest, the transition map and the changelogs record it. `MessagePipeData` stays implemented by core only.

**No other seam was missing.** The spike was not allowed to go around a seam with reflection, raw SQL strings or a subclass of an internal class, and none of those is used.

**Naming rules the comments design must follow.** The fixtures could not use some of the names the design uses, because core already enforces how a package names things. These are naming constraints of the package, not seams, and no core change is needed:

- A capability id matches `^[a-z][a-z0-9_]*$`: the fixture's capability is `acme_threads`, not `acme-threads`. The planned `comments` is valid.
- An operation id starts with the last segment of the plugin id: the board (plugin `acme.board`) has `board.create-topic`. The planned comments package needs plugin id `chatom.comments` and operations `comments.*`.
- A rejection reason published by a plugin is `<plugin id>.<reason>`: the depth rejection of the fixture is `acme.threads.depth_exceeded`. For the real package it is `chatom.comments.depth_exceeded`, not `comments.depth_exceeded`; the design text that says the latter must be corrected before the comments plan.

**Tree storage.** A node path is the concatenation of 20-digit zero-padded `messages.position` values from the top-level ancestor down to the message: digits only, so byte order is tree order on every collation. Nine segments fit `varchar(180)`; on MySQL the column is `ascii_bin`, and `root_id, path` is one index. The test sends a reply whose position exceeds 10^10 and checks it sorts last among its siblings; an unpadded path would sort it first. A page is `WHERE path > ? ORDER BY path LIMIT ?` on all three engines, without a recursive query, and every page size returns the same sequence.

**Reading core's tables.** The package reads `parent_id` and `position` of a message and its ancestors, and joins `messages` to a node page for the body, by physical name through `Space::table()`, on the columns [the data model](/reference/data-model) documents. The published single-message port, `MessageLookup`, hides deleted rows; a tree that keeps tombstones needs the structural columns of deleted ancestors. A page narrows through `MessageVisibility::stream()`: a hidden or deleted message comes back as a node without text. The package never writes a core table.

**Package decisions that core does not make.** The fixtures record a node only for a message at depth 8 or less. An existing reply deeper than that (core had no depth limit before the package) gets no node when the rebuilder runs; the comments package must decide whether to skip it, attach it to its depth-8 ancestor or report it. The fixture's `roots` and `subtree` have no viewer argument and no signed cursor; the design's `cursor_invalid` handling and per-viewer visibility are package work on top of `MessageVisibility::forViewer()`.

## Consequences

- The comments package can start without a core change: it adopts a forum-sized installation in a minor release, the way the fixtures do.
- `MessagePipeData::parentId()` joins the 1.0 surface of the Call SPI; a second implementation is not expected, and adding a method to the interface later would be a major change, which is why it is made now.
- `PackageGraph::forRoots()` lets any fixture package under a root be checked by the dependency rules without registering it in the repository's ownership catalogue.
- The test is the contract: a change to a member listed above that breaks one of the steps breaks this test first.
