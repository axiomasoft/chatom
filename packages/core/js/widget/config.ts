/**
 * Widget configuration contract for the Web Component.
 *
 * A `<chatom-widget>` is configured two ways that merge into one resolved
 * {@link WidgetConfig}:
 *
 *   1. **HTML attributes** — declarative, string-only, for the "drop a tag on any
 *      page" path (`base-url`, `variant`, `theme`, `auth-token`, `actor-id` …).
 *   2. **JS API** — `el.configure({ … })` / `ChatomWidget.mount(target, opts)`,
 *      for things you cannot express as a string: an injected `fetch`, a ready
 *      `transport`, a built `echo` instance, header factories.
 *
 * The element keeps a reactive merge of both and hands the resolved object to
 * `WidgetRoot`, which (re)builds the `ChatomClient` + `ChatomChat` whenever the
 * connection-defining bits change.
 */

import type { Component } from "vue";
import type {
  ActorRef,
  AuthHeaders,
  ChatomClientOptions,
  ChatomPlugin,
  ChatomTransport,
  FetchLike,
  HeaderRecord,
  HttpClientOptions,
} from "@axiomasoft/chatom";
import type { MentionResolver } from "@axiomasoft/chatom/vue";

/** A minimal structural type for a Laravel Echo instance (peer/optional). */
export interface EchoLikeOption {
  private(channel: string): unknown;
  connector?: unknown;
  [key: string]: unknown;
}

/** Which shell frames the chat window. */
export type WidgetVariant = "popup" | "drawer" | "page";

/** Light/dark for the bundled token theme. */
export type WidgetTheme = "light" | "dark";

/** Launcher / popup corner. */
export type WidgetCorner =
  | "bottom-right"
  | "bottom-left"
  | "top-right"
  | "top-left";

/**
 * The fully-resolved widget configuration. Every field is optional except
 * `baseUrl`, which the element validates before constructing a client.
 */
export interface WidgetConfig {
  /** REST base URL incl. prefix, e.g. `https://api.example.com/api/v1/chatom`. */
  baseUrl?: string;
  /** Acting actor identifier — authors optimistic sends and marks "me". */
  actorId?: string;
  /** Acting actor type paired with `actorId` (defaults to `"user"`). */
  actorType?: string;
  /** Bearer token; shorthand for `auth: { Authorization: "Bearer <token>" }`. */
  authToken?: string;
  /** Name of a custom actor header (default `X-Chatom-Actor`) paired with `actorId`. */
  actorHeader?: string;
  /** Full auth-header control (record or factory). Overrides `authToken`/`actorHeader`. */
  auth?: AuthHeaders;
  /** Extra static headers on every request. */
  headers?: HeaderRecord;
  /** Default space selector threaded into every space-aware request. */
  space?: string;
  /** How the space selector is transmitted: `"query"` (default), `{ header }`, or `"none"`. */
  spaceTransport?: NonNullable<ChatomClientOptions["spaceTransport"]>;
  /** Tenant of the host: realtime channel names start with `chatom.tenant.{tenant}.` inside it. */
  tenant?: string;

  /** Which shell frames the window. */
  variant?: WidgetVariant;
  /** Start opened (reflected from the `default-open` HTML attribute). */
  defaultOpen?: boolean;
  /** Launcher/popup corner. */
  corner?: WidgetCorner;
  /** Drawer edge (drawer variant only). */
  side?: "right" | "left";
  /** Window heading / dialog accessible name. */
  title?: string;
  /** Launcher accessible label. */
  launcherLabel?: string;
  /** Light or dark token theme. Defaults to `light`. */
  theme?: WidgetTheme;

