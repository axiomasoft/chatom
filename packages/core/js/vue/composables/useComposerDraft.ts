import {
  computed, onScopeDispose, ref, shallowRef, toRaw, toValue, watch,
  type ComputedRef, type DeepReadonly, type MaybeRefOrGetter, type Ref,
} from "vue";
import type { ChannelId, MessageAttachmentInput, SendMessageInput } from "@axiomasoft/chatom";
import type { ComposerStagingScope } from "./composerStaging.js";

export interface ComposerDraft {
  readonly text: string;
  readonly revision: string;
}

export interface ComposerDraftSnapshot extends ComposerDraft {
  readonly channelId: ChannelId;
}

export type ComposerDraftChange =
  | { kind: "saved"; draft: ComposerDraft }
  | { kind: "conflict"; current: ComposerDraft | null };

export interface ComposerDraftAdapter {
  /** Abort on logout, a change of authorization context, or revocation. */
  readonly signal: AbortSignal;
  load(channelId: ChannelId): Promise<ComposerDraft | null>;
  save(channelId: ChannelId, text: string, expectedRevision: string | null): Promise<ComposerDraftChange>;
  clear(channelId: ChannelId, expectedRevision: string): Promise<
    { kind: "cleared" } | { kind: "conflict"; current: ComposerDraft | null }
  >;
}

export type ComposerDraftState =
  | { kind: "idle" | "loading" | "saving"; channelId: ChannelId }
  | { kind: "conflict"; channelId: ChannelId; current: ComposerDraft | null }
  | { kind: "error"; channelId: ChannelId; error: unknown };

export type ComposerDraftFlush =
  | { kind: "saved"; snapshot: ComposerDraftSnapshot | null }
  | { kind: "conflict" }
  | { kind: "unavailable" | "aborted" };

export interface ComposerSendAttempt {
  readonly channelId: ChannelId;
  readonly input: DeepReadonly<SendMessageInput & { client_message_id: string }>;
  readonly snapshot: ComposerDraftSnapshot | null;
  readonly signal: AbortSignal;
}

export type ComposerBeforeSend = (attempt: ComposerSendAttempt) => Promise<void>;

export interface UseComposerDraft {
  text: Ref<string>;
  state: ComputedRef<ComposerDraftState>;
  flush(): Promise<ComposerDraftFlush>;
  resolveConflict(choice: "use-current" | "keep-local"): Promise<void>;
}

interface DraftQueue {
  tail: Promise<unknown>;
  editors: Set<DraftEditor>;
  collect(): void;
}

const queues = new WeakMap<ComposerDraftAdapter, Map<ChannelId, DraftQueue>>();

function queueFor(adapter: ComposerDraftAdapter, channelId: ChannelId): DraftQueue {
  let channels = queues.get(adapter);
  if (!channels) {
    channels = new Map();
    queues.set(adapter, channels);
  }
  let queue = channels.get(channelId);
  if (!queue) {
    const entries = channels;
    const entry: DraftQueue = {
      tail: Promise.resolve(),
      editors: new Set(),
      collect() {
        const tail = entry.tail;
        void tail.then(() => {
          if (entry.tail === tail && entry.editors.size === 0 && entries.get(channelId) === entry) {
            entries.delete(channelId);
            if (entries.size === 0 && queues.get(adapter) === entries) queues.delete(adapter);
          }
        });
      },
    };
    queue = entry;
    channels.set(channelId, entry);
  }
  return queue;
}

function enqueue<T>(queue: DraftQueue, operation: () => Promise<T> | T): Promise<T> {
  const running = queue.tail.then(operation);
  queue.tail = running.catch(() => undefined);
  queue.collect();
  return running;
}

type DraftEditor = ReturnType<typeof createEditor>;
const editorKey = Symbol("chatom.composer.draft");

