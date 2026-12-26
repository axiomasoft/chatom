<script setup lang="ts">
/**
 * `WidgetRoot` — the Vue component that the custom element wraps via
 * `defineCustomElement`. It is the bridge
 * between the imperative element config and the existing `@axiomasoft/chatom/vue` widget:
 *
 *   resolved {@link WidgetConfig}  →  ChatomClient + ChatomChat  →  <ChatomWidget>
 *
 * It builds the headless facade itself (the element has no other way to provide
 * one) and tears it down / rebuilds it whenever the *connection-defining* config
 * changes (base URL, auth, space, injected fetch/transport/echo). Cosmetic config
 * (variant, theme, title …) is threaded straight through as props with no rebuild.
 *
 * The root element carries `class="chatom"`, which is the selector the bundled
 * token theme (`tokens.css` → `:root, .chatom`) keys off — so inside the shadow
 * root, where `:root` is the host and does not match, `.chatom` still resolves
 * every token. The `data-chatom-theme` attribute drives the dark override.
 */
import {
  computed,
  onBeforeUnmount,
  reactive,
  ref,
  shallowRef,
  toRaw,
  useHost,
  watch,
  type Component,
} from "vue";
import {
  ChatomChat,
  ChatomClient,
  LaravelEchoTransport,
  RendererRegistry,
  type ChatomTransport,
  type EchoLike,
} from "@axiomasoft/chatom";
import { ChatomWidget, provideExtensions } from "@axiomasoft/chatom/vue";
import { resolveAuth, type WidgetConfig } from "./config.js";

const emit = defineEmits<{
  (event: "open-channel", channelId: string): void;
  (event: "toggle", open: boolean): void;
}>();

/**
 * Read the reactive config off the host custom element. `useHost()` returns the
 * `<chatom-widget>` instance, on which `connectedCallback`/`configure()` keep a
 * reactive {@link WidgetConfig} bag (see element.ts). Reading it here — rather
 * than via a forwarded prop — sidesteps `defineCustomElement` object-prop
 * timing and keeps a single source of truth. Falls back to an empty reactive
 * object when mounted outside a custom element (e.g. unit tests that mount
 * WidgetRoot directly with a host stub).
 */
const host = useHost();
const config: WidgetConfig =
  (host as (HTMLElement & { __chatomConfig?: WidgetConfig }) | null)?.__chatomConfig ??
  reactive<WidgetConfig>({});

// Module renderers are an explicit list (`config.plugins`); nothing is registered by default.
const modules = new RendererRegistry<Component>();
// The config bag is deeply reactive: unwrap so components are never proxied.
for (const plugin of toRaw(config.plugins) ?? []) {
  for (const [slug, renderer] of Object.entries(plugin.renderers ?? {})) modules.register(slug, renderer);
}
provideExtensions(modules.freeze());

/** The live chat facade; replaced wholesale when connection config changes. */
const chat = shallowRef<ChatomChat | null>(null);
/** Monotonic remount counter so secrets in connectionKey are never exposed on the VNode key. */
const connectionVersion = ref(0);

const objectIds = new WeakMap<object, number>();
let nextObjectId = 1;
const oid = (v: object | null | undefined): number | null => {
  if (!v) return null;
  let id = objectIds.get(v);
  if (id === undefined) {
    id = nextObjectId++;
    objectIds.set(v, id);
  }
  return id;
};

/** A connection-identity key: rebuild only when one of these actually changes. */
const connectionKey = computed(() => JSON.stringify([
  config.baseUrl, config.actorId, config.actorType, config.authToken, config.actorHeader,
  config.space, config.spaceTransport, config.tenant, config.credentials, config.timeoutMs,
  config.headers ? Object.keys(config.headers).sort().map((k) => [k, config.headers?.[k]]) : "",
  ...[config.fetch, config.onRequest, config.onResponse, config.onError, config.transport, config.echo, config.auth].map(oid),
]));

function teardown(): void {
  if (chat.value) {
    chat.value.disconnect();
    chat.value = null;
  }
}

function isEchoLike(value: unknown): value is EchoLike {
  if (typeof value !== "object" || value === null) return false;
  const echo = value as Record<string, unknown>;
  return (
    typeof echo.private === "function" &&
    typeof echo.leaveChannel === "function" &&
    (echo.disconnect === undefined || typeof echo.disconnect === "function")
  );
}

