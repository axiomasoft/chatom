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
/** An actor identifier. Always a string on the wire, even when the host uses ints. */
export type UserId = string;

// ---------------------------------------------------------------------------
// Enums (string unions mirroring the PHP backed enums)
// ---------------------------------------------------------------------------

/** `Chatom\Members\Enums\MemberRole`. */
export type MemberRole = "owner" | "moderator" | "member" | "guest";

/** `Chatom\Messages\Enums\MessageType`. */
export type MessageType =
  | "regular"
  | "system"
  | "ephemeral"
  | "error"
  | "deleted";

/** `Chatom\Messages\Enums\MessageStatus` (server-side lifecycle). */
export type MessageStatus = "sending" | "sent" | "delivered" | "read";

/** `Chatom\Attachments\Enums\AttachmentType`. */
export type AttachmentType = "image" | "document" | "voice" | "video";

/** `Chatom\Messages\Enums\DeleteScope`. */
export type DeleteScope = "self" | "everyone";

// ---------------------------------------------------------------------------
// Message document (the canonical JSON body, plan §0.1)
// ---------------------------------------------------------------------------

/**
 * The chatom document schema (TipTap/ProseMirror-shaped, chatom-owned). The
 * server emits this canonical structure as `Message.content`; the derived
 * plaintext stays on `Message.body` for search/notifications/fallback.
 *
 * The schema is **lossless under forward/backward versions**: an engine that
 * does not know a `type` must still preserve and render it (via `unknownNode`),
 * never drop or blank it. The TS shapes mirror the locked contract exactly, but
 * the unions stay OPEN (`ChatomUnknownNode`) so a newer/older server's node is
 * still representable — `node.type` is the only discriminator the wire promises.
 */

/**
 * Inline text mark — the canonical/wire shape is an OBJECT `{ type }`, matching
 * the backend `DocumentValidator` (a text-node mark MUST be `{type:"bold"}`; a
 * bare-string mark is REJECTED). `type` is `bold`/`italic`/`code`, kept OPEN
 * (`string & {}`) for forward-compat, with optional `attrs` for future
 * mark-level attributes (e.g. a future `link` mark's href). The frontend emits
 * this object form; renderers additionally NORMALIZE a legacy/hostile bare
 * string defensively so they never break on unexpected data.
 */
export interface ChatomTextMark {
  type: "bold" | "italic" | "code" | (string & {});
  attrs?: Record<string, unknown>;
}

/** A run of text with optional inline marks. */
export interface ChatomTextNode {
  type: "text";
  text: string;
  marks?: ChatomTextMark[];
}

/** A user mention. Display text is `label ?? "@" + userId`. */
export interface ChatomMentionNode {
  type: "mention";
  attrs: {
    userId: UserId;
    label?: string;
  };
}

/** A hyperlink wrapping inline content. `href` is validated server-side (http/https/mailto). */
export interface ChatomLinkNode {
  type: "link";
  attrs: {
    href: string;
  };
  content: ChatomInlineNode[];
}

/** An emoji — a unicode `emoji`, else a `:shortcode:` fallback. */
export interface ChatomEmojiNode {
  type: "emoji";
  attrs: {
    emoji?: string;
    shortcode?: string;
  };
}

/**
 * An embedded extension node (poll, map, image card, …). Carries everything an
 * engine needs to render via the extension registry, plus a `fallbackText` an
 * engine renders when no renderer is registered for `ext` (plan §0.1, §B).
 */
export interface ChatomExtensionNode {
  type: "extension";
  attrs: {
    /** Extension slug, `vendor.kind` (e.g. `chatom.poll`). */
    ext: string;
    /** Stable per-node id, keys the extension's child-row state. */
    instanceId: string;
    /** Schema/render version of the extension payload. */
    version: number;
    /** The extension's self-contained payload (snapshot). */
    data: Record<string, unknown>;
    /** Plaintext shown when no renderer matches `ext` — never blank/crash. */
    fallbackText: string;
    /** Optional live read-through pointer to a consumer-owned object. */
    source?: Record<string, unknown>;
  };
}

/**
 * An unknown node — a `type` this client version does not model. Preserved
 * losslessly so an engine can still fall back to `unknownNode` (and a future
 * version can render it). Any node whose `type` is not a known literal lands
 * here; container nodes may still carry `content`.
 */
