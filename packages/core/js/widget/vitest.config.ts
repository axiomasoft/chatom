import { fileURLToPath } from "node:url";
import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";

/**
 * Unit-test config. happy-dom provides `customElements.define`, so the smoke
 * test can register `<chatom-widget>` and assert it upgrades into a Shadow DOM
 * with the bundled styles. The vue plugin runs in `customElement` mode to match
 * the library build (inline SFC styles).
 */
export default defineConfig({
  resolve: {
    alias: [
      { find: /^@axiomasoft\/chatom\/vue$/, replacement: fileURLToPath(new URL("../vue/index.ts", import.meta.url)) },
      { find: /^@axiomasoft\/chatom$/, replacement: fileURLToPath(new URL("../core/index.ts", import.meta.url)) },
    ],
  },

  plugins: [vue({ features: { customElement: true } })],
  test: {
    environment: "happy-dom",
    include: ["js/widget/**/*.test.ts"],
    globals: false,
    coverage: {
      provider: "v8",
      all: true,
      include: ["js/**/*.{ts,tsx,vue}"],
      exclude: ["js/**/__tests__/**", "js/**/*.test.{ts,tsx}", "js/**/*.d.ts", "js/generated/**", "js/**/vite.config.ts", "js/**/vitest.config.ts", "js/core/contractFixtures/**", "js/widget-demo/**"],
      reporter: ["json", "json-summary"],
      reportsDirectory: "../../coverage/core/widget",
    },
  },
});
