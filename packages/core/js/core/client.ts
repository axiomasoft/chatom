/**
 * `ChatomClient` — the typed, framework-agnostic REST client over the chatom
 * core API (prefix `api/v1/chatom`). One method per documented endpoint, grouped
 * by domain. Cursor-aware list reads, named-options objects for multi-parameter
 * calls, and an optional `space` selector threaded into every space-aware query.
 *
 * No realtime, store, optimistic updates or reconnect here — that lives in the realtime layer.
 */

import {
  HttpClient,
  type AuthHeaders,
  type FetchLike,
  type HeaderRecord,
} from "./http.js";
import type {
  AddMemberInput,
  Attachment,
  Channel,
  ChannelId,
  ChannelMember,
  CreateChannelInput,
  CursorPage,
  DeleteScope,
  EditMessageInput,
  ExtensionActionInput,
  ExtensionActionResult,
  MarkReadInput,
  Mention,
  Message,
  MessageId,
  OnlineState,
  Pin,
  Reaction,
  ReactionInput,
  RecoverySnapshot,
  SendMessageInput,
  UnreadState,
  UpdateChannelInput,
} from "./types.js";

/** Construction options for {@link ChatomClient}. */
export interface ChatomClientOptions {
  /**
   * Full base URL including the route prefix, e.g.
   * `https://app.test/api/v1/chatom`. The default core prefix is `api/v1/chatom`.
   */
  baseUrl: string;
  /**
   * Auth headers — a static record or a (possibly async) factory. The client
   * stays scheme-agnostic: pass a Bearer token, a custom actor header
   * (`X-Chatom-Actor`), or both.
   */
  auth?: AuthHeaders;
  /** Extra static headers sent on every request. */
  headers?: HeaderRecord;
  /** Injected fetch (tests / SSR / Node < 18). Defaults to the global. */
  fetch?: FetchLike;
  /**
   * Default space selector, threaded as `?space=` into every space-aware
   * request. Per-call options can override it.
   */
  space?: string;
}

/** Shared cursor-pagination options for list reads. */
export interface PageOptions {
  cursor?: string;
  limit?: number;
  /** Override the client's default space for this call. */
  space?: string;
  signal?: AbortSignal;
}

/** Options for `channels.list`. */
export interface ListChannelsOptions extends PageOptions {
  type?: string;
  include_archived?: boolean;
}

/** Options carrying only a space override (+ abort). */
export interface SpaceOptions {
  space?: string;
  signal?: AbortSignal;
}

/** Options for `messages.delete`. */
export interface DeleteMessageOptions {
  revision: number;
  scope?: DeleteScope;
  space?: string;
  signal?: AbortSignal;
}

/** Options for `search`. */
export interface SearchOptions {
  q: string;
  limit?: number;
  space?: string;
  signal?: AbortSignal;
}

export class ChatomClient {
  private readonly http: HttpClient;
  private readonly defaultSpace: string | undefined;

  readonly channels: ChannelsApi;
  readonly messages: MessagesApi;
  readonly reactions: ReactionsApi;
  readonly nodes: ExtensionsApi;
  readonly pins: PinsApi;
  readonly mentions: MentionsApi;
  readonly attachments: AttachmentsApi;
  readonly reads: ReadsApi;
  readonly typing: TypingApi;
  readonly presence: PresenceApi;

  constructor(options: ChatomClientOptions) {
    this.http = new HttpClient({
      baseUrl: options.baseUrl,
      ...(options.auth !== undefined ? { auth: options.auth } : {}),
      ...(options.headers !== undefined ? { headers: options.headers } : {}),
      ...(options.fetch !== undefined ? { fetch: options.fetch } : {}),
    });
    this.defaultSpace = options.space;

    const ctx: ApiContext = {
      http: this.http,
      space: (override) => override ?? this.defaultSpace,
    };

    this.channels = new ChannelsApi(ctx);
    this.messages = new MessagesApi(ctx);
    this.reactions = new ReactionsApi(ctx);
    this.nodes = new ExtensionsApi(ctx);
    this.pins = new PinsApi(ctx);
    this.mentions = new MentionsApi(ctx);
    this.attachments = new AttachmentsApi(ctx);
    this.reads = new ReadsApi(ctx);
    this.typing = new TypingApi(ctx);
    this.presence = new PresenceApi(ctx);
  }

  /** Run a search (`GET channels/{id}/search`). Flat hits, not paginated. */
  search(channelId: ChannelId, options: SearchOptions): Promise<Message[]> {
    return this.channels.search(channelId, options);
  }
}

