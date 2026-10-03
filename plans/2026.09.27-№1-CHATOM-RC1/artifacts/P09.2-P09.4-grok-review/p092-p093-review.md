**Not green.** Three demonstrable defects in the supplied final code. No blocker. Secret redaction, rotation rollback structure, ffprobe-before-exec, `SendMessage` before the staging row, and `chatom/` locator checks hold on the paths reviewed.

### 1. Major — stale endpoint write turns `is_active` back on

`packages/webhooks/src/Internal/Jobs/DeliverWebhook.php:55-56` loads the endpoint once. On a dead delivery, `penalizeEndpoint` (`316-323`) does `failure_count + 1` and `is_active => $failures < disableAfterFailures` from that snapshot and `save()`s it. There is no `refresh`, `lockForUpdate`, or atomic update.

Trigger: `disableAfterFailures` is 5; job A loads `failure_count = 0`, `is_active = true`; `EndpointAudience::disable` (`194-196`) or enough other failures set `is_active = false`; job A then dies and writes `failure_count = 1`, `is_active = true`. The success path (`129-132`) can also zero `failure_count` from the same stale instance. `revoked_at` is left in place; whether revoke still blocks send depends on `DeliveryGate::denial`, which is not in this diff.

### 2. Minor — concurrent `update` drops a URL or scope change

`EndpointAudience::update` (`packages/webhooks/src/Internal/Services/EndpointAudience.php:122-136`) `forceFill`s `url`, `delivery_scope`, `scope_allowlist`, `allow_cross_scope`, and `revision + 1` from the model it was given, with no row lock. `rotate` (`EncryptedColumnSecretStore.php:49`) and `assignEgressProfile` (`EndpointAudience.php:150`) lock. Two overlapping updates both read revision N and both write N+1; the later save restores the earlier URL or a loosened scope, and one destination-revision bump is lost.

### 3. Minor — previous-key grace instant disagrees

`EncryptedColumnSecretStore::previous` (`35-36`) treats `previous_secret_expires_at <= $at` as expired. `SecretStoreTest` expects the exact deadline to be excluded. `WebhookSignature::secretForVersion` (`146-147`) still accepts that key when `previousExpiresAt >= $now`. At `$now === graceUntil`, the store returns null and the verifier still returns the previous secret.

### Scope

Reviewed only the pasted files. Not re-run: P09.2 was reported green; P09.3 was still running. `DeliveryGate`, `EgressProfiles`, `SpaceTransactions`, webhook models/casts, and the webhook HTTP edge are outside this paste. Not promoted to findings: libcurl `http_proxy`/`https_proxy` bypassing `CURLOPT_RESOLVE` (`DeliverWebhook.php:258-266`); ffmpeg/ffprobe demuxers opening other `file:` targets after an `audio/*` finfo match; temp-file replacement between `guard` and `Process`; vault-vs-database atomicity, which the store already documents as a host duty.
