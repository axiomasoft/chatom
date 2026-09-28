import { fileURLToPath } from "node:url";
import { defineConfig } from "vitest/config";

export default defineConfig({
  resolve: {
    alias: [
      { find: /^@axiomasoft\/chatom\/vue$/, replacement: fileURLToPath(new URL("../vue/index.ts", import.meta.url)) },
      { find: /^@axiomasoft\/chatom$/, replacement: fileURLToPath(new URL("../core/index.ts", import.meta.url)) },
    ],
  },

  test: {
    environment: "node",
    include: ["js/core/**/*.test.ts"],
    globals: false,
  },
});
