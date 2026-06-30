import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Demo app for `@chatom/widget` — a plain HTML host page (demo/index.html) that
 * embeds `<chatom-widget>` and drives it against the in-memory mock. Served on
 * http://localhost:5174 (`npm run -w @chatom/widget demo`).
 *
 * Root is `demo/` so the HTML is the entry; the widget source is imported from
 * `../src`. The vue plugin runs in `customElement` mode to match the library
 * build (inline SFC styles into the Shadow DOM).
 */
export default defineConfig({
  root: fileURLToPath(new URL("demo", import.meta.url)),
  plugins: [vue({ features: { customElement: true } })],
  server: {
    port: 5174,
  },
  preview: {
    port: 5174,
  },
});
