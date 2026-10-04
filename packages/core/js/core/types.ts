/** Wire contracts are generated from package-owned JSON Schemas. */
import type { ExtensionActionWireInput } from "../generated/index.js";
export * from "../generated/index.js";

/** Client-facing identifier aliases. */
export type ChannelId = string;
export type MessageId = string;
export type UserId = string;

/** Client convenience input; client.ts maps its names onto the generated wire body. */
export interface ExtensionActionInput {
  actionId: ExtensionActionWireInput["action_id"];
  value?: ExtensionActionWireInput["value"];
  idempotencyKey: ExtensionActionWireInput["idempotency_key"];
}