function createEditor(channelId: ChannelId, adapter?: ComposerDraftAdapter, staging?: ComposerStagingScope) {
  const value = ref("");
  const version = ref(0);
  const sentVersion = ref<number>();
  const preparing = shallowRef<symbol>();
  const consumedFiles = new WeakSet<MessageAttachmentInput>();
  const state = shallowRef<ComposerDraftState>({ kind: "idle", channelId });
  const queue = adapter && queueFor(adapter, channelId);
  let base: ComposerDraft | null = null;
  let loaded = false;
  const signal = staging?.signal ?? adapter?.signal;
  const revoked = () => signal?.aborted ?? false;
  let mounts = 0;
  let persistedVersion = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;

  function fail(error: unknown): ComposerDraftFlush {
    if (revoked()) return { kind: "aborted" };
    state.value = { kind: "error", channelId, error };
    return { kind: "unavailable" };
  }

  function cancelTimer(): void {
    clearTimeout(timer);
    timer = undefined;
  }

  function replace(text: string): void {
    value.value = text;
    version.value += 1;
    persistedVersion = version.value;
    state.value = { kind: "idle", channelId };
  }

  const revoke = () => {
    cancelTimer();
    base = null;
    replace("");
    queue?.editors.delete(editor);
    queue?.collect();
    staging?.release(editorKey, editor);
  };

  function collect(): void {
    if (!staging || mounts !== 0 || preparing.value || (!revoked() && (adapter
      ? version.value !== persistedVersion || state.value.kind !== "idle" && state.value.kind !== "error"
      : value.value !== ""))) return;
    signal?.removeEventListener("abort", revoke);
    queue?.editors.delete(editor);
    queue?.collect();
    staging.release(editorKey, editor);
  }

  function start(): void {
    if (!adapter || !queue || revoked()) return;
    state.value = { kind: "loading", channelId };
    void enqueue(queue, async () => {
      if (revoked()) return;
      try {
        const draft = await adapter.load(channelId);
        if (revoked()) return;
        base = draft;
        loaded = true;
        if (version.value === persistedVersion) replace(draft?.text ?? "");
        else state.value = { kind: "idle", channelId };
      } catch (error) {
        fail(error);
      }
    }).then(collect);
  }

  function persist(text: string, capturedVersion: number, keepLocal = false): Promise<ComposerDraftFlush> {
    cancelTimer();
    if (!adapter || !queue) return Promise.resolve({ kind: "saved", snapshot: null });

    return enqueue(queue, async (): Promise<ComposerDraftFlush> => {
      if (revoked()) return { kind: "aborted" };
      try {
        const conflict = state.value.kind === "conflict" ? state.value : undefined;
        if (conflict && !keepLocal) return { kind: "conflict" };
        if (capturedVersion < persistedVersion) return { kind: "aborted" };
        if (!loaded) {
          base = await adapter.load(channelId);
          if (revoked()) return { kind: "aborted" };
          loaded = true;
        }
        if (capturedVersion !== persistedVersion || conflict) {
          state.value = { kind: "saving", channelId };
          const expected = conflict ? conflict.current : base;
          const result = await adapter.save(channelId, text, expected?.revision ?? null);
          if (revoked()) return { kind: "aborted" };
          if (result.kind === "conflict") {
            state.value = { kind: "conflict", channelId, current: result.current };
            return { kind: "conflict" };
          }
          base = result.draft;
          persistedVersion = capturedVersion;
        }
        state.value = { kind: "idle", channelId };
        return {
          kind: "saved",
          snapshot: base?.text === text ? Object.freeze({ ...base, channelId }) : null,
        };
      } catch (error) {
        return fail(error);
      }
    }).then((result) => {
      collect();
      return result;
    });
  }

  const text = computed({
    get: () => value.value,
    set(next: string) {
      if (revoked() || next === value.value) return;
      value.value = next;
      version.value += 1;
      if (!adapter) return;
      cancelTimer();
      timer = setTimeout(() => { void persist(value.value, version.value); }, 300);
    },
  });

  async function resolveConflict(choice: "use-current" | "keep-local"): Promise<void> {
    if (!queue || revoked() || state.value.kind !== "conflict") return;
    if (choice === "keep-local") {
      await persist(value.value, version.value, true);
      return;
    }
    cancelTimer();
    const capturedVersion = version.value;
    await enqueue(queue, () => {
      if (revoked() || state.value.kind !== "conflict" || version.value !== capturedVersion) return;
      base = state.value.current;
      replace(base?.text ?? "");
    });
  }

  function cleared(revision: string): void {
    if (base?.revision !== revision) return;
    base = null;
    if (version.value === persistedVersion && state.value.kind !== "conflict") replace("");
  }

  function clearConflict(revision: string, current: ComposerDraft | null): void {
    if (base?.revision === revision) state.value = { kind: "conflict", channelId, current };
  }

  function clearFailed(revision: string, error: unknown): void {
    if (base?.revision === revision) fail(error);
  }

  function dispose(): void {
    mounts -= 1;
    if (mounts !== 0) return;
    cancelTimer();
    if (adapter && version.value !== persistedVersion) {
      void persist(value.value, version.value);
    } else collect();
    if (!staging) {
      signal?.removeEventListener("abort", revoke);
      queue?.editors.delete(editor);
      queue?.collect();
    }
  }

  function mount(): void {
    mounts += 1;
    if (revoked()) return;
    signal?.addEventListener("abort", revoke, { once: true });
    queue?.editors.add(editor);
    if (mounts === 1 && !loaded && state.value.kind !== "loading") start();
  }

  function remainingFiles(files: readonly MessageAttachmentInput[]): MessageAttachmentInput[] {
    return files.filter((file) => !consumedFiles.has(toRaw(file)));
  }

  function claim(capturedVersion: number, includesDraft: boolean, attachments: MessageAttachmentInput[], signal: AbortSignal) {
    if (revoked() || signal.aborted || preparing.value) return;
    const token = Symbol();
    const owns = () => preparing.value === token && !signal.aborted && !revoked();
    const release = () => {
      signal.removeEventListener("abort", release);
      if (preparing.value !== token) return;
      preparing.value = undefined;
      collect();
    };
    preparing.value = token;
    signal.addEventListener("abort", release, { once: true });
    return {
      owns,
      release,
      consume() {
        if (includesDraft) sentVersion.value = capturedVersion;
        for (const file of attachments) consumedFiles.add(toRaw(file));
      },
    };
  }

  const editor = {
    channelId, adapter, staging, text, version, sentVersion, preparing, remainingFiles, claim,
    state, mount, persist, replace, cleared, clearConflict, clearFailed, resolveConflict, dispose, collect,
  };
  return editor;
}

