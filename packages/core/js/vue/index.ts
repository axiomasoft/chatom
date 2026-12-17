/**
 * `@axiomasoft/chatom/vue` — the Vue 3 adapter for the chatom UI-SDK.
 *
 * A deliberately THIN layer over `@axiomasoft/chatom`: it bridges the headless
 * facade's signal-based store to Vue reactivity (see {@link useSignal}) and
 * ships provide/inject composables + minimal base components. All chat logic —
 * the normalized store, realtime, optimistic sends, reconnect — lives in
 * `@axiomasoft/chatom` and is not duplicated here.
 *
 * Public surface: the reactivity bridge, every composable, the base components,
 * and the {@link ChatomPlugin}.
 */

// -- reactivity bridge --------------------------------------------------------
export { useSignal, useSelector } from "./reactivity.js";

// -- provide/inject key (advanced / custom providers) -------------------------
export { chatomKey } from "./keys.js";

// -- composables --------------------------------------------------------------
export {
  provideChatom,
  useChatom,
  useChannels,
  type UseChannels,
  useChannel,
  type UseChannel,
  useMessages,
  type UseMessages,
  useComposerDraft,
  type ComposerBeforeSend,
  type ComposerDraft,
  type ComposerDraftAdapter,
  type ComposerDraftChange,
  type ComposerDraftFlush,
  type ComposerDraftSnapshot,
  type ComposerDraftState,
  type ComposerSendAttempt,
  type UseComposerDraft,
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
  useMessageActions,
  type UseMessageActions,
  useExtensionAction,
  type UseExtensionAction,
  type ExtensionOptimistic,
} from "./composables/index.js";

// -- components ---------------------------------------------------------------
export {
  ChatProvider,
  ChannelList,
  ChannelView,
  MessageList,
  MessageItem,
  MessageInput,
  TypingIndicator,
  // full message anatomy
  Avatar,
  MessageBody,
  MessageReactions,
  MessageActions,
  ReactionPicker,
  // component-override registry
  ChatomComponents,
  provideComponents,
  provideReactiveComponents,
  useComponents,
  resolveComponent,
  type ComponentOverrides,
  type ComponentKey,
  // mention parsing
  parseMentions,
  type BodySegment,
  type MentionResolver,
} from "./components/index.js";

// -- content — JSON-document renderer + node registry ---------------
export {
  // the document walker
  ChatomContent,
  // node-renderer registry API (open key-space; mirrors the component registry)
  provideNodes,
  useNodes,
  resolveNode,
  nodesKey,
  type NodeRegistry,
  // base node components + defaults map (override any via provideNodes)
  BASE_NODES,
  ParagraphNode,
  TextNode,
  MentionNode,
  LinkNode,
  EmojiNode,
  ExtensionFallbackNode,
  UnknownNode,
  // -- nodes — per-slug renderer registry + resolved state ------
  provideExtensions,
  useExtensions,
  useExtensionState,
  resolveExtensionData,
  provideMessageContext,
  injectMessageContext,
  extensionsKey,
  extensionStateKey,
  messageContextKey,
  type ExtensionRegistry,
  type MessageContext,
  // default extension renderers + the default map (override via provideExtensions)
  DEFAULT_EXTENSIONS,
  LinkCardRenderer,
} from "./content/index.js";

// -- widget — embeddable launcher + popup/drawer/page shells --
export {
  ChatomWidget,
  ChatLauncher,
  ChatWindow,
  PopupShell,
  DrawerShell,
  PageShell,
  useFocusTrap,
  useTotalUnread,
} from "./widget/index.js";

// -- plugin -------------------------------------------------------------------
export { ChatomPlugin, type ChatomPluginOptions } from "./plugin.js";

// -- theme — optional runtime light/dark; CSS ships as "@axiomasoft/chatom/vue/style.css"
export {
  useTheme,
  type ChatomTheme,
  type UseTheme,
  type UseThemeOptions,
  ChatomThemeProvider,
} from "./theme/index.js";

export { createChatom, registerNodeRenderer, RendererRegistry, ChatomRegistryError, type CreateChatomOptions } from "./plugins.js";