export interface ChatomUnknownNode {
  type: string & {};
  attrs?: Record<string, unknown>;
  content?: ChatomNode[];
  text?: string;
  marks?: ChatomTextMark[];
}

/** An inline-level node (lives inside a block's `content`). */
export type ChatomInlineNode =
  | ChatomTextNode
  | ChatomMentionNode
  | ChatomLinkNode
  | ChatomEmojiNode
  | ChatomExtensionNode
  | ChatomUnknownNode;

/** A block-level node (a direct child of the document). */
export interface ChatomParagraphNode {
  type: "paragraph";
  content: ChatomInlineNode[];
}

/** Any node in the document tree — block or inline, known or unknown. */
export type ChatomNode =
  | ChatomParagraphNode
  | ChatomInlineNode
  | ChatomUnknownNode;

/**
 * The canonical message body document. `schemaVersion` lets engines detect a
 * newer document shape; `content` is the ordered list of block nodes.
 */
export interface MessageDocument {
  schemaVersion: number;
  type: "doc";
  content: ChatomNode[];
}

// ---------------------------------------------------------------------------
// Resource shapes (read transformations returned by the API)
// ---------------------------------------------------------------------------

/** Mirror of `ChannelResource`. */
export interface Channel {
  id: ChannelId;
  revision: number;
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

/** Bounded authoritative channel replacement returned by the recovery route. */
export interface RecoverySnapshot {
  disposition: "replace" | "clear";
  reason: string | null;
  schema: number;
  checkpoint_verdict: string;
  checkpoint: string;
  replacement: string[];
  history_continuation: string | null;
  /** HTTP history cursor; distinct from the recovery checkpoint. */
  history_cursor: string | null;
  viewer: { last_read_position: number | null };
  channel: Channel | null;
  members: Array<ChannelMember & { revision: number }>;
  removed_member_ids: UserId[];
  messages: Array<{
    id: MessageId;
    channel_id: ChannelId;
    sender_id: UserId;
    type: MessageType;
    status: MessageStatus | "pending" | "hidden";
    position: number;
    revision: number;
    visible: boolean;
    deleted: boolean;
    body: string | null;
    content: MessageDocument | null;
    created_at: string | null;
    updated_at: string | null;
    edited_at: string | null;
    silent: boolean;
    reply_to_id: MessageId | null;
    parent_id: MessageId | null;
    reply_count: number;
    client_message_id: string | null;
    extra_data: Record<string, unknown> | null;
  }>;
  reactions: Array<{ id: string; message_id: MessageId; user_id: UserId; emoji: string }>;
  pins: Array<{ id: string; message_id: MessageId }>;
  nodes: Array<{ message_id: MessageId; revision: number; content: MessageDocument }>;
  high_position: number;
  core_only: boolean;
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

/**
 * Mirror of `ExtensionResource` / `Chatom\Documents\Data\ResolvedExtension`
 * (Slice 4) — one resolved extension instance carried alongside the message.
 *
 * The server emits a `nodes[]` companion on each message: for every
 * `extension` node in {@link MessageDocument} content, the kind's resolved
 * instance state keyed by {@link instanceId}. The frontend matches each entry to
 * its `content` extension node by `instanceId` and renders the kind's per-engine
 * component; `data` is the RESOLVED instance state — for a stateful kind the
 * child-row state MERGED onto the node snapshot, for a render-only kind the
 * node's own `attrs.data` passthrough. When no entry matches a node, the engine
 * renders from the node's `attrs.data` snapshot directly.
 *
 * Field names and nullability are EXACT — do not drift from the wire.
 */
export interface MessageExtension {
  /** Extension slug, `vendor.kind` (e.g. `chatom.link-card`) — matches `node.attrs.ext`. */
  type: string;
  /** Schema/render version of the extension payload. */
  version: number;
  /** Stable per-node id — matches the `content` node's `attrs.instanceId`. */
  instanceId: string;
  /** Plaintext shown when no renderer matches; `null` when the node carries none. */
  fallbackText: string | null;
  /** The resolved instance state (node snapshot with any child-row state merged over). */
  data: Record<string, unknown>;
  /** `unknown` when the node is opaque (its plugin is gone or older than the data); show `fallbackText`. Absent on older servers. */
  status?: "ok" | "unknown";
  /** Why a node is `unknown`: `unregistered`, `future_version`, `invalid_version` or `upgrade_failed`. */
  reason?: "unregistered" | "future_version" | "invalid_version" | "upgrade_failed" | null;
}

/** Mirror of `MessageResource`. */
export interface Message {
  id: MessageId;
  channel_id: ChannelId;
  sender_id: UserId;
  type: MessageType;
  status: MessageStatus;
  /** Current mutation revision; send it with revision-guarded edits and moderation. */
  revision?: number;
  /**
   * The server-derived plaintext projection of {@link content} — text nodes +
   * mention display text, `\n\n` between blocks. Used for search, push previews
   * and as the back-compat fallback when {@link content} is absent. `null` for
   * a body-less message (e.g. an attachment-only or deleted message).
   */
  body: string | null;
  /**
   * The canonical message body as a structured JSON document (plan §0). Optional
   * on the wire: older data and plain-string sends have no document — the UI then
   * falls back to rendering {@link body}. When present, engines render it through
   * the node→component registry. See {@link MessageDocument}.
   */
  content?: MessageDocument | null;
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
   * a space enriches `extra`, the value flows here. UI treats `undefined`/`null`
   * as "no attachments". Each item mirrors {@link Attachment}.
   */
  attachments?: Attachment[] | null;
  /**
   * Resolved extension instances carried by the message (Slice 4) — one entry
   * per `extension` node in {@link content}, keyed by `instanceId`. The read
   * `MessageResource` emits this companion via `ExtensionResource`; the UI matches
   * each entry to its content node by `instanceId` and renders the kind's
   * component, the resolved `data` overriding the node's `attrs.data` snapshot.
   * `undefined`/`null` means "no resolved nodes" — render-only nodes then
   * draw from their own snapshot. Each item mirrors {@link MessageExtension}.
   */
  nodes?: MessageExtension[] | null;
  /** `null` unless the active space enriches via presentMessage(). */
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
  space?: string | null;
  member_ids?: UserId[];
  settings?: Record<string, unknown>;
  extra_data?: Record<string, unknown>;
}

/** Body of `PATCH channels/{id}` (`UpdateChannelRequest`). */
export interface UpdateChannelInput {
  revision: number;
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
  revision: number;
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

/**
 * Body of `POST messages/{message}/nodes/{instance}/actions` (Slice 6a) —
 * a user-initiated interactive action on a stateful extension instance, routed
 * server-side by the kind's stable `slug`+`actionId` (never positional). The
 * `idempotencyKey` collapses a retried/duplicated attempt to one transition and
 * lets the optimistic actor skip its OWN actor-tagged `extension.updated` echo.
 */
export interface ExtensionActionInput {
  /** The action the kind's handler routes on (e.g. `vote`, `increment`). */
  actionId: string;
  /** The action's value (kind-specific: an option id, a delta, a flag, …). */
  value?: unknown;
  /** Stable per-attempt id; the core dedups on it and echoes it back. */
  idempotencyKey: string;
}

/**
 * Response of the extension-action endpoint: `{ data }` carrying the ACTOR's own
 * projected instance state — the source of truth the optimistic flow reconciles
 * against. (The realtime `extension.updated` broadcast carries the AGGREGATE
 * state for everyone else.)
 */
export interface ExtensionActionResult {
  /** The actor's projected instance state after the action. */
  data: Record<string, unknown>;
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
  | "actor_not_found"
  | "invalid_command"
  | "unknown_actor_type"
  | "unknown_event"
  | "action_not_allowed"
  | "capability_absent"
  | "channel_not_found"
  | "direct_channels_unsupported"
  | "duplicate_extension"
  | "extension_instance_not_found"
  | "extension_not_interactive"
  | "fingerprint_mismatch"
  | "fingerprint_version"
  | "frozen"
  | "frozen_definition"
  | "feature_unavailable"
  | "internal_error"
  | "invalid_channel_type"
  | "invalid_configuration"
  | "invalid_extension_definition"
  | "invalid_intent"
  | "invalid_pipeline"
  | "message_not_found"
  | "message_rejected"
  | "mixed_connection"
  | "not_a_member"
  | "rate_limit_exceeded"
  | "repair_refused"
  | "reaction_not_allowed"
  | "receipt_contention"
  | "receipt_isolation"
  | "receipt_intent"
  | "shared_storage"
  | "stale_revision"
  | "stale_scope"
  | "storage_driver_unavailable"
  | "unauthorized"
  | "unauthenticated"
  | "unknown_extension"
  | "unknown_space"
  | "unknown_space_connection"
  | "validation_failed"
  | `${string}.${string}`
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
