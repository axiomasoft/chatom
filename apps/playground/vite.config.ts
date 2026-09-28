import { defineConfig } from "vite";
import vue from "@vitejs/plugin-vue";

/**
 * Dev/demo app for `@axiomasoft/chatom/vue`. Runs the themed chat UI against the in-memory
 * mock in `src/mock.ts` — no backend, no WebSocket. `pnpm --filter playground dev`
 * serves it on http://localhost:5173.
 */
export default defineConfig({
  plugins: [vue()],
  server: {
    port: 5173,
  },
});
