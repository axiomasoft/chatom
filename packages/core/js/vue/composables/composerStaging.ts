import { computed, provide, shallowRef, toRaw, watch, type ComputedRef, type InjectionKey } from "vue";
import type { ChannelId, ChatomChat } from "@axiomasoft/chatom";
import type { ComposerDraftAdapter } from "./useComposerDraft.js";

export interface ComposerStagingScope {
  readonly signal: AbortSignal;
  readonly space: string | undefined;
  resource<T>(key: symbol, create: () => T): T;
  release(key: symbol, resource: unknown): void;
}

interface ChannelStaging extends ComposerStagingScope {
  mount(): void;
  unmount(): void;
}

interface Session {
  readonly signal: AbortSignal;
  readonly channels: Map<ChannelId, ChannelStaging>;
}

interface Sessions {
  readonly adapters: WeakMap<ComposerDraftAdapter, Session>;
  hook?: Session;
}

const sessions = new WeakMap<ChatomChat, Sessions>();
const stagingKey: InjectionKey<ComputedRef<ComposerStagingScope | undefined>> = Symbol.for("chatom.composer.staging.v1");

function createSession(signal: AbortSignal): Session {
  const channels = new Map<ChannelId, ChannelStaging>();
  signal.addEventListener("abort", () => { channels.clear(); }, { once: true });
  return { signal, channels };
}

function sessionFor(chat: ChatomChat, actor: AbortSignal, adapter: ComposerDraftAdapter | undefined): Session {
  let registry = sessions.get(chat);
  if (!registry) {
    registry = { adapters: new WeakMap() };
    sessions.set(chat, registry);
  }
  if (!adapter) {
    if (registry.hook?.signal !== actor) registry.hook = createSession(actor);
    return registry.hook;
  }
  let session = registry.adapters.get(adapter);
  if (!session) {
    session = createSession(AbortSignal.any([actor, adapter.signal]));
    registry.adapters.set(adapter, session);
  }
  return session;
}

function stagingFor(
  chat: ChatomChat, channelId: ChannelId, adapter: ComposerDraftAdapter | undefined, actor: AbortSignal,
): ChannelStaging {
  const { signal, channels } = sessionFor(chat, actor, adapter);
  const existing = channels.get(channelId);
  if (existing) return existing;

  const resources = new Map<symbol, unknown>();
  let mounts = 0;
  function collect(): void {
    if (mounts === 0 && resources.size === 0 && channels.get(channelId) === scope) channels.delete(channelId);
  }
  const scope: ChannelStaging = {
    signal,
    space: chat.effectiveSpace,
    resource<T>(key: symbol, create: () => T): T {
      if (signal.aborted) return create();
      if (!resources.has(key)) resources.set(key, create());
      return resources.get(key) as T;
    },
    release(key, resource) {
      if (resources.get(key) !== resource) return;
      resources.delete(key);
      collect();
    },
    mount() { mounts += 1; },
    unmount() {
      mounts -= 1;
      collect();
    },
  };
  if (!signal.aborted) channels.set(channelId, scope);
  return scope;
}

export function provideComposerStaging(
  chat: ChatomChat,
  channelId: () => ChannelId,
  adapter: () => ComposerDraftAdapter | undefined,
  managed: () => boolean,
): ComputedRef<ComposerStagingScope | undefined> {
  const actor = shallowRef(chat.currentActorSignal);
  watch(() => managed() && !adapter() ? actor.value : undefined, (signal, _, onCleanup) => {
    if (!signal) return;
    if (signal.aborted) {
      actor.value = chat.currentActorSignal;
      return;
    }
    let mounted = true;
    const advance = () => {
      // Let the old scope revoke its resources before binding the new actor.
      queueMicrotask(() => {
        if (mounted) actor.value = chat.currentActorSignal;
      });
    };
    signal.addEventListener("abort", advance, { once: true });
    onCleanup(() => {
      mounted = false;
      signal.removeEventListener("abort", advance);
    });
  }, { immediate: true, flush: "sync" });
  const scope = computed(() => {
    if (!managed()) return undefined;
    const storage = toRaw(adapter());
    return stagingFor(chat, channelId(), storage, storage ? chat.currentActorSignal : actor.value);
  });
  watch(scope, (entry, _, onCleanup) => {
    if (!entry) return;
    entry.mount();
    onCleanup(() => { entry.unmount(); });
  }, { immediate: true, flush: "sync" });
  provide(stagingKey, scope);
  return scope;
}
