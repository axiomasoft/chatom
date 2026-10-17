import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";

export default defineConfig({
  esbuild: { jsx: "automatic" },
  build: {
    outDir: fileURLToPath(new URL("../../../../dist/voice-message/react/", import.meta.url)),
    emptyOutDir: true,
    lib: { entry: fileURLToPath(new URL("./index.ts", import.meta.url)), formats: ["es"], fileName: () => "index.js" },
    sourcemap: true,
    rollupOptions: { external: [/^react(\/.*)?$/, /^@axiomasoft\/chatom(\/.*)?$/] },
  },
});