function pickTransport(cfg: WidgetConfig): ChatomTransport | undefined {
  if (cfg.transport !== undefined) return cfg.transport;
  if (cfg.echo === undefined) return undefined;
  if (!isEchoLike(cfg.echo)) {
    throw new TypeError("[@axiomasoft/chatom/widget] Invalid Echo instance");
  }
  return new LaravelEchoTransport(cfg.echo);
}

function build(): void {
  teardown();
  if (!config.baseUrl) return;

  const raw = toRaw(config);
  const auth = resolveAuth(raw);
  const client = new ChatomClient({
    ...raw,
    baseUrl: config.baseUrl,
    ...(auth !== undefined ? { auth } : {}),
  });

  const transport = pickTransport(config);
  const next = new ChatomChat({
    client,
    ...(transport !== undefined ? { transport } : {}),
    ...(config.actorId !== undefined
      ? { actor: { type: config.actorType ?? "user", id: config.actorId } }
      : config.actorType !== undefined
        ? { actorType: config.actorType }
        : {}),
    ...(config.space !== undefined ? { space: config.space } : {}),
    ...(config.tenant !== undefined ? { tenant: config.tenant } : {}),
  });
  next.connect();
  connectionVersion.value += 1;
  chat.value = next;
  // Expose the freshly-built facade on the host element + announce it, so a
  // consumer (or the demo) can preload rosters / drive the store directly.
  if (host) {
    (host as HTMLElement & { chat?: ChatomChat }).chat = next;
    host.dispatchEvent(
      new CustomEvent("chatom:chat-ready", { detail: { chat: next }, bubbles: true }),
    );
  }
}

watch(connectionKey, build, { immediate: true });
onBeforeUnmount(teardown);

const tokenStyle = computed<Record<string, string> | undefined>(() => {
  const tokens = config.tokens;
  if (!tokens) return undefined;
  const style: Record<string, string> = {};
  for (const [k, v] of Object.entries(tokens)) {
    if (typeof v !== "string") continue;
    const name = k.startsWith("--chatom-") ? k : /^[a-z0-9-]+$/i.test(k) ? `--chatom-${k}` : "";
    if (name) style[name] = v;
  }
  return style;
});
</script>

<template>
  <!-- A zero-footprint, viewport-fixed overlay so the launcher/popup/drawer
       anchor to the page corner regardless of where the host placed the
       <chatom-widget> element. The token theme + dark switch live on the
       ChatomWidget root itself (it carries `.chatom`), NOT here: a NESTED
       `.chatom` re-declares the light semantic tokens, so `data-chatom-theme`
       must sit on that same `.chatom` element to win — putting it on an
       ancestor would be overridden by the inner light defaults. -->
  <div
    class="chatom-widget-host"
    :class="{ 'chatom-widget-host--page': config?.variant === 'page' }"
  >
    <ChatomWidget
      v-if="chat"
      :key="connectionVersion"
      :chat="chat"
      :variant="config.variant ?? 'popup'"
      :default-open="config.defaultOpen ?? false"
      :corner="config.corner ?? 'bottom-right'"
      :side="config.side ?? 'right'"
      :title="config.title"
      :launcher-label="config.launcherLabel"
      :name-for="config.nameFor"
      :avatar-for="config.avatarFor"
      :resolve-mention="config.resolveMention"
      :labels="config.labels"
      :format-time="config.formatTime"
      :format-day="config.formatDay"
      :style="tokenStyle"
      :data-chatom-theme="config.theme ?? 'light'"
      @open-channel="(ch) => emit('open-channel', ch.id)"
      @toggle="(open) => emit('toggle', open)"
    />
  </div>
</template>

<style>
/* The host wrapper is a zero-footprint fixed overlay: it occupies no layout
   space (so it never shifts host content) but gives the fixed-positioned
   launcher/popup/drawer inside it a viewport-anchored containing context.
   `pointer-events: none` lets clicks through to the host page everywhere except
   the actual widget chrome, which re-enables them. */
.chatom-widget-host {
  position: fixed;
  inset: 0;
  z-index: 2147483000;
  pointer-events: none;
}

.chatom-widget-host--page {
  position: static;
  inset: auto;
  z-index: auto;
  pointer-events: auto;
  width: 100%;
  height: 100%;
}

.chatom-widget-host > * {
  pointer-events: auto;
}
</style>
