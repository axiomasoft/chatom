---
title: Compile errors
description: The shared format of chatom compile-time errors and what to do about each family.
---

# Compile errors

Chatom compiles configuration, plugins, schema and pipelines when the application boots or when you run `php artisan chatom:optimize`, never during a request. A failed compilation reports every problem at once in one format:

```text
<Title> (<N> problem|problems):
 - <problem line>
Fix: <what to do>
Docs: <link to the family below>
```

The problem lines are stable and sorted; the exception exposes them as `problems()`. The plugin families also expose `codes()` on the plugin graph exception, and every exception keeps its error code and a `problems` count in its context. Only the wrapper above is formatted; match on a problem substring or a `PLUGIN_*` code, not on the header.

## Invalid configuration

Raised when `config/chatom.php` (or a package config it reads) cannot be compiled: an unknown key, a missing class, an invalid SQL identifier, a duplicate space id or a malformed pipeline, model or strategy map. Each line is `<key.path>: <problem>`. The application fails at boot, before any command can run.

```text
Invalid chatom configuration (1 problem):
 - chatom.ids.default: must be one of [uuid7, ulid, bigint], got "x"
Fix: Fix each listed key in config/chatom.php or in the package config it names; if definitions are cached, run `php artisan chatom:optimize` again.
Docs: https://github.com/axiomasoft/chatom/blob/main/docs/operations/errors.md#invalid-configuration
```

Fix the listed keys, then rebuild the cache with `php artisan chatom:optimize` if you use it.

| Code | Meaning | Fix |
| --- | --- | --- |
| `CAP-FILES-002` | A space enables `attachments`, but the compiled plugin graph has no `MessageFileSource` | Install and enable `axiomasoft/chatom-attachments`, register a custom provider with `PluginRegistrar::messageFiles()`, or disable the feature in every space |

`CAP-FILES-002` is a compile diagnostic; the exception's wire error code remains `invalid_configuration`. The problem names each affected space:

```text
CAP-FILES-002 [<space>] attachments are enabled but no message file provider is registered. Install axiomasoft/chatom-attachments or register a MessageFileSource via PluginRegistrar::messageFiles().
```

## Invalid plugin graph

The enabled plugins do not form a valid graph: an unknown or conflicting module, a duplicate id, or a contribution outside the plugin's own namespace. Every line starts with a code: a `PLUGIN_*` code from the first table below, or a node, agent or contribution code from the second.

```text
Invalid chatom plugin graph (1 problem):
 - MODULE_UNKNOWN chatom.nope is not offered by any installed module
Fix: Each line starts with a code (see the docs tables); disable a broken plugin with `chatom.plugins.disabled` until it is fixed.
Docs: https://github.com/axiomasoft/chatom/blob/main/docs/operations/errors.md#invalid-plugin-graph
```

### Plugin problem codes

