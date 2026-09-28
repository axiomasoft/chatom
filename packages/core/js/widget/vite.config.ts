import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for `@axiomasoft/chatom/widget` — the self-contained, embeddable Web
 * Component (plan §5.2).
 *
 * Unlike `@axiomasoft/chatom/vue` (which externalizes Vue + `@axiomasoft/chatom` as peers),
 * THIS bundle is for arbitrary websites with NO build tooling and NO Vue, so it
 * inlines EVERYTHING: Vue, `@axiomasoft/chatom/vue`, `@axiomasoft/chatom`. Two formats ship:
 *
 *   - `chatom-widget.js`  (IIFE)  — for `<script src="…">`; exposes a global
 *                                    `window.ChatomWidget` and self-registers
 *                                    the `<chatom-widget>` custom element.
 *   - `chatom-widget.mjs` (ESM)   — for bundler/`import` consumers.
 *
 * `features.customElement: true` tells the Vue SFC compiler to emit each SFC's
 * `<style>` as an inline string the custom element injects into its Shadow DOM,
 * which is exactly how the host wrapper style in WidgetRoot.vue reaches the
 * shadow root (the token theme is injected separately via `styles: [...]`).
 */
export default defineConfig({
  resolve: {
    alias: [
      { find: /^@axiomasoft\/chatom\/vue$/, replacement: fileURLToPath(new URL("../vue/index.ts", import.meta.url)) },
      { find: /^@axiomasoft\/chatom$/, replacement: fileURLToPath(new URL("../core/index.ts", import.meta.url)) },
    ],
  },
  plugins: [
    vue({
      features: {
        // Inline SFC styles so they travel with the custom element into shadow.
        customElement: true,
      },
    }),
  ],
  build: {
    outDir: fileURLToPath(new URL("../../dist/widget/", import.meta.url)),
    emptyOutDir: true,
    lib: {
      entry: fileURLToPath(new URL("./index.ts", import.meta.url)),
      name: "ChatomWidget",
      formats: ["iife", "es"],
      fileName: (format) =>
        format === "es" ? "chatom-widget.mjs" : "chatom-widget.js",
    },
    sourcemap: true,
    // No externals — the whole runtime is bundled in for a drop-in <script>.
    rollupOptions: {
      output: {
        // Single self-contained file per format; no code-split chunks.
        inlineDynamicImports: true,
        // The IIFE global `window.ChatomWidget` is the named-export namespace
        // (`ChatomWidget.mount(...)`, `ChatomWidget.define()`); no `.default`.
        exports: "named",
      },
    },
    // Larger-than-default budget is expected (Vue + UI bundled in).
    chunkSizeWarningLimit: 1200,
  },
  define: {
    // Vue ships dev warnings behind this flag; a CDN bundle wants production.
    "process.env.NODE_ENV": JSON.stringify("production"),
    __VUE_OPTIONS_API__: "true",
    __VUE_PROD_DEVTOOLS__: "false",
    __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: "false",
  },
});
