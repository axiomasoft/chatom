import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for the `@axiomasoft/chatom-forum/vue` subpath — the Vue UI layer (F2).
 *
 * Emits a single ESM bundle from `js/vue/index.ts` into `dist/vue/` with `vue`,
 * `@axiomasoft/chatom/vue`, `@axiomasoft/chatom` and `@axiomasoft/chatom-forum` externalized (all peer
 * dependencies — the consumer owns those copies; the Vue layer imports the
 * framework-agnostic client through the package's own `.` entry). The SFC styles
 * collect into a single `dist/vue/style.css`, consumed via
 * `import "@axiomasoft/chatom-forum/vue/style.css"` — the components read the `@axiomasoft/chatom/vue`
 * design tokens (`--chatom-*`), so no token theme ships here.
 *
 * The framework-agnostic client (`js/core/index.ts`) is built separately by Vite
 * (see package.json `build`); this config touches ONLY the Vue subtree.
 */
export default defineConfig({
  plugins: [vue()],
  build: {
    outDir: fileURLToPath(new URL("../../dist/vue/", import.meta.url)),
    emptyOutDir: true,
    cssCodeSplit: false,
    lib: {
      entry: fileURLToPath(new URL("./index.ts", import.meta.url)),
      formats: ["es"],
      fileName: () => "index.js",
    },
    sourcemap: true,
    rollupOptions: {
      external: [/^vue(\/.*)?$/, /^@axiomasoft\/chatom(-[a-z-]+)?(\/.*)?$/],
    },
  },
});
