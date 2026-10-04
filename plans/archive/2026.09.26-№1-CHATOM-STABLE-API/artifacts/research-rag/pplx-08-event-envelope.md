# pplx-08 — perplexity search, 2026-09-26

**Query:** Versioning event payload schemas for webhooks and realtime events: CloudEvents 1.0 envelope vs custom envelope, AsyncAPI 3 for documenting, JSON Schema contract tests; best practices for SDK libraries 2025-2026

**Answer (verbatim):**

Recommendation: use CloudEvents 1.0 as the wire envelope when interoperability across webhook, broker, and realtime transports matters; keep your business payload schema versioned separately. Use AsyncAPI 3 to describe channels, operations, messages, and protocol details, and JSON Schema plus executable producer/consumer tests to validate payloads. A custom envelope is reasonable for a tightly controlled product API, but it gives up standard envelope semantics and ecosystem compatibility.

## Envelope and versioning

CloudEvents standardizes event context—such as id, source, type, and specversion—but deliberately does not define your business payload. Its specversion identifies the CloudEvents specification version, not the version of your event data. For payload schema identification, use dataschema; CloudEvents says incompatible schema changes should be reflected by a different schema URI.
A practical policy:
- Treat type as the stable event identity consumers route on, such as com.example.invoice.paid.
- Keep type unchanged for changes you have explicitly determined are backward-compatible. For a breaking change, publish a new type, for example com.example.invoice.paid.v2, rather than silently redefining the old type.
- Give each incompatible payload schema an immutable, versioned dataschema URI, such as https://schemas.example.com/invoice-paid/2.0.0/schema.json. Don’t change the schema served at an old versioned URI.
- Keep specversion: "1.0" unless the CloudEvents specification version itself changes. Don’t overload it—or a generic payload field like schemaVersion—to mean the event-data version.
- During a breaking migration, publish both versions for a defined overlap period where feasible, then announce and enforce a retirement date. The CloudEvents primer recommends considering continued publication of both old and new event types to avoid disrupting consumers.
CloudEvents is most valuable when consumers or transports vary. A custom envelope can be simpler if you control every producer and consumer, but then you own stable conventions for event identity, source, occurrence time, correlation, content type, retries, and deduplication—and integrations need custom adapters. Don’t put CloudEvents inside another custom envelope unless you have a concrete boundary requiring it.
For webhooks, decide whether the HTTP request uses CloudEvents structured mode (the full event in the body) or binary mode (context in ce- headers, data in the body), and document that exact choice. For realtime delivery, make the application message format explicit too: CloudEvents standardizes the event representation, not your WebSocket framing, subscription model, acknowledgments, replay, or delivery guarantees.

## AsyncAPI 3’s role

AsyncAPI describes a message-driven API across protocols including HTTP and WebSockets; it models servers, channels, operations, messages, and protocol bindings. It complements CloudEvents: AsyncAPI documents where and how messages move, while CloudEvents defines a portable event envelope and JSON Schema defines the payload shape.
Use a single AsyncAPI document—or a deliberately organized set of documents—to specify:
- Send/receive direction, channel addresses, and protocol/server details.
- Message headers and payload schemas, including the CloudEvents context attributes when they are part of the message.
- Authentication, correlation, and protocol-specific bindings where supported.
- Examples, descriptions, and references to versioned schemas.
Keep the AsyncAPI document’s info.version distinct from individual event-schema versions: it versions the described API/document, not automatically every payload. AsyncAPI 3 defines operations with explicit send or receive actions and associates them with channels and messages.

## Schema and contract tests

JSON Schema validates structure, not whether consumers interpret the event’s business meaning correctly. Use it alongside tests, not as a substitute for them.
- Pin the JSON Schema dialect and validator behavior in CI. Validate both the envelope and each event’s data.
- Prefer additive evolution: add optional fields and preserve existing field meaning, types, and units. Avoid making an optional field required, removing or renaming fields, changing types, or narrowing accepted values without a new event version.
- Think about both producer and consumer behavior. Adding an optional field can still break consumers that reject unknown fields or deserialize into strict models. JSON Schema allows additional properties by default; setting additionalProperties: false closes the object and can make later additive changes fail validation.
- Test real serialized event examples, including optional-field omission, null versus absent, timestamps, identifiers, and representative edge values.
- Run producer-side tests to ensure emitted events validate against the published schema. Run consumer-side tests against provider examples or fixtures to verify the SDK’s behavior for each supported event version.
- Add compatibility checks in CI, but make the policy explicit: “schema-valid” does not necessarily mean “safe for every existing consumer.”
- For important integrations, add consumer-driven contract verification or equivalent provider/consumer integration tests. Pact, for example, describes its contracts as executable examples of concrete interactions rather than a static description of every possible state.

## SDK library practices

Treat SDK compatibility as part of the event contract. Generated types help keep code aligned with a schema, but generation alone doesn’t prove the SDK can handle production payloads or that a change is safe.
- Provide typed models for stable event versions, plus a raw/unknown-event path so new event types don’t necessarily make the whole SDK unusable.
- Dispatch primarily by type; check schema/version information explicitly where needed. Don’t assume every consumer needs to parse the full CloudEvents envelope.
- Preserve unknown fields where practical, or document clearly if a particular SDK language/runtime discards them. Be cautious with strict deserializers: they can turn a producer’s additive field into a consumer-breaking change.
- Keep SDK release versions independent from event-schema versions. One SDK release may support several event versions; state the supported types and versions in its documentation.
- Make retries safe in examples and helpers: expose the event ID and source, and document that deliveries may be duplicated unless your service contract guarantees otherwise. Consumers should make side effects idempotent.
- Ship versioned fixtures and test them against every supported SDK language. Include a test that an unknown event type can be surfaced or skipped safely according to the documented behavior.
- Publish a deprecation window and migration guide when introducing a breaking event version; avoid making a major SDK release the only place consumers can discover a wire-format change.
A useful default for a Laravel-based product is CloudEvents structured JSON + immutable, versioned JSON Schemas + AsyncAPI 3 + CI checks for schema compatibility and SDK fixture tests. That gives you a standard envelope without pretending that the envelope, schema document, AsyncAPI file, and SDK release all share one version number.

Sources:
1. github.com/cloudevents/spec/blob/v1.0.2/cloudevents/spec.md
2. github.com/cloudevents/spec/blob/main/cloudevents/primer.md
3. asyncapi.com/docs/reference/specification/v3.0.0
4. json-schema.org/understanding-json-schema/reference/object
5. docs.pact.io
