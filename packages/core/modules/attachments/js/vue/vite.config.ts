import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for `@axiomasoft/chatom/attachments/vue`. Emits a single ESM bundle from `src/index.ts`
 * with `vue`, `@axiomasoft/chatom/vue` and `@axiomasoft/chatom` externalized (all three are peer
 * dependencies — the consumer owns those copies). Type declarations are emitted
 * separately by `vue-tsc --emitDeclarationOnly` (see package.json `build`).
 *
 * Unlike `@axiomasoft/chatom/vue`, this package ships no token theme of its own: the poll
 * renderer's component styles are scoped to its SFC and consume the consumer's
 * `--chatom-*` tokens directly, so there is no separate CSS entrypoint to emit.
 */
export default defineConfig({
  plugins: [vue()],
  build: {
    outDir: fileURLToPath(new URL("../../../../dist/attachments/vue/", import.meta.url)),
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
