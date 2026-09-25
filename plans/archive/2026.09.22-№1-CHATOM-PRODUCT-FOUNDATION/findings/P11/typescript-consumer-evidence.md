# P11.3 packed TypeScript and forum consumer evidence

Install proof is `npm pack` tarballs, not workspace `file:` or `npm link`.

## Fixture

Readable surface: `examples/typescript-chat/` and `examples/forum/`.
Harness: `scripts/test-typescript-reference-consumer.sh`.
Receipt: `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json`.

Default Pest reads that receipt and does not pack. Live harness:
`composer test:typescript-consumer`.

Node on the receipt: `v24.5.0` / npm `11.6.2`. CI uses Node 20, which satisfies
the `>=18` engine range.

## Exports

`@chatom/client` root ESM + advertised CJS (`dist/index.js` / `dist/index.cjs`).
`@chatom/forum` root ESM + advertised CJS. The `./vue` subpath is ESM-only and
is not the packed proof for UX04.

Tarballs contain `package/dist` and do not ship `package/src`.

## Journeys

| ID | Packed proof |
|:--|:--|
| UX02 | `ChatomChat` optimistic send, failed send then retry, reconnect recovery of a missed message, revoked membership clears the store, `store.recovery(channel) === "gap"` on a position jump. Two client instances (optimistic + reconnect) stand in for two devices. |
| UX03 | Two `ChatomChat` stores with `panel: site_a` / `site_b` and the same channel id stay isolated. |
| UX04 | `ForumClient` category → create topic → get topic → reply → vote → accept → flag → hide against a mock HTTP surface. Server concurrency/moderation evidence remains `tests/Feature/Forum`. |

Unknown schema / recovery failure surfaces as `store.recovery(channel) === "gap"`
and a `clear` recovery snapshot (revocation) in UX02.
