/**
 * `@axiomasoft/chatom` — framework-agnostic TypeScript client over the chatom REST
 * API (`api/v1/chatom`). Public surface: the {@link ChatomClient} class, the
 * {@link createChatomClient} factory, the typed {@link ChatomApiError}, and all
 * domain/request/pagination types.
 *
 * The reactive layer — a normalized store, a realtime transport contract,
 * optimistic sends and reconnect reconciliation — builds on this surface without
 * changing it. Framework bindings (Vue/React) live in sibling packages.
 */

import type { Attachment as WireAttachment } from "../generated/resources.js";
import { ChatomClient, type ChatomClientOptions } from "./client.js";

export { ChatomClient } from "./client.js";
export type {
  ChatomClientOptions,
  ListChannelsOptions,
  PageOptions,
  SpaceOptions,
  DeleteMessageOptions,
  SearchOptions,
  UploadAttachmentOptions,
} from "./client.js";

export {
  ChatomApiError,
  HttpClient,
  type AuthHeaders,
  type FetchLike,
  type HeaderRecord,
  type HttpClientOptions,
  type HttpMethod,
  type QueryParams,
  type QueryValue,
  type RequestOptions,
} from "./http.js";

export { mentionActor } from "./mentions.js";

export type {
  // identifiers
  ChannelId,
  MessageId,
  UserId,
  // enums
  MemberRole,
  MessageType,
  MessageStatus,
  AttachmentType,
  DeleteScope,
  // resources
  Channel,
  ChannelMember,
  RecoverySnapshot,
  Member,
  Message,
  Reaction,
  Pin,
  Mention,
  Attachment,
  MessageExtension,
  UnreadState,
  OnlineState,
  // message message-document
  MessageDocument,
  ChatomNode,
  ChatomInlineNode,
  ChatomParagraphNode,
  ChatomTextNode,
  ChatomTextMark,
  ChatomMentionNode,
  ChatomLinkNode,
  ChatomEmojiNode,
  ChatomExtensionNode,
  ChatomUnknownNode,
  // request payloads
  CreateChannelInput,
  UpdateChannelInput,
  AddMemberInput,
  SendMessageInput,
  MessageAttachmentInput,
  EditMessageInput,
  ReactionInput,
  MarkReadInput,
  ExtensionActionInput,
  ExtensionActionResult,
  // pagination
  CursorPage,
  CursorPageLinks,
  CursorPageMeta,
  // error contract
  ChatomErrorCode,
  Problem,
  ErrorCode,
  ActorRef,
  WireFields,
  Envelope,
  ChatomEvent,
  UnknownChatomEvent,
} from "./types.js";

/**
 * Convenience factory for {@link ChatomClient}. Equivalent to
 * `new ChatomClient(options)`.
 */
export function createChatomClient(options: ChatomClientOptions): ChatomClient {
  return new ChatomClient(options);
}

// ---------------------------------------------------------------------------
// Reactive layer
// ---------------------------------------------------------------------------

export {
  createSignal,
  derive,
  type Signal,
  type ReadableSignal,
  type SignalListener,
  type SignalReader,
  type Unsubscribe,
} from "./signal.js";

export {
  ChatomStore,
  type NormalizedState,
  type StoredMessage,
  type OutgoingStatus,
  type ChannelCursor,
} from "./store.js";

export {
  NullTransport,
  FakeTransport,
  LaravelEchoTransport,
  channelName,
  userChannelName,
  type ChatomTransport,
  type ConnectionState,
  type TransportEventHandler,
  type LaravelEchoTransportOptions,
  type EchoLike,
  type EchoChannelLike,
  type EchoConnectorLike,
} from "./transport.js";

export { applyEvent, bindChannelRealtime } from "./realtime.js";

export {
  sendOptimistic,
  retryOptimistic,
  reconcileChannelAfterReconnect,
  BackoffScheduler,
  defaultClientMessageId,
  type OptimisticSend,
  type SendOptimisticOptions,
  type BackoffOptions,
  type ClientMessageIdFactory,
} from "./optimistic.js";

export {
  dispatchExtensionAction,
  defaultIdempotencyKey,
  type ExtensionActionDispatch,
  type ExtensionActionOptions,
  type IdempotencyKeyFactory,
} from "./extensionActions.js";

export {
  ChatomChat,
  ChannelHandle,
  createChatomChat,
  type ChatomChatOptions,
  type ChannelsFacade,
} from "./chat.js";

export {
  RendererRegistry,
  ChatomRegistryError,
  type ChatomPlugin,
  type ChatomNodeDefinition,
} from "./plugins.js";

export { KNOWN_EVENT_TYPES } from "../generated/events.js";

/**
 * A file of a message as the core hands it out: `type`, `url`, `size_bytes`, `name`, `meta` and the `index` of the file
 * in the message's ordered list (a voice-message node points at it with `attachmentIndex`). A renderer slot takes this type.
 */
export type FileReference = WireAttachment;
