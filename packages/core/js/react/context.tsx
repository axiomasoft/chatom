/**
 * `ChatomProvider` / `useChatom` — the root context pair that
 * threads the headless {@link ChatomChat} facade through the component tree.
 * Every other hook resolves the chat via {@link useChatom}.
 *
 * This mirrors `@axiomasoft/chatom/vue`'s `provideChatom`/`useChatom`: the provider holds a
 * single `ChatomChat` (one instance per logged-in actor) and every descendant
 * hook reads it from context. There is no per-render state here — the chat is a
 * stable object — so the context value is the chat itself.
 */

import { createContext, useContext, type ReactNode } from "react";
import { NodeRenderersProvider, type ReactChatomPlugin } from "./plugins.js";
import type { ChatomChat } from "@axiomasoft/chatom";
import { tLabel } from "../shared/i18n.js";

/** Context carrying the headless {@link ChatomChat} facade down the tree. */
const ChatomContext = createContext<ChatomChat | null>(null);
const LabelsContext = createContext<Record<string, string> | undefined>(undefined);

/** Props for {@link ChatomProvider}. */
export interface ChatomProviderProps {
  /** The headless reactive chat facade to provide to the subtree. */
  chat?: ChatomChat;
  plugins?: readonly ReactChatomPlugin[];
  /** Optional UI label overrides for i18n/localization. */
  labels?: Record<string, string>;
  /** The subtree that may consume the chat via hooks/components. */
  children?: ReactNode;
}

/**
 * Provide a {@link ChatomChat} instance to a subtree. Wrap your chat UI in it
 * once near the root, then any descendant hook can reach the chat via
 * {@link useChatom}.
 */
export function ChatomProvider({
  chat,
  plugins,
  labels,
  children,
}: ChatomProviderProps): ReactNode {
  const parent = useContext(LabelsContext);
  let content: ReactNode = <NodeRenderersProvider plugins={plugins}>{children}</NodeRenderersProvider>;
  if (labels) {
    content = (
      <LabelsContext.Provider value={parent ? { ...parent, ...labels } : labels}>
        {content}
      </LabelsContext.Provider>
    );
  }
  return chat ? <ChatomContext.Provider value={chat}>{content}</ChatomContext.Provider> : content;
}

/** @internal Read a localized label with English fallback inside React components. */
export function useT(): (key: string, fallback: string) => string {
  const labels = useContext(LabelsContext);
  return (key, fallback) => tLabel(labels, key, fallback);
}

/** @internal Join truthy CSS class segments. */
export function cx(...parts: (string | false | undefined)[]): string {
  return parts.filter(Boolean).join(" ");
}

/**
 * Read the provided {@link ChatomChat}. Throws a clear, actionable error when no
 * {@link ChatomProvider} is found, so a missing provider fails loudly at the
 * point of use rather than as a downstream `undefined`.
 */
export function useChatom(): ChatomChat {
  const chat = useContext(ChatomContext);
  if (chat === null) {
    throw new Error(
      "[@axiomasoft/chatom/react] No ChatomChat provided. Wrap your app in <ChatomProvider chat={chat}>.",
    );
  }
  return chat;
}
