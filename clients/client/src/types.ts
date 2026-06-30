/**
 * Domain types for the chatom REST API.
 *
 * Every shape here mirrors a JsonResource / request contract of the PHP core,
 * verified against `docs/reference/rest-api.md` and the actual
 * `packages/core/src/Http/Resources/*` classes. Field names and nullability are
 * exact — do not drift from the wire.
 */

// ---------------------------------------------------------------------------
// Identifiers
// ---------------------------------------------------------------------------

/** A channel id (ULID string on the wire). */
export type ChannelId = string;
/** A message id (ULID string on the wire). */
export type MessageId = string;
/** An actor id. Always a string on the wire, even when the host uses ints. */
export type UserId = string;

// ---------------------------------------------------------------------------
// Enums (string unions mirroring the PHP backed enums)
// ---------------------------------------------------------------------------

/** `Chatom\Enums\Members\MemberRole`. */
export type MemberRole = "owner" | "moderator" | "member" | "guest";

/** `Chatom\Enums\Messages\MessageType`. */
export type MessageType =
  | "regular"
  | "system"
  | "ephemeral"
  | "error"
  | "deleted";

/** `Chatom\Enums\Messages\MessageStatus` (server-side lifecycle). */
export type MessageStatus = "sending" | "sent" | "delivered" | "read";

/** `Chatom\Enums\Attachments\AttachmentType`. */
export type AttachmentType = "image" | "document" | "voice" | "video";

/** `Chatom\Enums\Messages\DeleteScope`. */
export type DeleteScope = "self" | "everyone";

// ---------------------------------------------------------------------------
// Resource shapes (read transformations returned by the API)
// ---------------------------------------------------------------------------

