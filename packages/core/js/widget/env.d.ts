/// <reference types="vite/client" />

declare module "*.vue" {
  import type { DefineComponent } from "vue";
  const component: DefineComponent<Record<string, unknown>, Record<string, unknown>, unknown>;
  export default component;
}

// CSS imported with `?inline` resolves to the bundled stylesheet text — the
// shape the custom element's Shadow DOM `styles` array consumes.
declare module "*.css?inline" {
  const css: string;
  export default css;
}
