import { defineConfig } from "vitest/config";

export default defineConfig({
  esbuild: { jsx: "automatic" },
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
      reportsDirectory: "../../coverage/testkit/combined",
    },
  },
});
