import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";

export default defineConfig({ build: {
  outDir: "dist", emptyOutDir: true, sourcemap: true, target: "es2022",
  lib: { entry: fileURLToPath(new URL("./js/index.ts", import.meta.url)), formats: ["es"], fileName: () => "index.js" },
  rollupOptions: { external: [/^@axiomasoft\/chatom(\/.*)?$/, /^vue(\/.*)?$/, /^react(\/.*)?$/, "@vue/test-utils", "@testing-library/react"] },
} });
