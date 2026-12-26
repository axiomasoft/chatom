/**
 * Mention parsing for message bodies.
 *
 * Re-exported from the framework-agnostic shared module so Vue and React share
 * a single parser implementation while preserving `@axiomasoft/chatom/vue`'s public surface.
 */

export {
  parseMentions,
  type BodySegment,
  type MentionResolver,
} from "../../shared/mentions.js";
