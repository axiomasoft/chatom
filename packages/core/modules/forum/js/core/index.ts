/**
 * `@axiomasoft/chatom/forum` — framework-agnostic TypeScript client over the chatom/forum REST
 * surface (topics, votes, moderation, subscriptions, taxonomy, search). A focused
 * add-on that reuses `@axiomasoft/chatom`'s transport (auth, cursor envelope, typed
 * `ChatomApiError`) rather than reinventing it.
 *
 * Public surface: the {@link ForumClient} class, the {@link createForumClient} factory,
 * the re-exported {@link ChatomApiError}, and all forum domain/request/enum types.
 */

import { ForumClient, type ForumClientOptions } from "./client.js";

export {
  ForumClient,
  ChatomApiError,
  DEFAULT_FORUM_SPACE,
} from "./client.js";
export type {
  ForumClientOptions,
  ForumPageOptions,
  ListTopicsOptions,
  GetTopicOptions,
  SearchOptions,
  AbortOptions,
} from "./client.js";

export type {
  // identifiers
  ForumCategoryId,
  ForumTagId,
  ForumFlagId,
  ForumSubscriptionId,
  TopicSlug,
  // enums
  ForumFeedSort,
  ForumSearchSort,
  ForumSubscriptionTarget,
  ForumSubscriptionLevel,
  ForumReadStatus,
  ForumVoteValue,
  // viewer state
  ForumPostViewerVote,
  ForumPostViewerState,
  ForumTopicReadIndicator,
  ForumTopicViewerState,
  // post extras
  ForumPostVoteAggregate,
  ForumPostExtra,
  ForumPost,
  // resources
  ForumCategory,
  ForumTag,
  ForumTopic,
  ForumFlag,
  ForumSubscription,
  ForumTopicReadState,
  ForumSearchResult,
  ForumVoteProjection,
  // envelopes
  ForumTopicView,
  DataCollection,
  // request payloads
  CreateTopicInput,
  ForumReplyInput,
  CastVoteInput,
  AcceptAnswerInput,
  FlagPostInput,
  HidePostInput,
  RestorePostInput,
  MarkTopicReadInput,
  SetSubscriptionInput,
  DeleteSubscriptionInput,
} from "./types.js";

/**
 * Convenience factory for {@link ForumClient}. Equivalent to
 * `new ForumClient(options)`.
 */
export function createForumClient(options: ForumClientOptions): ForumClient {
  return new ForumClient(options);
}
