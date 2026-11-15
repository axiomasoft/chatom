import type { ActorRef } from "./types.js";

const ACTOR_TYPE = /^[a-z][a-z0-9_-]{0,31}$/;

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
  if (id === undefined || id.length === 0 || new TextEncoder().encode(id).length > 64) return undefined;
  const type = attrs?.actorType;
  if (typeof type !== "string" || !ACTOR_TYPE.test(type)) return undefined;
  return { type, id };
}
