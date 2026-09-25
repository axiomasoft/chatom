# P09 source register

Primary-source check for the claims D24 relies on. Discovery is not evidence.
Checked 2026-09-24. Rows marked `[UNVERIFIED]` were not executed here.

## Query

No Perplexity query. Adopted external rows were fetched in this item.

| ID | Source | Status | What was checked | Use in D24 |
|:--|:--|:--|:--|:--|
| P09-S01 | Composer [Path repositories](https://getcomposer.org/doc/05-repositories.md#path), fetched 2026-09-24 | RAG:✅ | A `path` repository depends on a local directory. The documented use is a monorepo. | A root `repositories.path` entry and a green root install are not proof that the package was published or that an external consumer resolved it. |
| P09-S02 | Composer schema [type](https://getcomposer.org/doc/04-schema.md#type), fetched 2026-09-24 | RAG:✅ | `metapackage` is an empty package: requirements only, no files, nothing written to the filesystem, no dist or source key required. | PKG-META carries no code and no autoload. It cannot be the package that owns `Chatom\`. |
| P09-S03 | PHP manual [class_alias](https://www.php.net/manual/en/function.class-alias.php), fetched 2026-09-24 | RAG:✅ | `class_alias` creates an alias of the same user-defined class. The manual example treats both names as that one class. It does not describe config keys, container bindings, or `unserialize`. | `class_alias` is not the compatibility bridge for config FQCN, container id, serialized payload, or a column. |
| P09-S04 | Laravel 12 [package discovery](https://laravel.com/docs/12.x/packages#package-discovery), fetched 2026-09-24 | RAG:✅ | `extra.laravel.providers` is how a package is registered on install. The application may list package names in `dont-discover`, including `*`. | Discovery is the supported default. An explicit provider list remains valid. `dont-discover` is a consumer opt-out, not a second chatom install path. |
| P09-S05 | Root and `packages/*/composer.json` | RAG:— local | Root name `axioma-studio/chatom-monorepo` path-requires `axioma-studio/chatom`, `chatom/forum`, `chatom/poll`, `chatom/voice` at forced `0.1.0`. Engine name is `axioma-studio/chatom`, namespace `Chatom\`, provider `Chatom\ChatomServiceProvider`, PHP `^8.2`, illuminate `^11\|^12\|^13`. Forum and poll require the engine at `*` plus illuminate contracts/database/support. Voice also requires `illuminate/http` and `symfony/process`. No package requires a sibling companion. No `suggest` keys. | PKG-* names, the rejected `chatom-core` rename, and the `*` constraint fix. |
| P09-S06 | `packages/core/config/chatom.php` `table_names` | RAG:— local | Keys map to `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_attachments`, `chatom_pins`, `chatom_mentions`, `chatom_receipts`, `chatom_outbox`, `chatom_webhook_endpoints`, `chatom_webhook_deliveries`. | Engine versus companion table owners. Names are retained. |
| P09-S07 | `docs/architecture/structure.md` against P09-S05 | RAG:— local | The doc says `axioma-studio/chatom` is a metapackage and the engine is `axioma-studio/chatom-core`, and that forum/poll/voice use the `axioma-studio/chatom-*` names. The manifests say the opposite. | Those sentences are **target** text. D24 rejects the engine rename and the forum/poll/voice rename. P09.2 rewrites the doc to the accepted names. |
| P09-S08 | `findings/P00/compatibility-mode.md` | RAG:— local | Mode is `migration/deprecation`. Private consumers are unknown. Aliases are not the default. | No clean break and no alias-by-default. |

## Rejected (with one concrete cost)

| ID | Candidate | Cost |
|:--|:--|:--|
| P09-R01 | Make `axioma-studio/chatom` a metapackage now | That name is the autoload root of `Chatom\` (P09-S05). A metapackage has no files (P09-S02), so every current `use Chatom\` would depend on a second package that does not exist. |
| P09-R02 | Add `axioma-studio/chatom-core` as the engine and keep both names | Two Composer names for one namespace. Forum already requires `axioma-studio/chatom` (P09-S05). |
| P09-R03 | Rename `chatom/forum`, `chatom/poll`, `chatom/voice` to `axioma-studio/chatom-*` | Those are the live require names in the root path repository. A rename is a caller-facing package identity change under `migration/deprecation`. |
| P09-R04 | `class_alias` from `ChannelMember` to `ChannelMembership` | The manual alias is the same class, not a config, binding, or column migration (P09-S03). |
| P09-R05 | Treat the root path install as a consumer proof | Path repositories are local by definition (P09-S01). P00 left private consumers unknown. |

`[UNVERIFIED]`: Composer `self.version` behaviour across a metapackage and its path siblings was not executed. P09.2's clean-consumer install is the proof. Laravel discovery was read from the 12.x manual; this item did not boot a fresh application with `dont-discover`.
