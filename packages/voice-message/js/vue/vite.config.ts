import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for `@axiomasoft/chatom/voice-message/vue`. Emits a single ESM bundle from `src/index.ts`
 * with `vue`, `@axiomasoft/chatom/vue` and `@axiomasoft/chatom` externalized (all three are peer
 * dependencies — the consumer owns those copies). Type declarations are emitted
 * separately by `vue-tsc --emitDeclarationOnly` (see package.json `build`).
 *
 * The voice player's component styles are scoped to its SFC `<style>` and consume
 * the consumer's `--chatom-*` design tokens directly. Vite extracts the SFC styles
 * into `dist/style.css`, exported as `@axiomasoft/chatom/voice-message/vue/style.css`.
 */
export default defineConfig({
  plugins: [vue()],
  build: {
    outDir: fileURLToPath(new URL("../../../../dist/voice-message/vue/", import.meta.url)),
    emptyOutDir: true,
    lib: {
      entry: fileURLToPath(new URL("./index.ts", import.meta.url)),
      formats: ["es"],
      fileName: () => "index.js",
    },
    sourcemap: true,
    rollupOptions: {
      external: [/^vue(\/.*)?$/, /^@axiomasoft\/chatom(\/.*)?$/],
    },
  },
});
