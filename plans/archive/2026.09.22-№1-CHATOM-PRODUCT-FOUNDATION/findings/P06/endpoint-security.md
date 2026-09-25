# P06.4 endpoint audience, signing, and egress

Delivery rechecks the current endpoint before HTTP. Disable, revoke, a newer destination revision, an event that is no longer subscribed, or a trusted-global scope without a finite panel allowlist becomes `suppressed` with a bounded `failure_class`. That is not a transport failure and does not advance the attempt counter.

`EndpointAudience` binds each endpoint to `storage`, `panel`, or `trusted_global`. Cross-scope fan-out requires `trusted_global` and an explicit panel allowlist with no wildcard. Private or reserved addresses stay denied unless that same trusted revision sets `allow_private_network`.

`WebhookEgress` is DNS-injected. It rejects non-HTTPS, userinfo, ambiguous hosts, and non-443 ports, resolves twice, and denies loopback, link-local, private, reserved, mixed, and rebinding answers. Redirects are not followed automatically; each hop is checked again, and the hop limit suppresses the delivery. The client pins `CURLOPT_RESOLVE` to the accepted address. Tests never open a socket.

`WebhookSignature` v1 HMACs `chatom-webhook-v1`, key version, timestamp, delivery id, event id, destination revision, and the exact projected body. Verification rejects a wrong body, timestamp, delivery, event, or key, an expired timestamp, and a delivery id already seen. Rotation keeps the previous secret only until `previous_secret_expires_at`. Secrets use the encrypted cast and are hidden from `toArray()`. Viewer-private keys are removed even when listed in `data_allowlist`.

Header names (`X-Chatom-Signature`, timestamp, delivery id, event id, key version, destination) are the current transport. P07 owns the public envelope. Replay window, rotation window, redirect limit, and body size are config bounds, not a D21 duration choice.

Evidence: `tests/Feature/WebhookEndpointSecurityTest.php`, `tests/Unit/WebhookSigningProtocolTest.php`, `tests/Feature/DeliverWebhookTest.php`, `tests/Feature/EventIntentFanoutTest.php`. PHPStan on the new webhook types reported no errors.
