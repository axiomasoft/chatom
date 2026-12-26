/**
 * Mention parsing for message bodies.
 *
 * Re-exported from the framework-agnostic shared module so React never imports
 * the Vue adapter while preserving `@axiomasoft/chatom/react`'s public surface.
 */

export {
  parseMentions,
  type BodySegment,
  type MentionResolver,
} from "../../shared/mentions.js";