  // --- JS-only injection (cannot be expressed as an attribute) --------------
  /** Injected fetch — for an in-memory mock or a custom transport layer. */
  fetch?: FetchLike;
  /** Default `fetch` credentials mode (`"include"`, `"same-origin"`, `"omit"`). */
  credentials?: RequestCredentials;
  /** Default HTTP request timeout in milliseconds. */
  timeoutMs?: number;
  /** Hook called before each HTTP request attempt. */
  onRequest?: NonNullable<HttpClientOptions["onRequest"]>;
  /** Hook called after each HTTP response before parsing. */
  onResponse?: NonNullable<HttpClientOptions["onResponse"]>;
  /** Hook called on a `ChatomApiError` with a `retry` callback. */
  onError?: NonNullable<HttpClientOptions["onError"]>;
  /** A ready transport (e.g. a `FakeTransport` for demos). Wins over `echo`. */
  transport?: ChatomTransport;
  /** A constructed Laravel Echo instance → wrapped in `LaravelEchoTransport`. */
  echo?: EchoLikeOption;
  /**
   * Module renderers enabled in the widget, e.g. `[attachments()]`. The widget imports no module
   * by default: without a plugin there is no file picker and no file list. Read once, when the
   * element mounts; the plugin components must come from the same Vue instance as the widget.
   */
  plugins?: readonly ChatomPlugin<Component>[];
  /** Author id → display name. */
  nameFor?: (userId: string, actor: ActorRef) => string | undefined;
  /** Author id → avatar url. */
  avatarFor?: (userId: string, actor: ActorRef) => string | null | undefined;
  /** `@mention` handle → actor resolver. */
  resolveMention?: MentionResolver;
  /** Optional UI label overrides for i18n/localization. */
  labels?: Record<string, string>;
  /** Optional message/channel timestamp formatter. */
  formatTime?: (iso: string) => string;
  /** Optional date-divider day label formatter. */
  formatDay?: (iso: string) => string;
  /** Inline `--chatom-*` CSS custom property overrides applied inside the Shadow DOM. */
  tokens?: Record<string, string>;
}

export const ATTRIBUTE_CONFIG_KEYS = {
  "base-url": "baseUrl",
  "actor-id": "actorId",
  "actor-type": "actorType",
  "auth-token": "authToken",
  "actor-header": "actorHeader",
  space: "space",
  tenant: "tenant",
  variant: "variant",
  "default-open": "defaultOpen",
  corner: "corner",
  side: "side",
  title: "title",
  "launcher-label": "launcherLabel",
  theme: "theme",
} as const satisfies Record<string, keyof WidgetConfig>;

/** The set of attributes the custom element observes / maps to config. */
export const OBSERVED_ATTRIBUTES = Object.keys(
  ATTRIBUTE_CONFIG_KEYS,
) as (keyof typeof ATTRIBUTE_CONFIG_KEYS)[];

const ENUM_ATTRS: Record<string, readonly string[]> = {
  variant: ["popup", "drawer", "page"],
  corner: ["bottom-right", "bottom-left", "top-right", "top-left"],
  side: ["right", "left"],
  theme: ["light", "dark"],
};

/** Read the string attributes off an element into a partial config. */
export function configFromAttributes(el: Element): WidgetConfig {
  const config: WidgetConfig = {};
  for (const attr of OBSERVED_ATTRIBUTES) {
    if (!el.hasAttribute(attr)) continue;
    const value = el.getAttribute(attr);
    if (value === null) continue;
    if (attr === "default-open") {
      config.defaultOpen = value !== "false";
    } else {
      const allowed = ENUM_ATTRS[attr];
      if (!allowed || allowed.includes(value)) {
        config[ATTRIBUTE_CONFIG_KEYS[attr] as "baseUrl"] = value;
      }
    }
  }
  return config;
}

/**
 * Resolve the effective auth headers from the high-level shorthands. Explicit
 * `auth` always wins; otherwise build a record from `authToken` (Bearer) and
 * `actorId` (under `actorHeader`, default `X-Chatom-Actor`).
 */
export function resolveAuth(config: WidgetConfig): AuthHeaders | undefined {
  if (config.auth !== undefined) {
    return config.auth;
  }
  const headers: HeaderRecord = {};
  if (config.authToken !== undefined) {
    headers.Authorization = `Bearer ${config.authToken}`;
  }
  if (config.actorId !== undefined) {
    headers[config.actorHeader ?? "X-Chatom-Actor"] = config.actorId;
  }
  return Object.keys(headers).length > 0 ? headers : undefined;
}
