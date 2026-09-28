/**
 * Playground entry. Imports the full `@axiomasoft/chatom/vue` stylesheet (tokens + base +
 * component styles, with dark mode keyed off `data-chatom-theme`) plus the
 * `@axiomasoft/chatom-poll/vue` renderer styles (Slice 7c) and the `@axiomasoft/chatom-voice-message/vue` player
 * styles (Slice 2c), and mounts the demo app onto `#app`.
 */
import { createApp } from "vue";
import "@axiomasoft/chatom/vue/style.css";
import "@axiomasoft/chatom-poll/vue/style.css";
import "@axiomasoft/chatom-voice-message/vue/style.css";
import "@axiomasoft/chatom-forum/vue/style.css";
import App from "./App.vue";

createApp(App).mount("#app");
