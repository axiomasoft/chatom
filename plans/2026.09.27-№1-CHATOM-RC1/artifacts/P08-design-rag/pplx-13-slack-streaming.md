# pplx-13-slack-streaming

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Slack API chat.startStream chat.appendStream chat.stopStream for AI agent streaming responses: release date, how it works, rate limits; vs chat.update editing message for streaming
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

Slack's native streaming API for AI responses was announced on October 7, 2025. Use chat.startStream → chat.appendStream → chat.stopStream; chat.update is message editing, not the streaming lifecycle.
- Start: chat.startStream with channel/DM and optionally thread_ts; returns the stream's message ts.
- Append: incremental text or chunks to chat.appendStream with same channel and ts.
- Finish: chat.stopStream; can add blocks beneath (feedback controls).
All require chat:write. Markdown text or structured chunks (task updates, plan updates, blocks) — choose one mode at start; mixing is rejected. Limit 12,000 chars per markdown_text; blocks chunk up to 50 blocks.
Rate limits: per-method per-workspace; design around ~1 request/second per call; honor Retry-After on 429. Buffer output; don't append per token.
chat.update is a fallback when native streaming isn't available or for occasional refreshes; repeated full-message edits resend the whole body. Call chat.stopStream on completion and on cancellation/error; Slack rejects appends after stop.

Sources: 1. https://docs.slack.dev/changelog/2025/10/7/chat-streaming
