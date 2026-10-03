import { fileURLToPath } from "node:url";
import { defineConfig } from "vitest/config";

export default defineConfig({
  esbuild: {
    jsx: "automatic",
  },
  test: {
    environment: "happy-dom",
    include: ["js/react/**/*.test.{ts,tsx}"],
    globals: false,
  },
});
