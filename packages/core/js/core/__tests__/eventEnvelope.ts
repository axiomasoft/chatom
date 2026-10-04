/** Shared CE fixture adapter for client tests; not part of the published API. */
import events from "../../../../../tests/Fixtures/Contracts/events.json";
import type { UnknownChatomEvent } from "../../generated/events.js";

export function eventEnvelope(event: string, payload: unknown): UnknownChatomEvent {
  const base = events.cases.message_sent_envelope.expected as UnknownChatomEvent;
  const type = event.startsWith("chatom.") ? event : `chatom.${event}`;
  if (typeof payload === "object" && payload !== null && "data" in payload && "id" in payload) {
    return { ...base, ...payload, type } as UnknownChatomEvent;
  }
  return { ...base, type, id: JSON.stringify([type, payload]), data: payload };
}
