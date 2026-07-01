/**
 * Playground entry. Imports the full `@chatom/vue` stylesheet (tokens + base +
 * component styles, with dark mode keyed off `data-chatom-theme`) plus the
 * `@chatom/poll` renderer styles (Slice 7c) and the `@chatom/voice` player
 * styles (Slice 2c), and mounts the demo app onto `#app`.
 */
import { createApp } from "vue";
import "@chatom/vue/style.css";
import "@chatom/poll/style.css";
import "@chatom/voice/style.css";
import "@chatom/forum/vue/style.css";
import App from "./App.vue";

createApp(App).mount("#app");
