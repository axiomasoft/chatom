import { fileURLToPath } from "node:url";

const source = (path: string) => fileURLToPath(new URL(path, import.meta.url));

/**
 * Public names of the package resolved to their sources, so module tests exercise the code under
 * review through the same import specifiers the shipped bundles use.
 */
export const chatomSourceAliases = [
  { find: /^@axiomasoft\/chatom\/vue$/, replacement: source("./js/vue/index.ts") },
  { find: /^@axiomasoft\/chatom\/react$/, replacement: source("./js/react/index.ts") },
  { find: /^@axiomasoft\/chatom$/, replacement: source("./js/core/index.ts") },
];

/** Sibling module UI is a test-only dependency (a forum post renders a poll node). */
export const pollVueSourceAlias = { find: /^@axiomasoft\/chatom\/poll\/vue$/, replacement: source("./modules/poll/js/vue/index.ts") };

/** A module's UI resolves its own headless client through the public subpath. */
export const attachmentsSourceAlias = { find: /^@axiomasoft\/chatom\/attachments$/, replacement: source("./modules/attachments/js/headless/index.ts") };
