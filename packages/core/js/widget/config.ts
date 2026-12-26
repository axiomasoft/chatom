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

/** A minimal structural type for a Laravel Echo instance (peer/optional). */
export interface EchoLikeOption {
  private(channel: string): unknown;
  connector?: unknown;
  [key: string]: unknown;
}

/** Which shell frames the chat window. */
export type WidgetVariant = "popup" | "drawer";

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
}

/** The set of attributes the custom element observes / maps to config. */
export const OBSERVED_ATTRIBUTES = [
  "base-url",
  "actor-id",
  "actor-type",
  "auth-token",
  "actor-header",
  "space",
  "tenant",
  "variant",
  "corner",
  "side",
  "title",
  "launcher-label",
  "theme",
] as const;

export const ATTRIBUTE_CONFIG_KEYS: Record<(typeof OBSERVED_ATTRIBUTES)[number], keyof WidgetConfig> = {
  "base-url": "baseUrl",
  "actor-id": "actorId",
  "actor-type": "actorType",
  "auth-token": "authToken",
  "actor-header": "actorHeader",
  space: "space",
  tenant: "tenant",
  variant: "variant",
  corner: "corner",
  side: "side",
  title: "title",
  "launcher-label": "launcherLabel",
  theme: "theme",
};

/** Read the string attributes off an element into a partial config. */
export function configFromAttributes(el: Element): WidgetConfig {
  const read = (name: string): string | undefined => {
    const value = el.getAttribute(name);
    return value ?? undefined;
  };

  const config: WidgetConfig = {};
  const baseUrl = read("base-url");
  if (baseUrl !== undefined) config.baseUrl = baseUrl;
  const actorId = read("actor-id");
  if (actorId !== undefined) config.actorId = actorId;
  const actorType = read("actor-type");
  if (actorType !== undefined) config.actorType = actorType;
  const authToken = read("auth-token");
  if (authToken !== undefined) config.authToken = authToken;
  const actorHeader = read("actor-header");
  if (actorHeader !== undefined) config.actorHeader = actorHeader;
  const space = read("space");
  if (space !== undefined) config.space = space;
  const tenant = read("tenant");
  if (tenant !== undefined) config.tenant = tenant;
  const variant = read("variant");
  if (variant === "popup" || variant === "drawer") config.variant = variant;
  const corner = read("corner");
  if (
    corner === "bottom-right" ||
    corner === "bottom-left" ||
    corner === "top-right" ||
    corner === "top-left"
  ) {
    config.corner = corner;
  }
  const side = read("side");
  if (side === "right" || side === "left") config.side = side;
  const title = read("title");
  if (title !== undefined) config.title = title;
  const launcherLabel = read("launcher-label");
  if (launcherLabel !== undefined) config.launcherLabel = launcherLabel;
  const theme = read("theme");
  if (theme === "light" || theme === "dark") config.theme = theme;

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
