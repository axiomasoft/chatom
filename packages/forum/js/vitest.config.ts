import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";
import { chatomSourceAliases, pollVueSourceAlias } from "../../core/vite.aliases";

/**
 * Test config for `@axiomasoft/chatom/forum`. Runs BOTH the framework-agnostic client tests
 * (`src/__tests__`) and the Vue UI-layer tests (`src/vue/__tests__`), so the
 * happy-dom environment + the Vue SFC plugin are always available — the client
 * tests never touch the DOM, so happy-dom is a harmless superset of `node`.
 */
export default defineConfig({
  resolve: { alias: [...chatomSourceAliases, pollVueSourceAlias] },
  plugins: [vue()],
  test: {
    environment: "happy-dom",
    include: ["js/**/*.test.ts"],
    globals: false,
    coverage: {
      provider: "v8",
      all: true,
      include: ["js/**/*.{ts,tsx,vue}"],
      exclude: ["js/**/__tests__/**", "js/**/*.test.{ts,tsx}", "js/**/*.d.ts", "js/generated/**", "js/**/vite.config.ts", "js/**/vitest.config.ts", "js/core/contractFixtures/**", "js/widget-demo/**"],
      reporter: ["json", "json-summary"],
      reportsDirectory: "../../../../coverage/forum/combined",
    },
  },
});
