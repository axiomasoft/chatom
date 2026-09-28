/**
 * Typed `provide`/`inject` key for the Vue forum layer (F2). Kept in one module
 * so the provider (`ForumProvider` / `ForumPlugin`) and every consuming composable
 * agree on the exact symbol + type without an import cycle — mirrors
 * `@axiomasoft/chatom/vue`'s `chatomKey`.
 */

import type { InjectionKey } from "vue";
import type { ForumClient } from "../core/client.js";

/** Injection key carrying the framework-agnostic {@link ForumClient} down the tree. */
export const forumKey: InjectionKey<ForumClient> = Symbol("chatom-forum");
