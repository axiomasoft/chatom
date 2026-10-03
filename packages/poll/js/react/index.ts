import type { ChatomPlugin } from "@axiomasoft/chatom";
import type { NodeRenderer } from "@axiomasoft/chatom/react";
import { PollRenderer } from "./PollRenderer.js";
export { PollRenderer };

export function poll(): ChatomPlugin<NodeRenderer> {
  return { id: "chatom.poll", nodes: [{ slug: "chatom.poll", version: 1 }], renderers: { "chatom.poll": PollRenderer } };
}
