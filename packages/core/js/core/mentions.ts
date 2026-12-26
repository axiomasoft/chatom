import type { ActorRef } from "./types.js";

const ACTOR_TYPE = /^[a-z][a-z0-9_-]{0,31}$/;
const encoder = new TextEncoder();

function scalarId(value: unknown): string | undefined {
  if (typeof value === "string") return value;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);
  return undefined;
}

/**
 * The actor a `mention` node names by its `actorType` and `actorId` attrs, as the same ActorRef the server resolves.
 * Undefined for a node that names no usable actor: no id, an id over 64 bytes, or an `actorId` without a valid
 * `actorType`.
 */
export function mentionActor(attrs: Readonly<Record<string, unknown>> | undefined): ActorRef | undefined {
  const id = scalarId(attrs?.actorId);
  // Each UTF-16 code unit encodes to <= 3 UTF-8 bytes, so length <= 21 is guaranteed <= 63 bytes.
  if (id === undefined || id.length === 0 || (id.length > 21 && encoder.encode(id).length > 64)) return undefined;
  const type = attrs?.actorType;
  if (typeof type !== "string" || !ACTOR_TYPE.test(type)) return undefined;
  return { type, id };
}