/** Mirror of `ChannelResource`. */
export interface Channel {
  id: ChannelId;
  type: string;
  name: string | null;
  frozen: boolean;
  member_count: number;
  settings: Record<string, unknown> | null;
  extra_data: Record<string, unknown> | null;
  last_message_at: string | null;
  archived_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

/** Mirror of `MemberResource`. */
export interface ChannelMember {
  channel_id: ChannelId;
  user_id: UserId;
  role: MemberRole;
  unread_count: number;
  notifications: boolean;
  joined_at: string;
  left_at: string | null;
  muted_until: string | null;
  last_read_at: string | null;
  last_read_message_id: MessageId | null;
}

/** Alias — the core calls the membership a "member". */
export type Member = ChannelMember;

/** Mirror of `AttachmentResource`. */
export interface Attachment {
  type: AttachmentType;
  url: string;
  size_bytes: number;
  name: string | null;
  meta: Record<string, unknown> | null;
}

/** Mirror of `MessageResource`. */
export interface Message {
  id: MessageId;
  channel_id: ChannelId;
  sender_id: UserId;
  type: MessageType;
  status: MessageStatus;
  body: string | null;
  silent: boolean;
  reply_to_id: MessageId | null;
  parent_id: MessageId | null;
  reply_count: number;
  /** Map of emoji -> count, e.g. `{ "👍": 2 }`. */
  reaction_summary: Record<string, number> | null;
  client_message_id: string | null;
  extra_data: Record<string, unknown> | null;
  edited_at: string | null;
  created_at: string | null;
  updated_at: string | null;
  /**
   * Attachments carried by the message. Optional on the wire — the core's read
   * `MessageResource` does not yet emit it (see plan §6.2); when it does, or when
   * a panel enriches `extra`, the value flows here. UI treats `undefined`/`null`
   * as "no attachments". Each item mirrors {@link Attachment}.
   */
  attachments?: Attachment[] | null;
  /** `null` unless the active panel enriches via presentMessage(). */
  extra: Record<string, unknown> | null;
}

/** Mirror of `ReactionResource`. */
export interface Reaction {
  id: string;
  message_id: MessageId;
  user_id: UserId;
  emoji: string;
  created_at: string | null;
}

/** Mirror of `PinResource`. `message` is present only on list reads. */
export interface Pin {
  id: string;
  channel_id: ChannelId;
  message_id: MessageId;
  message?: Message;
  pinned_by: UserId;
  pinned_at: string;
}

/** Mirror of `MentionResource`. `message` is eager-loaded by the inbox. */
export interface Mention {
  id: string;
  message_id: MessageId;
  message?: Message;
  created_at: string | null;
}

/** `POST channels/{id}/read` and `GET channels/{id}/unread`. */
export interface UnreadState {
  channel_id: ChannelId;
  unread_count: number;
}

/** `GET channels/{id}/online`. */
export interface OnlineState {
  channel_id: ChannelId;
  online: UserId[];
}

// ---------------------------------------------------------------------------
// Request payloads (write contracts)
// ---------------------------------------------------------------------------

/** Body of `POST channels` (`CreateChannelRequest`). */
export interface CreateChannelInput {
  type: string;
  name?: string | null;
  panel?: string | null;
  member_ids?: UserId[];
  settings?: Record<string, unknown>;
  extra_data?: Record<string, unknown>;
}

/** Body of `PATCH channels/{id}` (`UpdateChannelRequest`). */
export interface UpdateChannelInput {
  name?: string | null;
  settings?: Record<string, unknown>;
  extra_data?: Record<string, unknown>;
}

/** Body of `POST channels/{id}/members` (`AddMemberRequest`). */
export interface AddMemberInput {
  user_id: UserId;
  role?: MemberRole;
}

/** An item of `attachments[]` in a send-message body (already-uploaded binary). */
export interface MessageAttachmentInput {
  type: AttachmentType;
  url: string;
  size_bytes: number;
  name?: string | null;
  meta?: Record<string, unknown>;
}

/** Body of `POST channels/{id}/messages` (`SendMessageRequest`). */
export interface SendMessageInput {
  /** Required unless at least one attachment is present. */
  body?: string | null;
  type?: MessageType;
  reply_to_id?: string | null;
  parent_id?: string | null;
  client_message_id?: string | null;
  silent?: boolean;
  mentions?: UserId[];
  attachments?: MessageAttachmentInput[];
  extra_data?: Record<string, unknown>;
}

/** Body of `PATCH messages/{id}` (`EditMessageRequest`). */
export interface EditMessageInput {
  body: string;
  extra_data?: Record<string, unknown> | null;
}

/** Body of `POST`/`DELETE messages/{id}/reactions` (`AddReactionRequest`). */
export interface ReactionInput {
  emoji: string;
}

/** Body of `POST channels/{id}/read` (`MarkReadRequest`). */
export interface MarkReadInput {
  up_to?: string | null;
}

// ---------------------------------------------------------------------------
// Cursor pagination
// ---------------------------------------------------------------------------

/** `links` block of a Laravel cursor-paginated collection. */
export interface CursorPageLinks {
  first: string | null;
  last: string | null;
  prev: string | null;
  next: string | null;
}

/** `meta` block of a Laravel cursor-paginated collection. */
export interface CursorPageMeta {
  path: string;
  per_page: number;
  next_cursor: string | null;
  prev_cursor: string | null;
}

/** A Laravel cursor-paginated resource collection. */
export interface CursorPage<T> {
  data: T[];
  links: CursorPageLinks;
  meta: CursorPageMeta;
}

// ---------------------------------------------------------------------------
// Error contract
// ---------------------------------------------------------------------------

/**
 * Machine-readable error codes from the exception → status table.
 * String-literal union for known codes, widened with `(string & {})` so
 * unmapped/fallback codes still type-check without losing autocomplete.
 */
export type ChatomErrorCode =
  | "unauthenticated"
  | "channel_not_found"
  | "message_not_found"
  | "not_a_member"
  | "action_not_allowed"
  | "reaction_not_allowed"
  | "rate_limit_exceeded"
  | "attachment_too_large"
  | "message_rejected"
  | "attachments_disabled"
  | "invalid_channel_type"
  | "direct_channels_unsupported"
  | (string & {});

/** Uniform domain-error body: `{ error, message }`. */
export interface ChatomErrorBody {
  error: ChatomErrorCode;
  message: string;
}

/**
 * Laravel `FormRequest` validation failure (`422`): `{ message, errors }`.
 * Distinct from the domain-error body above.
 */
export interface ChatomValidationErrorBody {
  message: string;
  errors: Record<string, string[]>;
}
