---
title: Extending chatom
description: Choose between a plugin, a space, configuration, a driver and an event listener when you need chatom to do something it does not do by default.
---

# Extending chatom

<!-- source: packages/core/src/Plugins/PluginRegistrar.php, packages/core/src/Spaces/Space.php, packages/core/config/chatom.php -->

chatom has five ways to change or extend its behavior. Pick the smallest one that does the job.

| You want to | Use | Read |
| --- | --- | --- |
| Change a limit, a flag, a channel type or a driver name | **Configuration** in `config/chatom.php` | [Configuration](/reference/configuration), [Config schema](/reference/config-schema) |
| Give one part of your product its own isolated chat | A **space** | [Spaces](/concepts/spaces), [Add a space](/guides/add-a-space) |
| Use another storage, search, push, presence or broadcast backend | A **driver** | [Drivers](/reference/drivers), [Drivers in a plugin](/advanced/plugins#drivers) |
| React to something that already happened | An **event listener** on a domain event | [Events and console commands](/reference/events-and-commands) |
| Add a node type, a stage on an existing operation, a new write, a table, a route, a command or a bot | A **plugin** | [Writing a plugin](/advanced/plugins), [Building a bot](/advanced/agents) |

## Rules of thumb

- **Configuration before code.** If a setting exists, use it. Channel types and their grants are configuration, not code.
- **A space is for isolation, not for features.** Add a space when messages must not mix with other chats. Add a plugin when you need new behavior.
- **Listeners observe, stages decide.** A listener runs after commit and cannot undo anything. To reject or change a write, add a stage in the operation pipeline ([Operation pipelines](/advanced/pipelines)).
- **A plugin is the only way to add to the core's tables or document nodes.** Never write to a table that another package owns, and never import `Internal` classes.
- **Host overrides are narrower than plugins.** A space can add stages, choose drivers, override policies and set typed settings for its own chat; it cannot remove core authorization or persistence. See [Host overrides and identity](/advanced/plugins#host-overrides-and-identity).

## Identity and schema

Identity belongs to your application: [Authorize actors](/guides/authorize-actors). Tables of your own come from a schema component in a plugin: [Schema lifecycle](/advanced/schema).

## Testing an extension

Whatever you extend, test it with the testkit: [Testing plugins](/advanced/testing-plugins).
