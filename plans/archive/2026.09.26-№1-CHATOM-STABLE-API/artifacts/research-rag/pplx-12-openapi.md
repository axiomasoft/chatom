# pplx-12 — perplexity search, 2026-09-26

**Query:** Generate OpenAPI 3.1 spec for Laravel package REST API 2026: dedoc/scramble vs hand-written spec vs spectator contract testing; validating responses against OpenAPI in Pest tests

**Answer (verbatim):**

```
"Approach","Best when","Main risk"
"dedoc/scramble","You want Laravel-aware generation from routes, validation rules, resources, and response code, with little initial annotation work. It generates OpenAPI 3.1.0 and can export JSON using php artisan scramble:export. github+3","Inference follows implementation. It can produce a plausible description of accidental behavior rather than the intentionally supported, stable package contract. Review the generated schema instead of treating it as authoritative by default."
"Hand-written OpenAPI","The API is a long-lived package surface, contract-first, or shared across clients and implementations.","It can drift unless CI validates it against actual requests and responses."
"Spectator","You already have an OpenAPI spec and want Laravel test assertions such as assertValidRequest() and assertValidResponse(201). github","The current README documents Laravel support and those assertions, but does not state a specific OpenAPI 3.1 support guarantee. Verify its version/dialect behavior against your actual schemas before adopting it. github"
```
