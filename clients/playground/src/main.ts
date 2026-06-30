/**
 * Playground entry. Imports the full `@chatom/vue` stylesheet (tokens + base +
 * component styles, with dark mode keyed off `data-chatom-theme`) and mounts the
 * demo app onto `#app`.
 */
import { createApp } from "vue";
import "@chatom/vue/style.css";
import App from "./App.vue";

createApp(App).mount("#app");
