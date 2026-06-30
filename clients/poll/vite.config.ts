import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for `@chatom/poll`. Emits a single ESM bundle from `src/index.ts`
 * with `vue`, `@chatom/vue` and `@chatom/client` externalized (all three are peer
 * dependencies — the consumer owns those copies). Type declarations are emitted
 * separately by `vue-tsc --emitDeclarationOnly` (see package.json `build`).
 *
 * Unlike `@chatom/vue`, this package ships no token theme of its own: the poll
 * renderer's component styles are scoped to its SFC and consume the consumer's
 * `--chatom-*` tokens directly, so there is no separate CSS entrypoint to emit.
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
