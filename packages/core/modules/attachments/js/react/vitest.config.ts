import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";
import { chatomSourceAliases, attachmentsSourceAlias } from "../../../../vite.aliases";

export default defineConfig({
  resolve: { alias: [...chatomSourceAliases, attachmentsSourceAlias] },
  plugins: [vue()],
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
      reportsDirectory: "../../../../coverage/attachments/react",
    },
  },
});
