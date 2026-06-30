/**
 * Playground-only injection key carrying the demo counter's message context
 * (channel + message id) down to {@link CounterRenderer}, since the published
 * `ChatomContent` walker stays kind-agnostic and does not thread message context
 * to extension renderers.
 */
import type { InjectionKey } from "vue";

export interface CounterContext {
  channelId: string;
  messageId: string;
}

export const counterContextKey: InjectionKey<CounterContext> =
  Symbol("playground:counter-context");