/** Internal wiring shared with each domain sub-api. */
interface ApiContext {
  http: HttpClient;
  /** Resolve the effective space (per-call override or client default). */
  space: (override?: string) => string | undefined;
}

abstract class BaseApi {
  protected readonly http: HttpClient;
  protected readonly resolveSpace: (override?: string) => string | undefined;

  constructor(ctx: ApiContext) {
    this.http = ctx.http;
    this.resolveSpace = ctx.space;
  }
}

// ---------------------------------------------------------------------------
// Channels (+ members)
// ---------------------------------------------------------------------------

class ChannelsApi extends BaseApi {
  /** Authoritative bounded replacement after reconnect or a position gap. */
  recover(channelId: ChannelId, options: PageOptions & { checkpoint?: string } = {}): Promise<RecoverySnapshot> {
    return this.http.request<RecoverySnapshot>("GET", `/channels/${enc(channelId)}/recovery`, {
      query: {
        limit: options.limit,
        checkpoint: options.checkpoint,
        space: this.resolveSpace(options.space),
      },
      ...sig(options.signal),
    });
  }

  /** `GET channels` — cursor-paginated channels the actor belongs to. */
  list(options: ListChannelsOptions = {}): Promise<CursorPage<Channel>> {
    return this.http.request<CursorPage<Channel>>("GET", "/channels", {
      query: {
        type: options.type,
        include_archived: options.include_archived,
        cursor: options.cursor,
        limit: options.limit,
        space: this.resolveSpace(options.space),
      },
      ...sig(options.signal),
    });
  }

