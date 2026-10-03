# Owner-requested Grok 4.7 review: P09.2–P09.4

Implementation route: Codex gpt-6.1-sol/high. Read-only review requested by owner: Grok 4.7. Model receipt is preserved in the raw JSON.

## P09.2/P09.3 findings

1. Claimed stale delivery penalty reactivates a disabled endpoint: rejected by actual-model reproduction. Eloquent does not update unchanged `is_active`; concurrent disable remains false. See endpoint-reproduction.log.
2. Claimed stale endpoint update restores an old URL: rejected by reproduction. An unchanged stale URL is not dirty and is not overwritten. Narrowed confirmed finding: two initial revision-1 snapshots update different fields and leave revision 2 rather than 3. This lost revision increment exists in the unchanged baseline `EndpointAudience::update`, not in the current patch. **Escalation Needed:** owning continuation is a bounded webhooks endpoint-update concurrency repair, to be decided separately; P09.6 should retain this baseline risk. No authorization or concurrency policy was silently changed in P09.4.
3. Exact previous-key grace deadline: confirmed. Store rejects at expiry; verifier previously accepted equality. Repaired comparison to strict `>` and added exact-boundary regression. Red test demonstrated the defect; green regression and full webhooks package passed (179 passed, 2 PostgreSQL-only skips).

## Limits exposed by the matrix

`RunAgentHandler` invokes the trusted host callback before downstream `Messages` checks the current agent membership. The matrix tests the real queued job after mute/removal and proves its attempted reply cannot persist a message/outbox/committed receipt. It does not prove callback suppression or absence of external host effects. **Escalation Needed:** owning continuation is a separate core agents decision about reauthorization before host callback; current production behavior predates P09.4 and remains unchanged. No blanket job-side-effect claim is made.

`read.mark` PHP returns an unchanged result when no locked reader exists; HTTP rejects the same nonmember. Table records both entry outcomes and enforces unchanged state. Forum subscriptions surface native Laravel validation differently in PHP versus HTTP; table records stable PHP exception and HTTP422.

## Final current-diff verdict

Grok 4.7 returned **GREEN** for P09.4 and the P09.2 grace-deadline repair, session `01a10369-a8f0-7dd0-8722-b7642387ed71`. It explicitly retained the lost revision increment as baseline and confirmed both rejected stale-model claims. See p094-and-grace-review.md and raw JSON for the actual model receipt. This bounded final review closes the original review findings against the submitted diff; it does not close P09.6 or authorize P09.5.
