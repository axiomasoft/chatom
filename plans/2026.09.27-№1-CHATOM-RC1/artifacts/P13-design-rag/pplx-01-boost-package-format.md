# pplx-01 — Laravel Boost third-party package format
- Date: 2026-10-08 · Tool: perplexity-web search · Route: claude-code/claude-opus-5-5/high
- Query: "Laravel Boost third-party package guidelines and skills: exact directory format resources/boost/guidelines/core.blade.php and resources/boost/skills/{name}/SKILL.md, how boost:install discovers them from vendor packages (2026)"

## Answer (verbatim excerpt)
The documented third-party package layout is exactly: `resources/boost/guidelines/core.blade.php` and
`resources/boost/skills/{skill-name}/SKILL.md`, relative to the package root. When the consumer runs
`php artisan boost:install`, Boost loads the package guidelines and installs its skills according to the
user's selected features. Guidelines file may contain Markdown; code examples wrapped in `@verbatim` +
`<code-snippet name="…" lang="php">`. SKILL.md must contain YAML frontmatter with `name` and `description`.
Direct loading of guidelines and skills from vendor packages is recorded in Boost v2.2.0 (2026-02-20).
No service-provider registration, vendor:publish or composer `extra` is required.

Sources: https://laravel.com/framework/docs/boost ; https://github.com/laravel/boost/blob/main/CHANGELOG.md
