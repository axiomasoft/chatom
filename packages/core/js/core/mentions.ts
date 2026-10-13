import type { ActorRef } from "./types.js";

const ACTOR_TYPE = /^[a-z][a-z0-9_-]{0,31}$/;

function scalarId(value: unknown): string | undefined {
  if (typeof value === "string") return value;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);
  return undefined;
}

/**
 * The actor a `mention` node names, as the same ActorRef the server resolves. The canonical attrs are `actorType` and
 * `actorId`; a node stored with `userId` alone is a mention of a `user` — the historical meaning, never a type the host
 * configures today. Undefined for a node that names no usable actor: no id, an id over 64 bytes, an `actorId` without its
 * `actorType`, or an `actorId` and a `userId` that disagree.
 */
export function mentionActor(attrs: Readonly<Record<string, unknown>> | undefined): ActorRef | undefined {
  const actorId = scalarId(attrs?.actorId);
  const userId = scalarId(attrs?.userId);
  if (actorId !== undefined && userId !== undefined && actorId !== userId) return undefined;
  const id = actorId ?? userId;
  if (id === undefined || id.length === 0 || new TextEncoder().encode(id).length > 64) return undefined;
  const type = attrs?.actorType ?? (attrs?.actorId !== undefined ? undefined : "user");
  if (typeof type !== "string" || !ACTOR_TYPE.test(type)) return undefined;
  return { type, id };
}
