import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for `@chatom/voice`. Emits a single ESM bundle from `src/index.ts`
 * with `vue`, `@chatom/vue` and `@chatom/client` externalized (all three are peer
 * dependencies — the consumer owns those copies). Type declarations are emitted
 * separately by `vue-tsc --emitDeclarationOnly` (see package.json `build`).
 *
 * The voice player's component styles are scoped to its SFC `<style>` and consume
 * the consumer's `--chatom-*` design tokens directly. Vite extracts the SFC styles
 * into `dist/style.css`, exported as `@chatom/voice/style.css`.
 */
export default defineConfig({
  plugins: [vue()],
  build: {
    lib: {
      entry: fileURLToPath(new URL("src/index.ts", import.meta.url)),
      formats: ["es"],
      fileName: () => "index.js",
    },
    sourcemap: true,
    rollupOptions: {
      external: ["vue", "@chatom/vue", "@chatom/client"],
    },
  },
});
