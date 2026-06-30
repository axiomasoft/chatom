/**
 * `@chatom/client` — framework-agnostic TypeScript client over the chatom REST
 * API (`api/v1/chatom`). Public surface: the {@link ChatomClient} class, the
 * {@link createChatomClient} factory, the typed {@link ChatomApiError}, and all
 * domain/request/pagination types.
 *
 * Realtime, the normalized store and optimistic updates are NOT part of this
 * package yet (planned as U2).
 */

import { ChatomClient, type ChatomClientOptions } from "./client.js";

export { ChatomClient } from "./client.js";
export type {
  ChatomClientOptions,
  ListChannelsOptions,
  PageOptions,
  PanelOptions,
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
  Member,
  Message,
  Reaction,
  Pin,
  Mention,
  Attachment,
  UnreadState,
  OnlineState,
  // request payloads
  CreateChannelInput,
  UpdateChannelInput,
  AddMemberInput,
  SendMessageInput,
  MessageAttachmentInput,
  EditMessageInput,
  ReactionInput,
  MarkReadInput,
  // pagination
  CursorPage,
  CursorPageLinks,
  CursorPageMeta,
  // error contract
  ChatomErrorCode,
  ChatomErrorBody,
  ChatomValidationErrorBody,
} from "./types.js";

/**
 * Convenience factory for {@link ChatomClient}. Equivalent to
 * `new ChatomClient(options)`.
 */
export function createChatomClient(
  options: ChatomClientOptions,
): ChatomClient {
  return new ChatomClient(options);
}