/** Internal editor handle. The public composable exposes only the draft API. */
export function createComposerDraft(
  channelId: MaybeRefOrGetter<ChannelId>,
  adapter: MaybeRefOrGetter<ComposerDraftAdapter | undefined>,
  staging?: MaybeRefOrGetter<ComposerStagingScope | undefined>,
) {
  const makeEditor = () => {
    const id = toValue(channelId);
    const storage = toRaw(toValue(adapter));
    const scope = toValue(staging);
    const create = () => createEditor(id, storage, scope);
    return scope?.resource(editorKey, create) ?? create();
  };
  const current = shallowRef(makeEditor());
  watch(
    () => [toValue(channelId), toRaw(toValue(adapter)), toValue(staging)] as const,
    ([id, storage, scope]) => {
      if (current.value.channelId === id && current.value.adapter === storage && current.value.staging === scope) return;
      current.value = makeEditor();
    },
    { flush: "sync" },
  );
  watch(current, (editor, _, onCleanup) => {
    editor.mount();
    onCleanup(editor.dispose);
  }, { immediate: true, flush: "sync" });

  let disposed = false;
  onScopeDispose(() => { disposed = true; });

  function capture() {
    const editor = current.value;
    const version = editor.version.value;
    const text = editor.text.value;
    const authorized = () => !(editor.staging?.signal ?? editor.adapter?.signal)?.aborted;
    const isCurrent = () => !disposed && current.value === editor && authorized();
    return {
      text,
      flush: () => editor.persist(text, version),
      claim(files: readonly MessageAttachmentInput[], signal: AbortSignal) {
        const includesDraft = editor.sentVersion.value !== version;
        const body = includesDraft ? text.trim() : "";
        const attachments = editor.remainingFiles(files);
        if (!isCurrent() || (!body && !attachments.length)) return;
        const reservation = editor.claim(version, includesDraft, attachments, signal);
        return reservation && { ...reservation, includesDraft, body, attachments };
      },
      clearLocal() {
        if (authorized() && editor.version.value === version) {
          editor.replace("");
          editor.collect();
        }
      },
      isCurrent,
    };
  }

  return {
    text: computed({
      get: () => current.value.text.value,
      set: (text: string) => { current.value.text.value = text; },
    }),
    state: computed(() => current.value.state.value),
    version: computed(() => current.value.version.value),
    textWasSent: computed(() => current.value.sentVersion.value === current.value.version.value),
    preparing: computed(() => current.value.preparing.value !== undefined),
    remainingFiles: (files: readonly MessageAttachmentInput[]) => current.value.remainingFiles(files),
    capture,
    flush: () => capture().flush(),
    resolveConflict: (choice: "use-current" | "keep-local") => current.value.resolveConflict(choice),
  };
}

export function useComposerDraft(
  channelId: MaybeRefOrGetter<ChannelId>,
  adapter: MaybeRefOrGetter<ComposerDraftAdapter | undefined>,
): UseComposerDraft {
  const { text, state, flush, resolveConflict } = createComposerDraft(channelId, adapter);
  return { text, state, flush, resolveConflict };
}

/** Serialize receipt cleanup with loading, autosave and explicit CAS writes. */
export function clearComposerDraft(
  adapter: ComposerDraftAdapter,
  snapshot: ComposerDraftSnapshot,
  authorized: () => boolean,
): Promise<void> {
  const queue = queueFor(adapter, snapshot.channelId);
  const revoked = () => adapter.signal.aborted || !authorized();
  return enqueue(queue, async () => {
    if (revoked()) return;
    try {
      const result = await adapter.clear(snapshot.channelId, snapshot.revision);
      if (revoked()) return;
      for (const editor of queue.editors) {
        if (result.kind === "cleared") editor.cleared(snapshot.revision);
        else editor.clearConflict(snapshot.revision, result.current);
      }
    } catch (error) {
      if (revoked()) return;
      for (const editor of queue.editors) editor.clearFailed(snapshot.revision, error);
    }
  });
}
