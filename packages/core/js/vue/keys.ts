/**
 * Typed `provide`/`inject` keys (U3, plan §3.3). Kept in one module so the
 * provider components and the consuming composables agree on the exact symbol
 * and type without an import cycle.
 */

import type { InjectionKey } from "vue";
import type { ChatomChat } from "@axiomasoft/chatom";

/** Injection key carrying the headless {@link ChatomChat} facade down the tree. */
export const chatomKey: InjectionKey<ChatomChat> = Symbol("chatom");
