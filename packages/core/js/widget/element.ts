/**
 * `<chatom-widget>` — the embeddable chat as a framework-agnostic Custom Element.
 *
 * Pipeline:
 *
 *   tokens.css + chatom.css  (inlined at build via `?inline`)
 *        │  passed as `styles` into ↓
 *   defineCustomElement(WidgetRoot, { shadowRoot: true, styles })
 *        │  → a <chatom-widget> whose whole UI lives in a Shadow DOM, so host
 *        │    page CSS cannot leak in and the widget's CSS cannot leak out.
 *   ChatomWidgetElement  (subclass adding the imperative JS API)
 *        │  → `el.configure({ … })`, attribute reactivity, `ChatomWidget.mount()`
 *   customElements.define("chatom-widget", ChatomWidgetElement)
 *
 * Config is a reactive merge of HTML attributes (string-only) and `configure()`
 * injections (fetch / transport / echo / callbacks). `WidgetRoot` reads it via
 * `useHost()` and (re)builds the `ChatomClient` + `ChatomChat` from it.
 */

import { defineCustomElement, reactive, type Reactive } from "vue";
// `?inline` makes Vite resolve every `@import` and hand us ONE css string with
// no external references — exactly what the Shadow DOM `styles` array needs
// (an injected <style> cannot resolve a relative @import).
import tokensCss from "@axiomasoft/chatom/vue/theme/tokens.css?inline";
import chatomCss from "@axiomasoft/chatom/vue/theme/chatom.css?inline";
import WidgetRoot from "./WidgetRoot.vue";
import {
  ATTRIBUTE_CONFIG_KEYS,
  configFromAttributes,
  OBSERVED_ATTRIBUTES,
  type WidgetConfig,
} from "./config.js";

/** The custom element tag name. */
export const TAG_NAME = "chatom-widget";

/**
 * The reactive config store hung on each element instance. `WidgetRoot` reads
 * `el.__chatomConfig` through `useHost()`; mutating it re-renders the widget and,
 * when a connection field changes, rebuilds the chat facade.
 */
const CONFIG_KEY = "__chatomConfig" as const;

interface ChatomConfigHost extends HTMLElement {
  [CONFIG_KEY]?: Reactive<WidgetConfig>;
}

/** Read (or lazily create) the reactive config bag for an element instance. */
export function hostConfig(el: HTMLElement): Reactive<WidgetConfig> {
  const host = el as ChatomConfigHost;
  host[CONFIG_KEY] ??= reactive<WidgetConfig>({});
  return host[CONFIG_KEY];
}

/**
 * The Vue-generated element class. `shadowRoot: true` isolates the subtree;
 * `styles` injects the bundled token theme INTO that shadow root (the SFC's own
 * `<style>` in WidgetRoot.vue is appended by the Vue SFC compiler automatically).
 * `nonce`/slots are unused.
 */
const VueChatomElement = defineCustomElement(WidgetRoot, {
  shadowRoot: true,
  styles: [tokensCss, chatomCss],
  // The element drives WidgetRoot through a single reactive `config` prop, fed
  // from the host's config bag (set in connectedCallback below).
});

/**
 * `<chatom-widget>` with the imperative JS API layered on top of the Vue element.
 *
 * - `configure(partial)` — merge JS-only config (injected fetch/transport/echo,
 *   header factories, name/avatar resolvers) plus any overrides.
 * - attribute changes — reflected into the reactive config so `base-url`,
 *   `variant`, `theme`, … stay live.
 */
export class ChatomWidgetElement extends VueChatomElement {
  static get observedAttributes(): string[] {
    // Merge our config attributes with whatever the Vue element observes (props).
    const base = ("observedAttributes" in VueChatomElement && Array.isArray(VueChatomElement.observedAttributes)
      ? VueChatomElement.observedAttributes.filter((value: unknown): value is string => typeof value === "string")
      : []);
    return [...new Set([...base, ...OBSERVED_ATTRIBUTES])];
  }

  override connectedCallback(): void {
    // Seed the reactive config from attributes BEFORE Vue mounts. WidgetRoot
    // reads this same bag off the host via `useHost()` (see WidgetRoot.vue), so
    // in-place mutations afterwards stay live without any prop forwarding.
    Object.assign(hostConfig(this), configFromAttributes(this));
    super.connectedCallback();
  }

  // `VueElement` does NOT declare `attributeChangedCallback` — it watches
  // attributes through an internal MutationObserver, so there is no super to
  // chain. This callback is purely additive: reflect OUR observed attributes
  // into the reactive config bag whenever one changes.
  attributeChangedCallback(name: string, _oldValue: string | null, newValue: string | null): void {
    if (!(OBSERVED_ATTRIBUTES as readonly string[]).includes(name)) return;
    const bag = hostConfig(this);
    if (newValue === null) {
      const key = ATTRIBUTE_CONFIG_KEYS[name as keyof typeof ATTRIBUTE_CONFIG_KEYS];
      Reflect.deleteProperty(bag, key);
    }
    Object.assign(bag, configFromAttributes(this));
  }

  /**
   * Merge runtime configuration that cannot be expressed as an attribute — an
   * injected `fetch`, a ready `transport`, a built `echo`, header factories, or
   * `nameFor`/`avatarFor` resolvers. Also accepts any attribute-equivalent field
   * (e.g. `{ baseUrl, theme }`) for fully-programmatic setup.
   */
  configure(partial: WidgetConfig): this {
    Object.assign(hostConfig(this), partial);
    return this;
  }

  /** The current resolved config (read-only view for debugging). */
  getConfig(): WidgetConfig {
    return { ...hostConfig(this) };
  }
}

/**
 * Register `<chatom-widget>` once (idempotent). Safe to call from multiple
 * bundles on the same page — a second define is skipped.
 */
export function defineChatomWidget(tag: string = TAG_NAME): void {
  if (typeof customElements === "undefined") {
    return;
  }
  if (customElements.get(tag) === undefined) {
    customElements.define(tag, ChatomWidgetElement);
  }
}

/**
 * Programmatically mount a widget into `target` (a selector or element). Returns
 * the created `<chatom-widget>` element, already `configure()`d. Useful when a
 * host wants a JS-only setup with injected fetch/transport (e.g. a demo or an
 * SPA that builds its own auth).
 */
export function mount(
  target: string | HTMLElement,
  options: WidgetConfig = {},
): ChatomWidgetElement {
  defineChatomWidget();
  const parent =
    typeof target === "string"
      ? document.querySelector<HTMLElement>(target)
      : target;
  if (parent === null) {
    throw new Error(`[@axiomasoft/chatom/widget] mount target not found: ${(typeof target === "string" ? target : "")}`);
  }
  const el = document.createElement(TAG_NAME) as ChatomWidgetElement;
  // Seed config BEFORE connect so the first render already has it.
  Object.assign(hostConfig(el), options);
  parent.appendChild(el);
  return el;
}
