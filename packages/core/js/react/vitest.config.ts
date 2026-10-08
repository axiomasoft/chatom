import { fileURLToPath } from "node:url";
import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";

export default defineConfig({
  plugins: [vue()],
  resolve: {
    alias: [
      { find: /^@axiomasoft\/chatom\/vue$/, replacement: fileURLToPath(new URL("../vue/index.ts", import.meta.url)) },
      { find: /^@axiomasoft\/chatom$/, replacement: fileURLToPath(new URL("../core/index.ts", import.meta.url)) },
    ],
  },

  esbuild: {
    jsx: "automatic",
  },
  test: {
    environment: "happy-dom",
    include: ["js/react/**/*.test.{ts,tsx}"],
    globals: false,
    coverage: {
      provider: "v8",
      all: true,
      include: ["js/**/*.{ts,tsx,vue}"],
      exclude: ["js/**/__tests__/**", "js/**/*.test.{ts,tsx}", "js/**/*.d.ts", "js/generated/**", "js/**/vite.config.ts", "js/**/vitest.config.ts", "js/core/contractFixtures/**", "js/widget-demo/**"],
      reporter: ["json", "json-summary"],
      reportsDirectory: "../../coverage/core/react",
    },
  },
});
