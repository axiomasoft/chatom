/**
 * `@axiomasoft/chatom/widget` entry — the embeddable Web Component (plan §5.2).
 *
 * Importing this module (or loading the built `chatom-widget.js` via a `<script>`
 * tag) has the SIDE EFFECT of registering `<chatom-widget>` with the browser, so
 * the tag works immediately on any page. The named exports give programmatic
 * control: `ChatomWidget.mount(target, options)`, the element class, the manual
 * `defineChatomWidget()` registrar, and the config types.
 *
 * Self-contained bundle: Vue, `@axiomasoft/chatom/vue` and `@axiomasoft/chatom` are bundled IN
 * (not externalized), so the target site needs no build tooling and no Vue.
 */

import {
  ChatomWidgetElement,
  defineChatomWidget,
  hostConfig,
  mount,
  TAG_NAME,
} from "./element.js";

// Side effect: register the element as soon as this module is evaluated.
defineChatomWidget();

export {
  ChatomWidgetElement,
  defineChatomWidget,
  mount,
  TAG_NAME,
};

export type {
  WidgetConfig,
  WidgetVariant,
  WidgetTheme,
  WidgetCorner,
  EchoLikeOption,
} from "./config.js";

/**
 * The public namespace exposed on `window.ChatomWidget` for the no-build,
 * `<script>`-tag path:
 *
 *   <script src=".../chatom-widget.js"></script>
 *   <script>ChatomWidget.mount("#chat", { baseUrl, actorId })</script>
 */
export const ChatomWidget = {
  TAG_NAME,
  mount,
  define: defineChatomWidget,
  Element: ChatomWidgetElement,
  /** Configure an already-rendered element by selector or reference. */
  configure(
    target: string | HTMLElement,
    options: Parameters<ChatomWidgetElement["configure"]>[0],
  ): ChatomWidgetElement | null {
    const el =
      typeof target === "string"
        ? (document.querySelector(target) as ChatomWidgetElement | null)
        : (target as ChatomWidgetElement);
    if (el === null) {
      return null;
    }
    // Tolerate a not-yet-upgraded element (config bag is created lazily).
    if (typeof el.configure === "function") {
      el.configure(options);
    } else {
      Object.assign(hostConfig(el), options);
    }
    return el;
  },
};

export default ChatomWidget;
