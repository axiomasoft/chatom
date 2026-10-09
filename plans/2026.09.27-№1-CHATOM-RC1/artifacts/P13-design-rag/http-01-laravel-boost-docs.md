# http-01 — Laravel 13.x Boost docs (primary source)
- Date: 2026-10-08 · Tool: WebFetch https://laravel.com/docs/13.x/boost

## Third-Party Package AI Guidelines (verbatim)
"If you maintain a third-party package and would like Boost to include AI guidelines for it, you can do so by
adding a `resources/boost/guidelines/core.blade.php` file to your package. When users of your package run
`php artisan boost:install`, Boost will automatically load your guidelines.
AI guidelines should provide a short overview of what your package does, outline any required file structure
or conventions, and explain how to create or use its main features (with example commands or code snippets).
Keep them concise, actionable, and focused on best practices so AI can generate correct code for your users."
Example uses `@verbatim <code-snippet name="How to use Feature 2" lang="php"> … </code-snippet> @endverbatim`.

## Third-Party Package Skills (verbatim)
"If you maintain a third-party package and would like Boost to include skills for it, you can do so by adding a
`resources/boost/skills/{skill-name}/SKILL.md` file to your package. When users of your package run
`php artisan boost:install`, Boost will automatically install your skills based on user preference.
Boost Skills support the Agent Skills format and should be structured as a folder containing a `SKILL.md` file
with YAML frontmatter and Markdown instructions. The `SKILL.md` file must include required frontmatter (`name`
and `description`) and can optionally include scripts, templates, and reference materials."
Example frontmatter: `name: package-name-development`, `description: Build and work with PackageName features…`.

## Updating (verbatim)
"`boost:update --discover` … scan your application for any newly installed packages and offer to publish their
corresponding guidelines and skills."
