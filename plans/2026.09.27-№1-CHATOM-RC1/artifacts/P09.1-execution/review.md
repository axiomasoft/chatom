# P09.1 independent review — Grok 4.7/high

Round 1: RED, session 01a102a5-7b3d-7ae2-9ea5-e9fe17233211. One finding: embedded IPv4 through known NAT64/6to4 bypasses. Actual verdict: review-round1.md and grok-review-round1.json. The supplied-code review covered the critical egress, profile assignment, config, command, migration, doctor and audit implementation; it did not independently rerun repository tests.

Repair: block the complete three standard prefixes, including translations to public IPv4; documented in webhooks guide and UPGRADING. Before repair 23 regressions failed. Final package suite has 174 passed, 2 PostgreSQL-only skips; fresh affected PostgreSQL suite has 104 passed; root composer check and API manifest are green. No other actionable findings were returned in round 1.

Round 2: focused verification of the reported repair, session 01a102bd-a717-7f13-a51b-15e9fe93dcc1. Actual provider model usage: grok-4.7-build; requested selector grok-4.7, reasoning effort high. No model substitution.

**GREEN**

The NAT64/6to4 bypass is closed. `ALWAYS_DENY_CIDRS` includes the whole prefixes `64:ff9b::/96`, `64:ff9b:1::/48`, and `2002::/16`. `alwaysDenied()` matches them by `contains()` → `network()` → `samePrefix()` on the raw IPv6 bytes. The prefixes are byte-aligned, so the compare is the first 12, 6, and 2 bytes. They stay 16-byte networks, and the mapped/compatible length adjustment leaves their prefix lengths at 96, 48, and 16.

That covers the reported embedded metadata, RFC1918, and public IPv4 forms: `64:ff9b::a9fe:a9fe`, `64:ff9b::a00:1`, `64:ff9b::5db8:d822`, `64:ff9b:1:a9fe:a9:fe00::`, `64:ff9b:1:5db8:d8:2200::`, `2002:a9fe:a9fe::`, `2002:0a00:0001::`, and `2002:5db8:d822::`. `classify()` runs `alwaysDenied()` before `publicAddress()` and profile CIDRs, for a DNS answer and a literal host, including the second resolution. `overlapsDeny()` rejects an allow-CIDR that shares a prefix with any of the three, so compile refuses the prefixes and host routes inside them. Doctor uses the same `alwaysDenied()` check.

Mapped and compatible IPv4 normalization is unchanged. Package suite: 174 passed, 2 skipped. No remaining defect in this repair.
