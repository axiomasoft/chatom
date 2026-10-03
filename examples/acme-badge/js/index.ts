import type { ChatomPlugin } from "@axiomasoft/chatom";

export interface BadgePayload { title: string }

/** The headless declaration has no framework dependency. */
export function badge(): ChatomPlugin {
  return { id: "acme.badge", nodes: [{ slug: "acme.badge", version: 2 }] };
}
