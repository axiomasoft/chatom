# Projection & live-e2e dossier — chatom (questions 10-11)

Research date: 2026-06-30. Engine: Perplexity (advanced web+social on both).
Project frame: chatom poll handler returns a per-viewer projection (`voted`) but only via the vote REST response; the **read-path** per-viewer projection is the open follow-up (plan OQ#4). Frontend = clients/{client,vue,react,widget,poll,playground}; playground = vite :5173 with MOCK transport (no real backend). Realtime via BroadcastDriver (Echo/Reverb default). Actor auth via Chatable / `X-Chatom-Actor`. Vue SDK consumed by playground via dist build.

---

## PART A — Per-viewer projection (Q10)

### Executive summary
1. **Two-layer model: shared canonical record + thin per-viewer projection computed at READ time.** No per-recipient fan-out writes. This is exactly Stream's `own_reactions` pattern and Slack's read-time personalized ranking over a shared corpus. Solves chatom OQ#4: poll `voted`, own_reactions, unread, capabilities, personalized rank.
2. **The projection hook operates on a SET of IDs**, not per item: collect visible message/instance ids → batch-load each viewer concern with `WHERE id = ANY(:ids) AND viewer_id = ?` → merge before serialization. Turns O(n·k) into O(k) queries (k = number of projection concerns). Kills N+1.
3. **Merge is side-effect free** — augments the Resource only, never writes canonical storage. Read/unread = derive from a cursor (`last_read_message_id`/seq), not a per-message boolean row.
4. **Expose as a nested `viewer_state` block** in the JSON Resource (provenance-clear: shared facts vs viewer-derived facts). Same two-layer split in the optimistic frontend store: `messagesById` (shared) + `viewerProjectionById` (overlay), patch BOTH on optimistic vote/react (or UI shows "12 votes" but still "Vote" instead of "Voted").
5. **Realtime splits the two layers too**: broadcast shared aggregate deltas to everyone; viewer-scoped state (`own_reactions`, `has_voted`) only to the acting session. Never broadcast another user's own_reactions (Stream had to patch exactly this bug).
6. **Caching is per-viewer and short-lived**: cache shared payloads aggressively (long TTL / event invalidation); cache viewer overlays briefly (5–30s + write-through invalidation on vote/react); never cache the fully-merged page globally (leaks one viewer's state into another's response).

### Analog teardown
- **Stream Chat**: `message.own_reactions` is a per-connected-user field, separate from aggregate reaction groups/counts. Read state (last_read, unread counts, message ids around unread boundary) is separate from UI unread state. Had to fix sync of own_reactions in incoming events — it's per-client, not a generic broadcast payload.
- **Slack Highlights**: shared message corpus, personalized "important to you" ordering derived at read time from user-author affinity + channel priority (user-specific features over shared messages), NOT duplicated messages per user.
- **DataLoader pattern**: batch viewer concerns by id set — same idea applied to REST resource assembly, not just GraphQL.

### Recommended design FOR chatom
**Data layout (split by concern):**
- Aggregates: `reaction_summary` (exists on message), poll option counts (poll child table) — public, shared.
- Sparse viewer tables: reactions (viewer's own), poll votes (viewer's own), capabilities derived from RBAC.
- Read/unread: cursor on Member (`last_read_message_id`/seq) → `unread = message.seq > last_read_seq` at projection time. No per-message read flag.

**Projection hook (server, after entity load, before serialize):**
```
ViewerProjectionLoader::loadMany({ viewerId, itemIds, context:{channelId,threadId} }) : Map<itemId, ViewerProjection>
ViewerProjection = { itemId, ownReactions?, pollVote?:{optionIds}|null, unread?, lastReadAt?, rankScore?, capabilities?:{canEdit,canDelete} }
projectForViewer(items, ctx, loaders[]) -> items each + viewer_state   // loaders run in parallel, merged in-memory
```
Each loader is an independent, testable, batched query — NOT buried in the ORM serializer (serializers encourage accidental per-item lazy loads → N+1 regressions). This generalizes the existing PollHandler `voted` so it works on the READ path (message/extension list reads), not only the vote REST response.

**Loaders for chatom (run in parallel for a message page):**
- `loadOwnReactions(viewer, messageIds)` → `SELECT message_id,type FROM reactions WHERE member_id=? AND message_id=ANY(?)`
- `loadPollVotes(viewer, instanceIds)` → poll child table, viewer's option_ids (generalizes current PollHandler projection)
- `loadReadState(viewer, channelId)` → Member cursor → derive unread per message
- `loadCapabilities(viewer, messageIds)` → from RBAC (MemberRole×ChannelAction): canEdit/canDelete/canAccept
- (optional) `loadRankScores` if personalized ordering is returned

**Extension projection contract:** each extension handler (poll, future map/image) optionally implements a `projectForViewer(viewerId, instanceIds): Map` so the per-viewer hook is *pluggable per extension kind* — the framework batch-calls every handler present on the page once. This is the clean home for OQ#4.

**REST Resource shape (nested `viewer_state`):**
```json
{ "id":"m_123","body":{...},"reaction_summary":{"counts":{"up":12}},
  "extensions":[{"type":"poll","instance_id":"p_44","options":[{"id":"yes","count":8}]}],
  "viewer_state":{ "own_reactions":["up"], "poll":{"p_44":{"voted":true,"option_ids":["yes"]}},
                   "unread":false, "can_edit":false } }
```

**Realtime (BroadcastDriver):**
- `message.updated_shared` → counts, poll totals, reaction preview → everyone.
- `message.viewer_state.updated` → own_reactions/has_voted/unread/capability flips → acting session/user only.
- `channel.read.updated` → per-member cursor change.

**Optimistic frontend store (clients/client + vue/react):**
- `messagesById[id]` (shared) + `viewerProjectionById[id]` (overlay).
- On vote: patch shared aggregate (count++) AND viewer overlay (voted=true, option_ids), mark `optimistic:true`, reconcile on ack/ws event.
- Reuse the same store contract in @chatom/client so vue+react+flutter share it (see renderers dossier).

### Pitfalls (explicit)
- Don't overload the canonical message row with viewer fields (cache correctness).
- Don't derive unread with per-message existence checks — use cursor.
- Don't broadcast another user's own_reactions/has_voted.
- Don't let serializers call repositories one item at a time.
- Don't optimistic-update only counts — also patch the local viewer overlay.

### Phased vertical slices
1. **ViewerProjection hook + own_reactions + poll-voted on the READ path** (message list/show), nested `viewer_state` in Resource. Closes OQ#4. (Reuses existing PollHandler projection logic, batched.)
2. **Per-extension `projectForViewer` contract** so any extension kind plugs into the hook (poll first, then map/image render-only return empty). (Depends on 1.)
3. **Read/unread cursor projection** (unread derived from Member cursor). (Depends on 1.)
4. **Capabilities projection from RBAC** (canEdit/canDelete/canAccept). (Depends on 1.)
5. **Realtime viewer-scoped events** (`message.viewer_state.updated` to acting session only) + optimistic store reconcile in @chatom/client. (Depends on 1; pairs with live-e2e harness below.)

### Open questions (genuine forks)
1. **Where does the per-extension projection contract live — in the extension handler interface (core) or a forum/poll-package decorator?** Recommendation = a thin optional method on the core extension-handler contract (poll already has the logic), so all stateful extensions get it uniformly. Confirm it belongs in core.
2. **Personalized ordering in scope now, or only viewer-state overlays?** Slack-style reranking needs a rank stage *before* pagination (affects cursors). Recommendation = overlays now, ranking later (forum feed uses the forum-dossier stored ranks instead). Confirm.

---

## PART B — Live non-mock e2e for realtime (Q11)

### Executive summary
1. **Add a SMALL live realtime suite alongside the existing mock-transport playground e2e.** Mock proves the UI state machine + Echo wiring; it does NOT prove channel auth, `/broadcasting/auth`, queue execution, event serialization, Reverb delivery, or cross-frame timing. Keep many mock tests for breadth, a few live tests for depth.
2. **Topology = one isolated full stack PER Playwright WORKER** (not per test, not one global): `php artisan serve` + `php artisan reverb:start` + `php artisan queue:work` + Vite playground — each on its own ports, with a per-worker DB. Reverb is a long-running process; queued broadcast jobs need a real worker.
3. **Playground must consume the Vue SDK from its DIST build** (filesystem alias / package export → dist), not src — this validates the published contract (bundling, exports, CSS, runtime subscription). Build @chatom/vue dist once in global setup. (Current playground reads @chatom/vue via dist already → either prebuild in setup or add a vite src-alias mode; for live e2e use the dist path.)
4. **Headless actor auth = custom header + custom guard** (chatom already has `X-Chatom-Actor` / Chatable). Add a test guard; middleware resolves seeded actor; declare `['guards'=>['chatom-actor']]` on the channel auth callback; the playground Echo authorizer sends the same header to `/broadcasting/auth`. Realistic: A and B authenticate through the same route production uses.
5. **Deterministic waiting via an app-level test bus + `expect.poll`, NOT sleeps.** Expose `window.__chatTest` (subscribed/connected/received[]/sent[]/socketId/authRequests[]). Arm the receive waiter on B BEFORE A sends. Use `page.on('websocket')` frame capture as a SECONDARY assertion/debug only (Reverb speaks the Pusher protocol; frame shape can evolve).
6. **After-commit dispatch matters:** chatom broadcast events should be `ShouldDispatchAfterCommit` (or commit before dispatch), else the queued broadcast can fire before the tx commits — a classic race the live harness surfaces.

### Recommended harness (concrete)
**Monorepo layout:**
```
clients/vue           (Vue SDK → built to dist in global setup)
clients/playground    (Vite app consuming @chatom/vue from dist)
<laravel core>        (Reverb + queue + channels + test guard)
tests/e2e/live-chat.spec.ts
tests/fixtures/chatomStack.ts   (worker fixture: ports, .env.e2e, DB, boot, healthcheck, teardown)
```
**Fixture layers:**
- Global setup: build @chatom/vue dist once.
- Worker fixture: allocate free ports; write per-worker `.env.e2e`; create DB `chatom_e2e_${workerIndex}_test` (name ends `_test` per chatom isolation guard); `migrate:fresh --seed`; seed deterministic actors A & B + tokens; boot serve/reverb/queue/playground; health-check `/up` + `/e2e/ready`.
- Test fixture: reset to baseline (truncate or fresh `conversation_uuid`); mint actor creds; unique channel name `private-chat.{uuid}`.

**Two-context realtime assertion sequence:**
B context subscribes first → wait `window.__chatTest.state.subscribed===true` via expect.poll → open A → arm B receive waiter → A sends via UI → assert B receives live + UI updates → optionally assert A did NOT receive the broadcast copy when `toOthers()`/`X-Socket-ID` is used (A still shows optimistic echo from HTTP response).

**Laravel side (boring, stable payload):**
- Event `MessageCreated implements ShouldBroadcast`, `broadcastOn: PrivateChannel("chat.$uuid")`, `broadcastAs:'message.created'`, small `broadcastWith` (messageId, body, conversationUuid), `ShouldDispatchAfterCommit`.
- `Broadcast::channel('chat.{uuid}', fn($actor,$uuid)=>membership-check, ['guards'=>['chatom-actor']])`.

**CI:** start with `workers:1` for the live suite; headless Chromium; archive Laravel/Reverb/queue logs + Playwright trace/video on failure; force `enabledTransports:['ws','wss']`; fixed localhost origins matching Reverb `allowed_origins`; fail fast if reverb/queue exits.

### Live vs mock (split)
- Mock: fast, deterministic, breadth, proves UI/Echo wiring; misses integration.
- Live: realistic, catches auth/queue/serialization/timing/Reverb/SDK-dist bugs; slower, needs process orchestration. Keep small: connection, private-channel auth, A-sends/B-receives, toOthers(), reconnect/resubscribe after refresh, unauthorized-subscription failure.

### Phased vertical slices
1. **Worker-scoped Laravel+Reverb+queue+playground fixture + healthchecks + per-worker `_test` DB.** (Reuses chatom test-isolation guard.)
2. **chatom-actor test guard + Echo authorizer sends `X-Chatom-Actor` to `/broadcasting/auth`.** (Depends on 1.)
3. **`window.__chatTest` bus wired into @chatom/client Echo lifecycle + first live test (A sends / B receives).** (Depends on 1,2.)
4. **toOthers()/X-Socket-ID + ShouldDispatchAfterCommit + reconnect-after-refresh tests.** (Depends on 3.)
5. **CI job (workers:1, log/trace artifacts).** (Depends on 3.)

### Open questions (genuine forks)
1. **Playground dual-mode (mock transport for breadth, live transport for the realtime suite) — same app with a transport switch, or a separate live-playground entry?** Recommendation = same playground with a `?transport=live` / env switch reusing @chatom/client. Confirm.
2. **Live suite in main CI vs nightly?** Recommendation = small live suite in main CI (workers:1), heavier scenarios nightly. Confirm appetite for added CI time.

### Risks
- Flaky realtime via DOM-text+sleeps → use app bus + expect.poll, arm waiter before action.
- before-commit broadcast race → ShouldDispatchAfterCommit.
- Cross-worker channel contamination → DB-per-worker + unique conversation_uuid.
- Testing src not dist → false confidence in published package → consume dist.
- Reverb origin/port mismatch → set allowed_origins + enabledTransports explicitly.

## Citations (deduped)
- Projection: getstream.io/chat/docs/sdk/react/guides/theming/reactions/ ; slack.engineering/introducing-highlights/ ; github.com/GetStream/stream-chat-js/pull/606
- Live e2e: playwright.dev/docs/api/class-websocket ; playwright.dev/docs/events ; github.com/microsoft/playwright/issues/27885 ; Laravel broadcasting/Reverb docs (reverb:start, /broadcasting/auth custom guards, ShouldDispatchAfterCommit, toOthers/X-Socket-ID, Echo enabledTransports)
