/** Wire contracts are generated from forum-owned JSON Schemas. */
import type {
  CursorPage,
  Message,
  SendMessageInput,
  WireFields,
} from "@axiomasoft/chatom";
import type {
  ForumPostExtra,
  ForumPostViewerState,
  ForumSubscription,
  ForumTopic,
  ForumTopicReadIndicator,
  ForumVoteProjection,
} from "../generated/index.js";
export * from "../generated/index.js";

export type ForumCategoryId = string;
export type ForumTagId = string;
export type ForumFlagId = string;
export type ForumSubscriptionId = string;
export type TopicSlug = string;
export type ForumFeedSort = "hot" | "top" | "latest" | "new";
export type ForumSearchSort = "recent" | "relevance";
export type ForumSubscriptionTarget = ForumSubscription["target_type"];
export type ForumSubscriptionLevel = ForumSubscription["level"];
export type ForumReadStatus = ForumTopicReadIndicator["status"];
export type ForumVoteValue = ForumVoteProjection["myVote"];
export type ForumPost = Omit<WireFields<Message>, "extra" | "viewer_state"> & {
  extra: ForumPostExtra | null;
  viewer_state?: ForumPostViewerState | null;
  [key: string]: unknown;
};
export type ForumTopicView = ForumTopic & { posts: CursorPage<ForumPost> };
export interface DataCollection<T> { data: T[] }
export type ForumReplyInput = SendMessageInput;
