import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for the `@chatom/forum/vue` subpath — the Vue UI layer (F2).
 *
 * Emits a single ESM bundle from `src/vue/index.ts` into `dist/vue/` with `vue`,
 * `@chatom/vue`, `@chatom/client` and `@chatom/forum` externalized (all peer
 * dependencies — the consumer owns those copies; the Vue layer imports the
 * framework-agnostic client through the package's own `.` entry). The SFC styles
 * collect into a single `dist/vue/style.css`, consumed via
 * `import "@chatom/forum/vue/style.css"` — the components read the `@chatom/vue`
 * design tokens (`--chatom-*`), so no token theme ships here.
 *
 * The framework-agnostic client (`src/index.ts`) is built separately by tsup
 * (see package.json `build`); this config touches ONLY the Vue subtree.
 */
export default defineConfig({
  plugins: [vue()],
  build: {
    outDir: "dist/vue",
    emptyOutDir: false,
    cssCodeSplit: false,
    lib: {
      entry: fileURLToPath(new URL("src/vue/index.ts", import.meta.url)),
      formats: ["es"],
      fileName: () => "index.js",
    },
    sourcemap: true,
    rollupOptions: {
      external: ["vue", "@chatom/vue", "@chatom/client", "@chatom/forum"],
    },
  },
});
