import type { Component } from "vue";
import type { ChatomPlugin } from "@axiomasoft/chatom";
import { badge as declaration } from "../index";
import BadgeRenderer from "./BadgeRenderer.vue";

export { BadgeRenderer };
export function badge(): ChatomPlugin<Component> {
  return { ...declaration(), renderers: { "acme.badge": BadgeRenderer } };
}
