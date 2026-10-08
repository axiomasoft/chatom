# P13.3 validation

Route: anthropic/claude-sonnet-5-5/high. PHP 8.4.

| Check | Command | Result |
|:--|:--|:--|
| V1 | new pages exist; plugins.md cites `examples/acme-badge/`, agents.md cites `examples/echo-bot/` | exit 0 |
| V2 | no plan references in the item's docs and example READMEs | exit 0 |
| V3 | `php8.4 "$(command -v composer)" docs:check` | exit 0 (package-docs sync included) |
| V4 | `cd docs && npm run docs:build` | exit 0, "build complete in 17.76s" |
| V5 | `cd examples/acme-badge && composer install && vendor/bin/pest` | exit 0, 11 passed (70 assertions) |

Also run (not a listed check): `examples/echo-bot` `composer install && vendor/bin/pest` — 10 passed (51 assertions); the README commands are those.

## Notes

- `docs/advanced/plugins.md`: the intro and "Start from the external example" became a concept section and a 12-step walkthrough whose snippets are copied from `examples/acme-badge`. The former SPI reference, error code table, disabling, graph, frontend and identity sections are kept as the Reference part; the testing section moved to `docs/advanced/testing-plugins.md` and `plugins.md` keeps a short `Testing your plugin` pointer (the anchor is linked from other READMEs). The registrar table gained the `agent()` row.
- Walkthrough snippets sit in plain `php` fences on purpose: the symbol gate resolves every `Chatom\…` name in them.
- `packages/testkit/README.md` now links to `docs/advanced/testing-plugins.md` (the former anchor in plugins.md still exists as a pointer).
- Out of scope, not changed: the docblock of `PluginRegistrar::agent()` (`packages/core/src/Plugins/PluginRegistrar.php`) says "A versioned document node", which describes `node()`.
