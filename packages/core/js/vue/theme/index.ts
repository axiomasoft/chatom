/**
 * Theme barrel (U4a, plan §4.4). The CSS itself ships as `@axiomasoft/chatom/vue/style.css`
 * (full) and `@axiomasoft/chatom/vue/theme.css` (tokens only); this module exports the
 * optional runtime light/dark helpers.
 */

export { useTheme } from "./useTheme.js";
export type { ChatomTheme, UseTheme, UseThemeOptions } from "./useTheme.js";
export { default as ChatomThemeProvider } from "./ChatomTheme.vue";
