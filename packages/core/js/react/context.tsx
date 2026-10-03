/**
 * `ChatomProvider` / `useChatom` (U3, plan §3.3) — the root context pair that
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

/** Context carrying the headless {@link ChatomChat} facade down the tree. */
const ChatomContext = createContext<ChatomChat | null>(null);
ChatomContext.displayName = "ChatomContext";

/** Props for {@link ChatomProvider}. */
export interface ChatomProviderProps {
  /** The headless reactive chat facade to provide to the subtree. */
  chat?: ChatomChat;
  plugins?: readonly ReactChatomPlugin[];
  /** The subtree that may consume the chat via hooks/components. */
  children?: ReactNode;
}

/**
 * Provide a {@link ChatomChat} instance to a subtree. Wrap your chat UI in it
 * once near the root, then any descendant hook can reach the chat via
 * {@link useChatom}.
 *
 *   <ChatomProvider chat={chat}>
 *     <ChannelView channelId={id} />
 *   </ChatomProvider>
 */
export function ChatomProvider({
  chat,
  plugins,
  children,
}: ChatomProviderProps): ReactNode {
  const content = <NodeRenderersProvider plugins={plugins}>{children}</NodeRenderersProvider>;
  return chat ? <ChatomContext.Provider value={chat}>{content}</ChatomContext.Provider> : content;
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
      "[@axiomasoft/chatom/react] No ChatomChat provided. Wrap your app in " +
        "<ChatomProvider chat={chat}>.",
    );
  }
  return chat;
}
