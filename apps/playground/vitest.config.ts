import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";

/**
 * Unit tests for the playground (Slice 7c) — the render-only `MapRenderer` demo.
 * The interactive poll round-trip is covered in `@axiomasoft/chatom-poll/vue`; here we only keep
 * the playground-only render-only map covered by a light unit test. Browser E2E
 * (Playwright) lives under `e2e/` and is configured separately.
 */
export default defineConfig({
  plugins: [vue()],
  test: {
    environment: "happy-dom",
    include: ["src/**/*.test.ts"],
    exclude: ["e2e/**"],
    globals: false,
  },
});
