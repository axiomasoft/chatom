# P07.5 client convergence

`@chatom/client` reads a D22 envelope when `event` and `data` are present, and
still accepts the flat payload from before P07.4. `event_id` deduplicates.
`resource_revision` does not replace a newer stored revision. `channel_position`
jumps set `store.recovery(channel)` to `gap`. A thin `message.created` overlays
only fields present on the wire, so a late notice does not erase HTTP
`created_at`, `silent`, or `reply_count` (N08). A delete tombstone blocks a
later update from restoring the row. `replaceChannelMessages` clears the gap
after an authoritative snapshot.
