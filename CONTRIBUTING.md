# Contributing

## Current truth

Install, API and operator claims in `docs/` are gated by
`composer test:docs-claims`. Packed Laravel/npm consumers are
`composer test:laravel-consumer` and `composer test:typescript-consumer`
(opt-in live harnesses). Do not treat a path-repository install as release proof.

## How to send a change

1. Open an issue or pull request on GitHub.
2. Keep the PHP core transport-agnostic. Feature packages use only public core
   contracts and do not write tables owned by another package.
3. Run the affected Composer checks: `lint:check`, `analyse`, `refactor:check`,
   and the relevant test suite. Client packages use their workspace `test` /
   `typecheck` scripts.

There is no CLA or DCO in this repository. A pull request is the contribution
record. Do not invent a private legal contact.

## Code of conduct

See [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md).
