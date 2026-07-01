import { defineConfig } from "tsup";

/**
 * Library build for `@chatom/react`. Emits a single ESM bundle + type
 * declarations from `src/index.ts` with `react`, `react-dom` and
 * `@chatom/client` externalized — all three are peer dependencies, so the
 * consumer owns those copies (and there is exactly one React instance, which is
 * mandatory for hooks/context to work).
 *
 * No CSS ships here: the React components reuse the same `chatom-*` class hooks
 * as `@chatom/vue`, so a consumer imports `@chatom/vue/style.css` once. See the
 * package README and `src/index.ts` header.
 */
export default defineConfig({
  entry: ["src/index.ts"],
  format: ["esm"],
  dts: true,
  sourcemap: true,
  clean: true,
  treeshake: true,
  external: ["react", "react-dom", "react/jsx-runtime", "@chatom/client"],
});
