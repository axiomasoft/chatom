---
title: About command
description: One command that shows which chatom packages, plugins, spaces and capabilities an application runs with.
release_truth: current
---

# About command

`php artisan chatom:about` is a read-only report of what the running application has installed and enabled. Use it when you open an issue, compare two environments or check that a plugin is active.

```sh
php artisan chatom:about
php artisan chatom:about --format=json
```

## What it reports

| Key | Meaning |
| --- | --- |
| `version` | Installed version of the core package |
| `packages` | Every installed `axiomasoft/chatom` package with its version |
| `plugins` | Enabled plugin ids, dependencies first |
| `disabled` | Plugin ids turned off with `chatom.plugins.disabled` |
| `spaces` | Declared space ids |
| `capabilities` | Capability ids contributed by enabled plugins; per-space state is in [Diagnosis](/operations/diagnosis) |
| `cache` | Path of the definitions cache and whether it exists |
| `digest` | Digest of the compiled definitions |

The command never writes, never opens a connection and prints no secrets. `--format=json` prints the same keys as pretty JSON.

## `php artisan about`

Laravel's own `php artisan about` gains a **Chatom** section with the version, the number of packages, enabled and disabled plugins, the number of spaces and whether the definitions cache exists.

```sh
php artisan about --only=chatom
```
