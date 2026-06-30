import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for `@chatom/vue`. Emits a single ESM bundle from `src/index.ts`
 * with `vue` and `@chatom/client` externalized (both are peer dependencies — the
 * consumer owns those copies). Type declarations are emitted separately by
 * `vue-tsc --emitDeclarationOnly` (see package.json `build`).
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
      external: ["vue", "@chatom/client"],
    },
  },
});
