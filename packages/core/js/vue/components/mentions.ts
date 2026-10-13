/**
 * Mention parsing for message bodies.
 *
 * Splits a raw message body into an ordered list of plain-text and `@mention`
 * segments. The split is done on TOKENS, never by injecting HTML — the segments
 * are rendered with Vue text interpolation downstream (`{{ }}`), so the body is
 * auto-escaped and there is no `v-html` injection surface. This is the whole
 * point: highlight `@anna` without ever trusting the body as markup.
 *
 * A mention token is `@` followed by a handle of word characters, dots or
 * hyphens (`@anna`, `@anna.k`, `@release-ops`). An optional `resolve` map turns a
 * handle into a display name + actor, so a click handler can map the chip back
 * to an actor; unknown handles still render as a (non-actionable) mention chip.
 */

import type { ActorRef } from "@axiomasoft/chatom";

/** A handle → actor mapping, used to resolve `@handle` to a known actor. */
export interface MentionResolver {
  /** Map a bare handle (no `@`) to its actor (`{ type, id }`), or `undefined` if unknown. */
  actorFor?: (handle: string) => ActorRef | undefined;
  /** Map a bare handle to a display name; defaults to the handle itself. */
  nameFor?: (handle: string) => string | undefined;
}

/** One parsed segment of a message body. */
export type BodySegment =
  | { kind: "text"; text: string }
  | {
      kind: "mention";
      /** The raw handle without the leading `@` (e.g. `anna`). */
      handle: string;
      /** The text to display in the chip (`@` + display name). */
      label: string;
      /** Resolved actor, when the handle maps to a known one. */
      actor: ActorRef | undefined;
    };

/** Matches `@handle` where handle is word chars, dot or hyphen (min 1 char). */
const MENTION_RE = /@([\w][\w.-]*)/g;

/**
 * Parse `body` into ordered text/mention segments. A `null`/empty body yields an
 * empty array. Consecutive runs of plain text between mentions are preserved
 * verbatim (including the whitespace), so re-joining the `text`/raw `@handle`
 * reconstructs the original string.
 */
export function parseMentions(
  body: string | null,
  resolve: MentionResolver = {},
): BodySegment[] {
  if (!body) {
    return [];
  }

  const segments: BodySegment[] = [];
  let lastIndex = 0;

  // `matchAll` is safe here — MENTION_RE has the global flag and we read each
  // match's index/length to slice the original string (never re-injecting it).
  for (const match of body.matchAll(MENTION_RE)) {
    const index = match.index;
    const whole = match[0];
    const handle = match[1] ?? "";

    if (index > lastIndex) {
      segments.push({ kind: "text", text: body.slice(lastIndex, index) });
    }

    const actor = resolve.actorFor?.(handle);
    const name = resolve.nameFor?.(handle) ?? handle;
    segments.push({
      kind: "mention",
      handle,
      label: `@${name}`,
      actor,
    });

    lastIndex = index + whole.length;
  }

  if (lastIndex < body.length) {
    segments.push({ kind: "text", text: body.slice(lastIndex) });
  }

  return segments;
}
