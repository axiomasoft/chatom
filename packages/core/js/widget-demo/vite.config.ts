import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Demo app for `@axiomasoft/chatom/widget` — a plain HTML host page (js/widget-demo/index.html) that
 * embeds `<chatom-widget>` and drives it against the in-memory mock. Served on
 * http://localhost:5174 (`pnpm --filter @axiomasoft/chatom demo`).
 *
 * Root is `js/widget-demo/` so the HTML is the entry; the widget source is imported from
 * `../widget`. The vue plugin runs in `customElement` mode to match the library
 * build (inline SFC styles into the Shadow DOM).
 */
export default defineConfig({
  root: fileURLToPath(new URL(".", import.meta.url)),
  resolve: {
    alias: [
      { find: /^@axiomasoft\/chatom\/vue$/, replacement: fileURLToPath(new URL("../vue/index.ts", import.meta.url)) },
      { find: /^@axiomasoft\/chatom$/, replacement: fileURLToPath(new URL("../core/index.ts", import.meta.url)) },
    ],
  },
  plugins: [vue({ features: { customElement: true } })],
  server: {
    port: 5174,
  },
  preview: {
    port: 5174,
  },
});
