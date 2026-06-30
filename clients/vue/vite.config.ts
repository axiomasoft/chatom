import { copyFileSync, mkdirSync, writeFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { defineConfig, type Plugin } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Library build for `@chatom/vue`. Emits a single ESM bundle from `src/index.ts`
 * with `vue` and `@chatom/client` externalized (both are peer dependencies — the
 * consumer owns those copies). Type declarations are emitted separately by
 * `vue-tsc --emitDeclarationOnly` (see package.json `build`).
 *
 * The token theme (U4a) ships as plain CSS, not bundled JS: a small
 * `emit-theme-css` plugin copies `src/theme/*.css` into `dist/theme/` and writes
 * the public `dist/style.css` (full styles) + `dist/theme.css` (tokens only)
 * entrypoints, so a consumer does `import "@chatom/vue/style.css"`.
 */

const distUrl = new URL("dist/", import.meta.url);
const themeSrcUrl = new URL("src/theme/", import.meta.url);

function emitThemeCss(): Plugin {
  return {
    name: "chatom-emit-theme-css",
    apply: "build",
    closeBundle() {
      const distDir = fileURLToPath(distUrl);
      const themeDir = fileURLToPath(new URL("theme/", distUrl));
      mkdirSync(themeDir, { recursive: true });

      for (const file of ["tokens.css", "chatom.css"]) {
        copyFileSync(
          fileURLToPath(new URL(file, themeSrcUrl)),
          fileURLToPath(new URL(file, new URL("theme/", distUrl))),
        );
      }

      // Public entrypoints re-import the copied files so the import graph
      // (chatom.css → tokens.css) is preserved.
      writeFileSync(
        `${distDir}/style.css`,
        `@import "./theme/chatom.css";\n`,
        "utf8",
      );
      writeFileSync(
        `${distDir}/theme.css`,
        `@import "./theme/tokens.css";\n`,
        "utf8",
      );
    },
  };
}

export default defineConfig({
  plugins: [vue(), emitThemeCss()],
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
