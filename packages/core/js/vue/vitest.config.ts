import { fileURLToPath } from "node:url";
import { defineConfig } from "vitest/config";
import vue from "@vitejs/plugin-vue";

export default defineConfig({
  resolve: {
    alias: [
      { find: /^@axiomasoft\/chatom\/vue$/, replacement: fileURLToPath(new URL("../vue/index.ts", import.meta.url)) },
      { find: /^@axiomasoft\/chatom$/, replacement: fileURLToPath(new URL("../core/index.ts", import.meta.url)) },
    ],
  },

  plugins: [vue()],
  test: {
    environment: "happy-dom",
    include: ["js/vue/**/*.test.ts"],
    globals: false,
  },
});
