# pplx-07-bot-loops

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Slack chat bots avoid infinite loops between bots bot_id subtype bot_message, Discord message.author.bot, Matrix appservice; Slack chat.startStream appendStream stopStream streaming agent replies API 2025
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

"Platform","Inbound guard","Practical note"
"Slack","Ignore messages with bot_id, subtype === ""bot_message"", or your own bot user ID.","bot_message is a documented message subtype for integration-posted messages, but Slack notes that not all message subtypes are delivered to the Events API. Treat bot_id and your own ID as complementary checks, not a guarantee that every bot event has every field."
"Discord","Ignore messages where message.author.bot is true.","This filters messages from bots generally, not only your own bot. If you intentionally want bot-to-bot workflows, use an explicit allowlist and loop controls instead of removing the guard entirely."
"Matrix appservice","Filter events by sender and event identity; deduplicate retried transactions.","The appservice API is passive: it observes events and can send events, but cannot block or modify events already sent. Homeservers can retry a transaction with the same txnId, so make processing idempotent and treat a repeated transaction as already handled."
