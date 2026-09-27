# 08 — Execution routing revision

**Verdict:** AUTHORED / awaiting independent routing-risk-delta design audit.

Owner authorized a routing-only revision and later added `gpt-6-astra` for complex audits. D34 records the verbatim provenance. The actual author route was captured from provider turn state as `codex/gpt-5.6-sol/high` (`frontier`), exact invocation `$ task:plan-design 2026.09.26-№1-CHATOM-STABLE-API finish`.

## Changed scope

- `roadmap.md` `execution-sheet/v1` is now the sole concrete schedule: 32 admissions, every one of 47 items exactly once, original commands and member order preserved; actual B01-C order remains P01.5 → P01.4 and P04 order is unchanged.
- Concrete executor/reviewer/effort, owning auto-fix route/limit, checkpoint and short risk reason are present per row. Pool is exactly `gpt-6-sol`, `gpt-5.6-sol`, `grok-4.6`, `grok-4.7`, `gpt-6-astra`.
- P02.6 is D34-raised from economy/high to implementation/high without technical scope expansion.
- Five separate checkpoint rows A01/A02/A04/A06/A07 were added as acceptance checks, not execution admissions or Task phase audits. A06/A07 reuse the fresh reviewer context incrementally: `.5` gets its own GREEN receipt before finalize/state production; `.6` resumes the context and merges the seam. Required B07-C remains atomic.
- All 27 full item specs now defer reviewer/model/effort selection to the normative execution-sheet while retaining their technical Validation/focus/capture requirements.
- `session-routing.md` is a compact five-model mapping plus portable Codex/Cursor launch and review runbooks; it contains no duplicate 32-row schedule and no false Cursor `--effort` flag.

## Resource boundary

Ordinary implementation stays on `gpt-6-sol`; frontier execution is limited to the five explicitly named design rows. Reviews are single and risk-routed. P03/P05 get no extra phase checkpoint. Context may continue across ready executor admissions; independent review always starts with a fresh actor/context. In recommended B06-D/B07-D that fresh context may be resumed across multiple invocations, saving context reload and avoiding a duplicate checkpoint invocation without bypassing per-item GREEN/finalize.

## Verification

- New finished fingerprint: `d2eb446a896d922b4f0f796be0799607b0065042325de2d133c6492e68e59182`.
- Previous GREEN `de75f7ad4cd21ae85bdb0af28b29904372a457cb707d9bd60641c7bc1ae7d7db` is historical only.
- Design gate correctly returns `PLAN_DESIGN_AUDIT_MISSING` for the new fingerprint.
- Compiler/design-context: 32 admissions, 47 unique items, zero execution-sheet errors.
- Committed inventory classification: `gpt-6-sol=implementation`; the other four pool models used for review/frontier work are `frontier`.
- All 47 item states remain `⬜ Not started`; zero attempt events.
- Plan lint: 0 errors, 0 warnings.
- No product tests, Docker or npm commands were run.

Evidence: [`artifacts/execution-routing-2026-09-27/`](../artifacts/execution-routing-2026-09-27/).

## Next

Same root/context: one independent `codex/gpt-6-astra/xhigh` `task:plan-audit ... design`, limited to the routing-risk delta of fingerprint `d2eb446a896d922b4f0f796be0799607b0065042325de2d133c6492e68e59182`. Do not start execution before GREEN.