  /** `GET channels/{id}`. */
  get(channelId: ChannelId, options: SpaceOptions = {}): Promise<Channel> {
    return resource<Channel>(this.http, "GET", `/channels/${enc(channelId)}`, {
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `POST channels`. The creator is the resolved actor, never the body. */
  create(
    input: CreateChannelInput,
    options: SpaceOptions = {},
  ): Promise<Channel> {
    return resource<Channel>(this.http, "POST", "/channels", {
      body: input,
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `PATCH channels/{id}`. */
  update(
    channelId: ChannelId,
    input: UpdateChannelInput,
    options: SpaceOptions = {},
  ): Promise<Channel> {
    return resource<Channel>(this.http, "PATCH", `/channels/${enc(channelId)}`, {
      body: input,
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `DELETE channels/{id}` — soft delete (`204`). */
  async delete(channelId: ChannelId, revision: number, options: SpaceOptions = {}): Promise<void> {
    await this.http.request<undefined>("DELETE", `/channels/${enc(channelId)}`, {
      body: { revision },
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `POST channels/{id}/archive`. */
  archive(channelId: ChannelId, revision: number, options: SpaceOptions = {}): Promise<Channel> {
    return resource<Channel>(
      this.http,
      "POST",
      `/channels/${enc(channelId)}/archive`,
      {
        body: { revision },
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `POST channels/{id}/unarchive`. */
  unarchive(channelId: ChannelId, revision: number, options: SpaceOptions = {}): Promise<Channel> {
    return resource<Channel>(
      this.http,
      "POST",
      `/channels/${enc(channelId)}/unarchive`,
      {
        body: { revision },
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `POST channels/{id}/members`. */
  addMember(
    channelId: ChannelId,
    input: AddMemberInput,
    options: SpaceOptions = {},
  ): Promise<ChannelMember> {
    return resource<ChannelMember>(
      this.http,
      "POST",
      `/channels/${enc(channelId)}/members`,
      {
        body: input,
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `DELETE channels/{id}/members/{member}` — `member` is the actor identifier (`204`). */
  async removeMember(
    channelId: ChannelId,
    memberId: string,
    options: SpaceOptions = {},
  ): Promise<void> {
    await this.http.request<undefined>(
      "DELETE",
      `/channels/${enc(channelId)}/members/${enc(memberId)}`,
      {
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `GET channels/{id}/search` — flat message hits (not paginated). */
  search(channelId: ChannelId, options: SearchOptions): Promise<Message[]> {
    return resource<Message[]>(
      this.http,
      "GET",
      `/channels/${enc(channelId)}/search`,
      {
        query: {
          q: options.q,
          limit: options.limit,
          space: this.resolveSpace(options.space),
        },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Messages
// ---------------------------------------------------------------------------

class MessagesApi extends BaseApi {
  /** `GET channels/{id}/messages` — cursor-paginated history, newest-first. */
  list(
    channelId: ChannelId,
    options: PageOptions = {},
  ): Promise<CursorPage<Message>> {
    return this.http.request<CursorPage<Message>>(
      "GET",
      `/channels/${enc(channelId)}/messages`,
      {
        query: {
          cursor: options.cursor,
          limit: options.limit,
          space: this.resolveSpace(options.space),
        },
        ...sig(options.signal),
      },
    );
  }

  /** `POST channels/{id}/messages`. */
  send(
    channelId: ChannelId,
    input: SendMessageInput,
    options: SpaceOptions = {},
  ): Promise<Message> {
    return resource<Message>(
      this.http,
      "POST",
      `/channels/${enc(channelId)}/messages`,
      {
        body: input,
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `GET messages/{id}` — one message with the acting viewer's `viewer_state`. */
  get(messageId: MessageId, options: SpaceOptions = {}): Promise<Message> {
    return resource<Message>(this.http, "GET", `/messages/${enc(messageId)}`, {
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `PATCH messages/{id}`. */
  edit(
    messageId: MessageId,
    input: EditMessageInput,
    options: SpaceOptions = {},
  ): Promise<Message> {
    return resource<Message>(this.http, "PATCH", `/messages/${enc(messageId)}`, {
      body: input,
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `DELETE messages/{id}` — soft delete (`204`). `scope` defaults to `self`. */
  async delete(
    messageId: MessageId,
    options: DeleteMessageOptions,
  ): Promise<void> {
    await this.http.request<undefined>("DELETE", `/messages/${enc(messageId)}`, {
      body: { revision: options.revision, scope: options.scope },
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }
}

// ---------------------------------------------------------------------------
// Reactions
// ---------------------------------------------------------------------------

class ReactionsApi extends BaseApi {
  /** `POST messages/{id}/reactions` — idempotent (`201`). */
  add(
    messageId: MessageId,
    input: ReactionInput,
    options: SpaceOptions = {},
  ): Promise<Reaction> {
    return resource<Reaction>(
      this.http,
      "POST",
      `/messages/${enc(messageId)}/reactions`,
      {
        body: input,
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `DELETE messages/{id}/reactions` — idempotent (`204`). */
  async remove(
    messageId: MessageId,
    input: ReactionInput,
    options: SpaceOptions = {},
  ): Promise<void> {
    await this.http.request<undefined>(
      "DELETE",
      `/messages/${enc(messageId)}/reactions`,
      {
        body: input,
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Extensions (interactive action round-trip)
// ---------------------------------------------------------------------------

class ExtensionsApi extends BaseApi {
  /**
   * `POST messages/{message}/nodes/{instance}/actions` — dispatch a
   * user-initiated action to a stateful extension instance. The server authorizes
   * + mutates its child row idempotently (keyed by `idempotency_key`) and returns
   * `{ data }`: the ACTOR's projected instance state (source of truth for the
   * optimistic reconcile). The wire body is snake_case (`action_id`,
   * `idempotency_key`); the typed input is camelCase.
   */
  action(
    messageId: MessageId,
    instanceId: string,
    input: ExtensionActionInput,
    options: SpaceOptions = {},
  ): Promise<ExtensionActionResult> {
    return this.http.request<ExtensionActionResult>(
      "POST",
      `/messages/${enc(messageId)}/nodes/${enc(instanceId)}/actions`,
      {
        body: {
          action_id: input.actionId,
          value: input.value,
          idempotency_key: input.idempotencyKey,
        },
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Pins
// ---------------------------------------------------------------------------

class PinsApi extends BaseApi {
  /** `POST messages/{id}/pin` — idempotent (`201`). */
  pin(messageId: MessageId, options: SpaceOptions = {}): Promise<Pin> {
    return resource<Pin>(this.http, "POST", `/messages/${enc(messageId)}/pin`, {
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `DELETE messages/{id}/pin` — idempotent (`204`). */
  async unpin(messageId: MessageId, options: SpaceOptions = {}): Promise<void> {
    await this.http.request<undefined>("DELETE", `/messages/${enc(messageId)}/pin`, {
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `GET channels/{id}/pins` — cursor-paginated, message eager-loaded. */
  list(
    channelId: ChannelId,
    options: PageOptions = {},
  ): Promise<CursorPage<Pin>> {
    return this.http.request<CursorPage<Pin>>(
      "GET",
      `/channels/${enc(channelId)}/pins`,
      {
        query: {
          cursor: options.cursor,
          limit: options.limit,
          space: this.resolveSpace(options.space),
        },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Mentions
// ---------------------------------------------------------------------------

class MentionsApi extends BaseApi {
  /** `GET mentions` — the actor's mentions inbox, newest-first, cursor-paged. */
  inbox(options: PageOptions = {}): Promise<CursorPage<Mention>> {
    return this.http.request<CursorPage<Mention>>("GET", "/mentions", {
      query: {
        cursor: options.cursor,
        limit: options.limit,
        space: this.resolveSpace(options.space),
      },
      ...sig(options.signal),
    });
  }
}

// ---------------------------------------------------------------------------
// Attachments
// ---------------------------------------------------------------------------

/** Options for `attachments.upload`. */
export interface UploadAttachmentOptions {
  space?: string;
  signal?: AbortSignal;
  /** Optional explicit filename for the multipart part. */
  filename?: string;
}

class AttachmentsApi extends BaseApi {
  /**
   * `POST channels/{id}/attachments` — multipart upload (`201`). Pass a `Blob`
   * (browser/Node 18+ `File`) and reference the returned shape in `attachments[]`
   * when sending a message.
   */
  upload(
    channelId: ChannelId,
    file: Blob,
    options: UploadAttachmentOptions = {},
  ): Promise<Attachment> {
    const form = new FormData();
    if (options.filename !== undefined) {
      form.append("file", file, options.filename);
    } else {
      form.append("file", file);
    }

    return resource<Attachment>(
      this.http,
      "POST",
      `/channels/${enc(channelId)}/attachments`,
      {
        form,
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Reads (read receipts)
// ---------------------------------------------------------------------------

class ReadsApi extends BaseApi {
  /** `POST channels/{id}/read` — advance the watermark; returns unread state. */
  mark(
    channelId: ChannelId,
    input: MarkReadInput = {},
    options: SpaceOptions = {},
  ): Promise<UnreadState> {
    return this.http.request<UnreadState>(
      "POST",
      `/channels/${enc(channelId)}/read`,
      {
        body: input,
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `GET channels/{id}/unread` — the actor's unread count for the channel. */
  unread(
    channelId: ChannelId,
    options: SpaceOptions = {},
  ): Promise<UnreadState> {
    return this.http.request<UnreadState>(
      "GET",
      `/channels/${enc(channelId)}/unread`,
      {
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Typing (ephemeral)
// ---------------------------------------------------------------------------

class TypingApi extends BaseApi {
  /** `POST channels/{id}/typing/start` (`204`). */
  async start(channelId: ChannelId, options: SpaceOptions = {}): Promise<void> {
    await this.http.request<undefined>(
      "POST",
      `/channels/${enc(channelId)}/typing/start`,
      {
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }

  /** `POST channels/{id}/typing/stop` (`204`). */
  async stop(channelId: ChannelId, options: SpaceOptions = {}): Promise<void> {
    await this.http.request<undefined>(
      "POST",
      `/channels/${enc(channelId)}/typing/stop`,
      {
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Presence (ephemeral)
// ---------------------------------------------------------------------------

class PresenceApi extends BaseApi {
  /** `POST presence/heartbeat` — refresh the actor's online TTL (`204`). */
  async heartbeat(options: SpaceOptions = {}): Promise<void> {
    await this.http.request<undefined>("POST", "/presence/heartbeat", {
      query: { space: this.resolveSpace(options.space) },
      ...sig(options.signal),
    });
  }

  /** `GET channels/{id}/online` — ids of members currently online. */
  online(
    channelId: ChannelId,
    options: SpaceOptions = {},
  ): Promise<OnlineState> {
    return this.http.request<OnlineState>(
      "GET",
      `/channels/${enc(channelId)}/online`,
      {
        query: { space: this.resolveSpace(options.space) },
        ...sig(options.signal),
      },
    );
  }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Decode Laravel resource responses while retaining hosts with unwrapped resources. */
async function resource<T>(http: HttpClient, ...args: Parameters<HttpClient["request"]>): Promise<T> {
  const result: unknown = await http.request(...args);
  return result !== null && typeof result === "object" && "data" in result ? result.data as T : result as T;
}

/** Percent-encode a path segment (ids are opaque strings). */
function enc(segment: string): string {
  return encodeURIComponent(segment);
}

/** Spread an abort signal into request options only when present. */
function sig(signal: AbortSignal | undefined): { signal?: AbortSignal } {
  return signal !== undefined ? { signal } : {};
}