| Code | Meaning | Fix |
| --- | --- | --- |
| `PLUGIN_UNKNOWN_DISABLED` | `chatom.plugins.disabled` names an id no registered plugin has | Remove the id or register the plugin |
| `PLUGIN_DUPLICATE_ID` | Two registered classes declare the same plugin id | Keep one class per id |
| `PLUGIN_RESERVED_ID` | The id is reserved for chatom itself | Choose a vendor-prefixed id |
| `MODULE_UNKNOWN` | `chatom.modules` lists an id no installed module offers | Install the package that provides it, or remove the id |
| `MODULE_DISABLED_CONFLICT` | An id is in both `chatom.modules` and `chatom.plugins.disabled` | Keep it in one of the two lists |
| `PLUGIN_DATABASE` | A space connection uses a database driver the plugin does not support | Change the space connection or disable the plugin |
| `PLUGIN_FOREIGN_OPERATION` | An operation id does not start with the plugin's own segment | Prefix the operation id with the plugin segment |
| `PLUGIN_FOREIGN_NAMESPACE` | A contributed class lives outside the plugin's package namespace | Move the class into the plugin namespace |
| `PLUGIN_DUPLICATE_CONTRIBUTION` | Two plugins contribute the same stage, operation, node, agent, driver or capability id (core's own capabilities are taken) | Rename one contribution |
| `PLUGIN_INVALID_CONTRIBUTION` | A contribution is malformed (operation, agent, capability, driver, model, route, channel type, event family or node) | Fix the contribution the line names |

Other codes in a graph error come from node and agent declarations:

| Code | Meaning | Fix |
| --- | --- | --- |
| `NODE_UPGRADE_CHAIN` | The upgraders of a node do not cover every past version once, in order | Add or reorder upgraders, one per past version |
| `NODE_CHILD_STATE` | A child-state node lacks its state model or schema component, or is above version 1 or has upgraders; another storage kind declares a state model | Declare a model and a schema component of the same plugin; keep child-state nodes at version 1 |
| `NODE_HANDLER` | A node handler is not a usable handler class | Point it at a concrete handler class |
| `AGENT_ACTOR_PROVIDER` | An agent actor type or an origin in its allowlist has no registered agent actor provider | Register an agent provider for that type |

A manifest that is malformed on its own (for example an invalid id) is reported as [Invalid plugin](#invalid-plugin), not inside the graph error.

## Invalid plugin

One plugin class is malformed: it does not implement the plugin contract, its constructor needs arguments, or its manifest is invalid.

```text
Invalid chatom plugin (1 problem):
 - PLUGIN_INVALID_ID [Acme] must be dot-separated lowercase kebab-case segments, e.g. 'acme.badge'
Fix: Fix the plugin class named on each line, or disable it with `chatom.plugins.disabled`.
Docs: https://github.com/axiomasoft/chatom/blob/main/docs/operations/errors.md#invalid-plugin
```

| Code | Meaning |
| --- | --- |
| `PLUGIN_NOT_A_PLUGIN` | The class does not implement the plugin contract |
| `PLUGIN_CONSTRUCTOR` | The class needs constructor arguments; plugins are created without any |
| `PLUGIN_INVALID_ID` | The id is not dot-separated lowercase kebab-case |
| `PLUGIN_INVALID_RESOURCE_ROOT` | `resourceRoot` is relative or has a `..` segment |
| `PLUGIN_INVALID_DATABASE` | A supported database is not one of the known drivers |

See [Plugins](/advanced/plugins) for the manifest and the contribution rules.

## Invalid schema

Schema components and spaces cannot be compiled together: a component depends on an unknown component, a table is claimed by two components, a migration step is out of order, or a space declaration is inconsistent (connection, id strategy, table prefix).

```text
Invalid chatom schema (1 problem):
 - component [poll] depends on unknown component [votes]
Fix: Fix the component or space declaration named on each line, then run `php artisan chatom:schema:doctor`.
Docs: https://github.com/axiomasoft/chatom/blob/main/docs/operations/errors.md#invalid-schema
```

`php artisan chatom:schema:doctor` compares the compiled schema with the database; see [Schema commands](/operations/schema).

### Schema lifecycle codes

The schema commands print these codes in front of a message. They are not compile errors and not response codes.

| Code | Where | Meaning | Fix |
| --- | --- | --- | --- |
| `SCHEMA_COMPONENT_UNREGISTERED` | `chatom:schema:doctor` (warning) | The schema registry has steps of a component that is not in the compiled schema | Reinstall the package, or run `chatom:schema:uninstall --space=<space> --component=<component> --force` while it is installed |
| `SCHEMA_UNINSTALL_DEPENDENT` | `chatom:schema:uninstall` (exit 1) | Another component of the space, registered or not, depends on the one you are removing | Uninstall the dependent first |
| `SPACE_TABLE_OVERRIDE_UNKNOWN` | `chatom:schema:doctor` (warning) | A table override of a space names no logical table of a compiled component | Remove the override, or fix the table name |

## Invalid pipeline

The stage graph cannot be compiled: a malformed or duplicate operation or stage id, a stage that names an unknown operation or capability, a stage placed in a phase that only core may write to, or a plugin operation without its own `authorize` stage.

```text
Invalid operation pipeline (1 problem):
 - acme.audit: unknown operation [message.sendd]
Fix: Fix the operation or stage named on each line; `php artisan chatom:pipelines <operation>` prints the compiled order.
Docs: https://github.com/axiomasoft/chatom/blob/main/docs/operations/errors.md#invalid-pipeline
```

`php artisan chatom:pipelines <operation>` prints the order that compiles today.
