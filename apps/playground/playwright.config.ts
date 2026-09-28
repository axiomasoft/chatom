import { defineConfig, devices } from "@playwright/test";

/**
 * Playwright e2e for the `@axiomasoft/chatom/vue` playground (U4d).
 *
 * The playground (`src/App.vue`) drives the whole UI on an in-memory mock — a
 * fake `fetch` + `FakeTransport`, no backend and no WebSocket — so these specs
 * need no server, DB or media isolation (the canonical `storageState` login from
 * the playwright-e2e skill is N/A: there is no auth and no persisted state; each
 * page load reseeds a fresh mock). What we DO drive via `webServer` is the Vite
 * dev server that serves the playground.
 *
 * Scenarios cover the two demo modes a human checks by hand:
 *   - Embedded (channel rail + active channel): send/optimistic, realtime
 *     incoming, composer, theme, reactions, avatar override;
 *   - Widget (floating launcher → dialog): unread badge, open/select/back, Esc +
 *     focus return, Tab focus-trap.
 */

const PORT = 5173;
const BASE_URL = process.env.E2E_BASE_URL ?? `http://localhost:${PORT}`;
const isCI = !!process.env.CI;

export default defineConfig({
  testDir: "./e2e",
  // The mock reseeds per page load, so specs are independent and parallel-safe.
  fullyParallel: true,
  // Fail the build if a `test.only` was left in the source on CI.
  forbidOnly: isCI,
  retries: isCI ? 2 : 0,
  workers: isCI ? 1 : undefined,
  reporter: isCI ? [["html", { open: "never" }], ["list"]] : "list",

  timeout: 30_000,
  expect: { timeout: 7_500 },

  use: {
    baseURL: BASE_URL,
    // Anchor action targets on `data-testid` (added additively in U4d) rather
    // than CSS classes / visible text, per the playwright-e2e skill.
    testIdAttribute: "data-testid",
    trace: "on-first-retry",
    screenshot: "only-on-failure",
  },

  projects: [
    {
      name: "chromium",
      use: { ...devices["Desktop Chrome"] },
    },
  ],

  // Boot the Vite playground before the run; locally reuse a server already up.
  webServer: {
    command: "npm run dev",
    url: BASE_URL,
    reuseExistingServer: !isCI,
    timeout: 120_000,
  },
});
