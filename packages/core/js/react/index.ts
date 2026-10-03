/**
 * `@axiomasoft/chatom/react` — the React 18/19 adapter for the chatom UI-SDK (U3, plan §3.3).
 *
 * A deliberately THIN layer over `@axiomasoft/chatom`: it bridges the headless
 * facade's signal-based store to React via `useSyncExternalStore` (see
 * {@link useSignal}) and ships a context provider + hooks + minimal base
 * components. All chat logic — the normalized store, realtime, optimistic sends,
 * reconnect — lives in `@axiomasoft/chatom` and is NOT duplicated here.
 *
 * Theme: the base components reuse the same `chatom-*` class hooks as
 * `@axiomasoft/chatom/vue`, so styles come from the shared stylesheet. Import it once in your
 * app:  `import "@axiomasoft/chatom/vue/style.css";`  — this package ships no CSS of its own.
 *
 * Public surface: the signal bridge, the provider + `useChatom`, every hook, the
 * base components, and the component-override registry.
 */

// -- reactivity bridge --------------------------------------------------------
export { useSignal, useSelector } from "./useSignal.js";

// -- provider + root hook -----------------------------------------------------
export {
  ChatomProvider,
  type ChatomProviderProps,
  useChatom,
} from "./context.js";

// -- hooks --------------------------------------------------------------------
export {
  useChannels,
  type UseChannels,
  useChannel,
  type UseChannel,
  useMessages,
  type UseMessages,
  useSendMessage,
  type UseSendMessage,
  useTyping,
  type UseTyping,
  usePresence,
  type UsePresence,
  useReactions,
  type UseReactions,
  useReadReceipts,
  type UseReadReceipts,
} from "./hooks/index.js";

// -- components + override registry + mention helper --------------------------
export {
  Avatar,
  type AvatarProps,
  MessageBody,
  type MessageBodyProps,
  MessageItem,
  type MessageItemProps,
  MessageList,
  type MessageListProps,
  type MessageRowRenderProps,
  MessageInput,
  type MessageInputProps,
  TypingIndicator,
  type TypingIndicatorProps,
  ChannelList,
  type ChannelListProps,
  ChannelView,
  type ChannelViewProps,
  // override registry (plan §4.1)
  ChatomComponents,
  type ChatomComponentsProps,
  useComponents,
  resolveComponent,
  type ComponentOverrides,
  type ComponentKey,
  // mention parsing
  parseMentions,
  type BodySegment,
  type MentionResolver,
} from "./components/index.js";

export { RendererRegistry, ChatomRegistryError, useNodeRenderers, type ReactChatomPlugin, type NodeRenderer } from "./plugins.js";
export { ChatomContent, type ChatomContentProps } from "./content/ChatomContent.js";
export { ExtensionFallbackNode, UnknownNode, LinkCardRenderer, type NodeProps } from "./content/nodes.js";
