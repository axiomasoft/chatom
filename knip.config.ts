import type { KnipConfig } from "knip";

export default {
  includeEntryExports: false,
  // Both names belong to the published widget contract and share identity.
  ignoreIssues: { "packages/core/js/widget/index.ts": ["duplicates"] },
  workspaces: {
    ".": {
      entry: ["scripts/*.mjs", "tests/Quality/*.test.mjs"],
      project: ["scripts/**/*.mjs", "tests/Quality/**/*.mjs"],
    },
    "packages/core": {
      entry: [
        "js/core/index.ts", "js/vue/index.ts", "js/react/index.ts", "js/widget/index.ts", "js/widget-demo/main.ts", "js/generated/index.ts", "js/generated/fixtures.ts", "js/core/__tests__/wireTypes.typecheck.ts",
      ],
      project: ["js/**/*.{ts,tsx,vue}", "vite.aliases.ts"],
      vite: { config: ["js/**/vite.config.ts"] },
      vitest: { config: ["js/**/vitest.config.ts"] },
      paths: { "@axiomasoft/chatom": ["./js/core/index.ts"], "@axiomasoft/chatom/vue": ["./js/vue/index.ts"], "@axiomasoft/chatom/react": ["./js/react/index.ts"] },
    },
    "packages/attachments": {
      entry: ["js/{headless,vue,react}/index.ts", "js/generated/index.ts"],
      project: ["js/**/*.{ts,tsx,vue}"],
      vite: { config: ["js/**/vite.config.ts"] },
      vitest: { config: ["js/**/vitest.config.ts"] },
      paths: { "@axiomasoft/chatom-attachments": ["./js/headless/index.ts"] },
    },
    "packages/poll": {
      entry: ["js/{vue,react}/index.ts", "js/generated/index.ts"],
      project: ["js/**/*.{ts,tsx,vue}"],
      vite: { config: ["js/**/vite.config.ts"] },
      vitest: { config: ["js/**/vitest.config.ts"] },
    },
    "packages/voice-message": {
      entry: ["js/{vue,react}/index.ts", "js/generated/index.ts"],
      project: ["js/**/*.{ts,tsx,vue}"],
      vite: { config: ["js/**/vite.config.ts"] },
      vitest: { config: ["js/**/vitest.config.ts"] },
    },
    "packages/forum": {
      entry: ["js/{headless,vue}/index.ts", "js/generated/index.ts", "js/headless/__tests__/wireTypes.typecheck.ts"],
      project: ["js/**/*.{ts,tsx,vue}"],
      vite: { config: ["js/**/vite.config.ts"] },
      vitest: { config: ["js/vitest.config.ts"] },
    },
    "packages/testkit": { entry: ["js/index.ts"], project: ["js/**/*.{ts,tsx,vue}", "*.config.ts"] },
    "apps/playground": { project: ["src/**/*.{ts,vue}", "*.config.ts", "e2e/**/*.ts"] },
    "examples/acme-badge": { project: ["js/**/*.{ts,vue}"] },
  },
} satisfies KnipConfig;
