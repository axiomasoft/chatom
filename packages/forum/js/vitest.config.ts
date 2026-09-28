import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";

/**
 * Test config for `@axiomasoft/chatom-forum`. Runs BOTH the framework-agnostic client tests
 * (`src/__tests__`) and the Vue UI-layer tests (`src/vue/__tests__`), so the
 * happy-dom environment + the Vue SFC plugin are always available — the client
 * tests never touch the DOM, so happy-dom is a harmless superset of `node`.
 */
export default defineConfig({
  plugins: [vue()],
  test: {
    environment: "happy-dom",
    include: ["js/**/*.test.ts"],
    globals: false,
  },
});
