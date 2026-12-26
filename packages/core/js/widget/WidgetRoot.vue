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
const props = {
  config:
    (host as (HTMLElement & { __chatomConfig?: WidgetConfig }) | null)?.__chatomConfig ??
    reactive<WidgetConfig>({}),
};

// Module renderers are an explicit list (`config.plugins`); nothing is registered by default.
const modules = new RendererRegistry<Component>();
// The config bag is deeply reactive: unwrap so components are never proxied.
for (const plugin of toRaw(props.config.plugins) ?? []) {
  for (const [slug, renderer] of Object.entries(plugin.renderers ?? {})) modules.register(slug, renderer);
}
provideExtensions(modules.freeze());

/** The live chat facade; replaced wholesale when connection config changes. */
const chat = shallowRef<ChatomChat | null>(null);
/** Monotonic remount counter so secrets in connectionKey are never exposed on the VNode key. */
const connectionVersion = ref(0);

const objectIds = new WeakMap<object, number>();
let nextObjectId = 1;

function objectIdentity(value: object | null | undefined): number | null {
  if (value === undefined || value === null) {
    return null;
  }
  const known = objectIds.get(value);
  if (known !== undefined) {
    return known;
  }
  objectIds.set(value, nextObjectId);
  return nextObjectId++;
}

function headerKey(headers: WidgetConfig["headers"]): string {
  if (headers === undefined) {
    return "";
  }
  return JSON.stringify(Object.keys(headers).sort().map((key) => [key, headers[key]]));
}

/** A connection-identity key: rebuild only when one of these actually changes. */
const connectionKey = computed(() =>
  JSON.stringify({
    baseUrl: props.config.baseUrl ?? null,
    actorId: props.config.actorId ?? null,
    actorType: props.config.actorType ?? null,
    authToken: props.config.authToken ?? null,
    actorHeader: props.config.actorHeader ?? null,
    space: props.config.space ?? null,
    spaceTransport: props.config.spaceTransport ?? null,
    tenant: props.config.tenant ?? null,
    credentials: props.config.credentials ?? null,
    timeoutMs: props.config.timeoutMs ?? null,
    headers: headerKey(props.config.headers),
    fetch: objectIdentity(props.config.fetch),
    onRequest: objectIdentity(props.config.onRequest),
    onResponse: objectIdentity(props.config.onResponse),
    onError: objectIdentity(props.config.onError),
    transport: objectIdentity(props.config.transport),
    echo: objectIdentity(props.config.echo),
    auth: objectIdentity(props.config.auth),
  }),
);

function teardown(): void {
  if (chat.value) {
    chat.value.disconnect();
    chat.value = null;
  }
}

function isEchoLike(value: unknown): value is EchoLike {
  if (typeof value !== "object" || value === null) return false;
  const echo = value as Record<string, unknown>;
  return typeof echo.private === "function" && typeof echo.leaveChannel === "function" &&
    (echo.disconnect === undefined || typeof echo.disconnect === "function");
}

function pickTransport(config: WidgetConfig): ChatomTransport | undefined {
  if (config.transport !== undefined) {
    return config.transport;
  }
  if (config.echo !== undefined) {
    if (!isEchoLike(config.echo)) {
      throw new TypeError("[@axiomasoft/chatom/widget] Invalid Echo instance");
    }
    return new LaravelEchoTransport(config.echo);
  }
  return undefined; // REST-only (NullTransport) by default.
}

function build(): void {
  teardown();
  const config = props.config;
  if (config.baseUrl === undefined || config.baseUrl === "") {
    // No base URL yet → render the launcher but build nothing. The element
    // surfaces a console warning so a missing `base-url` is obvious.
    return;
  }

  const auth = resolveAuth(config);
  const client = new ChatomClient({
    baseUrl: config.baseUrl,
    ...(auth !== undefined ? { auth } : {}),
    ...(config.headers !== undefined ? { headers: config.headers } : {}),
    ...(config.fetch !== undefined ? { fetch: config.fetch } : {}),
    ...(config.credentials !== undefined ? { credentials: config.credentials } : {}),
    ...(config.timeoutMs !== undefined ? { timeoutMs: config.timeoutMs } : {}),
    ...(config.onRequest !== undefined ? { onRequest: config.onRequest } : {}),
    ...(config.onResponse !== undefined ? { onResponse: config.onResponse } : {}),
    ...(config.onError !== undefined ? { onError: config.onError } : {}),
    ...(config.spaceTransport !== undefined ? { spaceTransport: config.spaceTransport } : {}),
    ...(config.space !== undefined ? { space: config.space } : {}),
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

// Cosmetic props with defaults, threaded straight into <ChatomWidget>.
const variant = computed(() => props.config.variant ?? "popup");
const corner = computed(() => props.config.corner ?? "bottom-right");
const side = computed(() => props.config.side ?? "right");
const title = computed(() => props.config.title ?? "Messages");
const launcherLabel = computed(() => props.config.launcherLabel ?? "Open chat");
const theme = computed(() => props.config.theme ?? "light");
const nameFor = computed(() => props.config.nameFor);
const avatarFor = computed(() => props.config.avatarFor);

function onOpenChannel(channel: { id: string }): void {
  emit("open-channel", channel.id);
}
function onToggle(open: boolean): void {
  emit("toggle", open);
}
</script>

<template>
  <!-- A zero-footprint, viewport-fixed overlay so the launcher/popup/drawer
       anchor to the page corner regardless of where the host placed the
       <chatom-widget> element. The token theme + dark switch live on the
       ChatomWidget root itself (it carries `.chatom`), NOT here: a NESTED
       `.chatom` re-declares the light semantic tokens, so `data-chatom-theme`
       must sit on that same `.chatom` element to win — putting it on an
       ancestor would be overridden by the inner light defaults. -->
  <div class="chatom-widget-host">
    <ChatomWidget
      v-if="chat"
      :key="connectionVersion"
      :chat="chat"
      :variant="variant"
      :corner="corner"
      :side="side"
      :title="title"
      :launcher-label="launcherLabel"
      :name-for="nameFor"
      :avatar-for="avatarFor"
      :data-chatom-theme="theme"
      @open-channel="onOpenChannel"
      @toggle="onToggle"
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

.chatom-widget-host > * {
  pointer-events: auto;
}
</style>
