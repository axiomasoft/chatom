import type { ActorRef, Message } from "../types.js";
import { MinimalMessage } from "../../generated/fixtures.js";

// Closed schema fields must reject stale wire aliases at compile time.
// @ts-expect-error ActorRef declares no unrecognized field.
const staleActor: ActorRef = { type: "user", id: "42", unrecognized: "42" };
void staleActor;

const { status: _status, ...missingStatus } = MinimalMessage;
// @ts-expect-error Resource fixtures must include every required Message field.
const incompleteMessage: Message = missingStatus;
void incompleteMessage;
void _status;
