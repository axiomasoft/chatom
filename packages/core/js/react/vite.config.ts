import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";

export default defineConfig({
  esbuild: { jsx: "automatic" },
  build: {
    lib: { entry: fileURLToPath(new URL("./index.ts", import.meta.url)), formats: ["es"], fileName: () => "index.js" },
    outDir: fileURLToPath(new URL("../../dist/react/", import.meta.url)),
    emptyOutDir: true,
    sourcemap: true,
    target: "es2022",
    rollupOptions: { external: [/^react(\/.*)?$/, /^react-dom(\/.*)?$/, /^@axiomasoft\/chatom(\/.*)?$/] },
  },
});
