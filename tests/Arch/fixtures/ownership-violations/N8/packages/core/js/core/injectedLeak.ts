// N8: the headless core entry imports a module UI and a framework.
import { poll } from "@axiomasoft/chatom/poll/vue";
import { ref } from "vue";

export const injected = [poll, ref];
