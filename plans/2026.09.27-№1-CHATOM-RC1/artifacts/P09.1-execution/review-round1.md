# P09.1 independent Grok 4.7/high review

Session: 01a102a5-7b3d-7ae2-9ea5-e9fe17233211

**RED**

**Embedded IPv4 bypasses the egress deny.** `EgressNetwork::normalize()` (lines 48–55) peels only `::ffff:0:0/96` and `::/96`. `alwaysDenied()` (lines 124–137) and `overlapsDeny()` (lines 105–122) compare that result to `ALWAYS_DENY_CIDRS`. `publicAddress()` (lines 139–145) then treats anything else that passes PHP’s priv/res flags as public. `WebhookEgress::classify()` (lines 123–131) allows a public address on every profile, including implicit `public`.

Trigger: a webhook host (or redirect hop) resolves only to an RFC 6052 NAT64 address such as `64:ff9b::a9fe:a9fe` (169.254.169.254), `64:ff9b::10.0.0.1`, or `64:ff9b:1::` with the IPv4 split around the u-bit, or to 6to4 `2002:a9fe:a9fe::` / `2002:0a00:0001::`. Compile accepts the same ranges as `allowed_private_cidrs` (`EgressProfilesSection.php` lines 36–39). Doctor stays quiet when that answer sits in the profile CIDR.

Impact: on a host that routes the well-known NAT64 prefix (IPv6-only subnets, DNS64), delivery goes to metadata, loopback, link-local, or RFC1918 with no egress profile. 6to4 is the same policy hole where `2002::/16` is routed. Mapped and compatible forms do not take this path.

Fix: decode the embedded IPv4 and run that address through `alwaysDenied` / `publicAddress` / profile CIDR checks, leaving the curl pin as the original answer. Cover `64:ff9b::/96` (IPv4 in the last 32 bits), `64:ff9b:1::/48` (RFC 6052 layout, u-bit at octet 8), and `2002::/16` (IPv4 in bits 16–47). In `network()` / `overlapsDeny()`, reject an allow-CIDR whose embedded span intersects `ALWAYS_DENY_CIDRS`; a flat `bits -= 96` is only valid for a /96 embedding. Denying those three prefixes outright also closes it and blocks legitimate DNS64 to public IPv4.
