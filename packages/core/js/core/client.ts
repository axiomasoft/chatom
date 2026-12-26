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
  type HttpClientOptions,
  type HttpMethod,
  type QueryParams,
} from "./http.js";
import type {
  AddMemberInput,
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
export interface ChatomClientOptions extends HttpClientOptions {
  /**
   * Default space selector, threaded into every space-aware request according
   * to `spaceTransport`. Per-call options can override it.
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
  cursor?: string;
  limit?: number;
  space?: string;
  signal?: AbortSignal;
}

interface CallOptions {
  body?: unknown;
  query?: QueryParams;
  space?: string | undefined;
  signal?: AbortSignal | undefined;
}

export class ChatomClient {
  /** The transport of this client, for module clients such as `createAttachmentsClient`. */
  readonly context: ClientContext;
  readonly channels: {
    recover(channelId: ChannelId, options?: PageOptions & { checkpoint?: string }): Promise<RecoverySnapshot>;
    list(options?: ListChannelsOptions): Promise<CursorPage<Channel>>;
    get(channelId: ChannelId, options?: SpaceOptions): Promise<Channel>;
    create(input: CreateChannelInput, options?: SpaceOptions): Promise<Channel>;
    update(channelId: ChannelId, input: UpdateChannelInput, options?: SpaceOptions): Promise<Channel>;
    delete(channelId: ChannelId, revision: number, options?: SpaceOptions): Promise<void>;
    archive(channelId: ChannelId, revision: number, options?: SpaceOptions): Promise<Channel>;
    unarchive(channelId: ChannelId, revision: number, options?: SpaceOptions): Promise<Channel>;
    addMember(channelId: ChannelId, input: AddMemberInput, options?: SpaceOptions): Promise<ChannelMember>;
    removeMember(channelId: ChannelId, memberId: string, options?: SpaceOptions): Promise<void>;
    search(channelId: ChannelId, options: SearchOptions): Promise<Message[]>;
    searchPage(channelId: ChannelId, options: SearchOptions): Promise<CursorPage<Message>>;
  };
  readonly messages: {
    list(channelId: ChannelId, options?: PageOptions): Promise<CursorPage<Message>>;
    send(channelId: ChannelId, input: SendMessageInput, options?: SpaceOptions): Promise<Message>;
    get(messageId: MessageId, options?: SpaceOptions): Promise<Message>;
    edit(messageId: MessageId, input: EditMessageInput, options?: SpaceOptions): Promise<Message>;
    delete(messageId: MessageId, options: DeleteMessageOptions): Promise<void>;
  };
  readonly reactions: {
    add(messageId: MessageId, input: ReactionInput, options?: SpaceOptions): Promise<Reaction>;
    remove(messageId: MessageId, input: ReactionInput, options?: SpaceOptions): Promise<void>;
  };
  readonly nodes: {
    action(messageId: MessageId, instanceId: string, input: ExtensionActionInput, options?: SpaceOptions): Promise<ExtensionActionResult>;
    replay(messageId: MessageId, instanceId: string, input: ExtensionActionInput, options?: SpaceOptions): Promise<ExtensionActionResult>;
  };
  readonly pins: {
    pin(messageId: MessageId, options?: SpaceOptions): Promise<Pin>;
    unpin(messageId: MessageId, options?: SpaceOptions): Promise<void>;
    list(channelId: ChannelId, options?: PageOptions): Promise<CursorPage<Pin>>;
  };
  readonly mentions: {
    inbox(options?: PageOptions): Promise<CursorPage<Mention>>;
  };
  readonly reads: {
    mark(channelId: ChannelId, input?: MarkReadInput, options?: SpaceOptions): Promise<UnreadState>;
    unread(channelId: ChannelId, options?: SpaceOptions): Promise<UnreadState>;
  };
  readonly typing: {
    start(channelId: ChannelId, options?: SpaceOptions): Promise<void>;
    stop(channelId: ChannelId, options?: SpaceOptions): Promise<void>;
  };
  readonly presence: {
    heartbeat(options?: SpaceOptions): Promise<void>;
    online(channelId: ChannelId, options?: SpaceOptions): Promise<OnlineState>;
  };

  constructor(options: ChatomClientOptions) {
    const http = new HttpClient(options);
    const resolveSpace = (override?: string) => override ?? options.space;
    this.context = { http, space: resolveSpace };

    const req = <T>(method: HttpMethod, path: string, opts?: CallOptions): Promise<T> =>
      http.request<T>(method, path, {
        ...(opts?.body !== undefined ? { body: opts.body } : {}),
        query: { ...opts?.query, space: resolveSpace(opts?.space) },
        ...(opts?.signal !== undefined ? { signal: opts.signal } : {}),
      });
    const res = async <T>(method: HttpMethod, path: string, opts?: CallOptions): Promise<T> => {
      const result: unknown = await req(method, path, opts);
      return result !== null && typeof result === "object" && "data" in result ? (result.data as T) : (result as T);
    };
    const voidReq = async (method: HttpMethod, path: string, opts?: CallOptions): Promise<void> => {
      await req<undefined>(method, path, opts);
    };
    const ch = (id: ChannelId, tail = "") => `/channels/${enc(id)}${tail}`;
    const msg = (id: MessageId, tail = "") => `/messages/${enc(id)}${tail}`;
    const sendAction = (
      messageId: MessageId,
      instanceId: string,
      input: ExtensionActionInput,
      opts: SpaceOptions | undefined,
      replay: boolean,
    ) =>
      req<ExtensionActionResult>(
        "POST",
        msg(messageId, `/nodes/${enc(instanceId)}/actions${replay ? "/replay" : ""}`),
        { ...opts, body: { action_id: input.actionId, value: input.value, idempotency_key: input.idempotencyKey } },
      );

    this.channels = {
      recover: (id, o = {}) => req("GET", ch(id, "/recovery"), { ...o, query: { limit: o.limit, checkpoint: o.checkpoint } }),
      list: (o = {}) => req("GET", "/channels", { ...o, query: { type: o.type, include_archived: o.include_archived, cursor: o.cursor, limit: o.limit } }),
      get: (id, o) => res("GET", ch(id), o),
      create: (body, o) => res("POST", "/channels", { ...o, body }),
      update: (id, body, o) => res("PATCH", ch(id), { ...o, body }),
      delete: (id, revision, o) => voidReq("DELETE", ch(id), { ...o, body: { revision } }),
      archive: (id, revision, o) => res("POST", ch(id, "/archive"), { ...o, body: { revision } }),
      unarchive: (id, revision, o) => res("POST", ch(id, "/unarchive"), { ...o, body: { revision } }),
      addMember: (id, body, o) => res("POST", ch(id, "/members"), { ...o, body }),
      removeMember: (id, memberId, o) => voidReq("DELETE", ch(id, `/members/${enc(memberId)}`), o),
      search: (id, o) => res("GET", ch(id, "/search"), { ...o, query: { q: o.q, cursor: o.cursor, limit: o.limit } }),
      searchPage: (id, o) => req("GET", ch(id, "/search"), { ...o, query: { q: o.q, cursor: o.cursor, limit: o.limit } }),
    };
    this.messages = {
      list: (id, o = {}) => req("GET", ch(id, "/messages"), { ...o, query: { cursor: o.cursor, limit: o.limit } }),
      send: (id, body, o) => res("POST", ch(id, "/messages"), { ...o, body }),
      get: (id, o) => res("GET", msg(id), o),
      edit: (id, body, o) => res("PATCH", msg(id), { ...o, body }),
      delete: (id, o) => voidReq("DELETE", msg(id), { ...o, body: { revision: o.revision, scope: o.scope } }),
    };
    this.reactions = {
      add: (id, body, o) => res("POST", msg(id, "/reactions"), { ...o, body }),
      remove: (id, body, o) => voidReq("DELETE", msg(id, "/reactions"), { ...o, body }),
    };
    this.nodes = {
      action: (id, instanceId, input, o) => sendAction(id, instanceId, input, o, false),
      replay: (id, instanceId, input, o) => sendAction(id, instanceId, input, o, true),
    };
    this.pins = {
      pin: (id, o) => res("POST", msg(id, "/pin"), o),
      unpin: (id, o) => voidReq("DELETE", msg(id, "/pin"), o),
      list: (id, o = {}) => req("GET", ch(id, "/pins"), { ...o, query: { cursor: o.cursor, limit: o.limit } }),
    };
    this.mentions = {
      inbox: (o = {}) => req("GET", "/mentions", { ...o, query: { cursor: o.cursor, limit: o.limit } }),
    };
    this.reads = {
      mark: (id, body = {}, o) => req("POST", ch(id, "/read"), { ...o, body }),
      unread: (id, o) => req("GET", ch(id, "/unread"), o),
    };
    this.typing = {
      start: (id, o) => voidReq("POST", ch(id, "/typing/start"), o),
      stop: (id, o) => voidReq("POST", ch(id, "/typing/stop"), o),
    };
    this.presence = {
      heartbeat: (o) => voidReq("POST", "/presence/heartbeat", o),
      online: (id, o) => req("GET", ch(id, "/online"), o),
    };
  }

  /** Run a search (`GET channels/{id}/search`). Flat hits, not paginated. */
  search(channelId: ChannelId, options: SearchOptions): Promise<Message[]> {
    return this.channels.search(channelId, options);
  }
}

/** Transport wiring shared with each domain sub-api and with module clients built over a {@link ChatomClient}. */
export interface ClientContext {
  http: HttpClient;
  /** Resolve the effective space (per-call override or client default). */
  space: (override?: string) => string | undefined;
}

/** Percent-encode a path segment (ids are opaque strings). */
function enc(segment: string): string {
  return encodeURIComponent(segment);
}
