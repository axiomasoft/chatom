/** Components barrel. Re-exports every base SFC + the override registry. */

export { default as ChatProvider } from "./ChatProvider.vue";
export { default as ChannelList } from "./ChannelList.vue";
export { default as ChannelView } from "./ChannelView.vue";
export { default as MessageList } from "./MessageList.vue";
export { default as MessageItem } from "./MessageItem.vue";
export { default as MessageInput } from "./MessageInput.vue";
export { default as TypingIndicator } from "./TypingIndicator.vue";

// full message anatomy
export { default as Avatar } from "./Avatar.vue";
export { default as MessageBody } from "./MessageBody.vue";
export { default as MessageAttachments } from "./MessageAttachments.vue";
export { default as MessageReactions } from "./MessageReactions.vue";
export { default as MessageActions } from "./MessageActions.vue";
export { default as ReactionPicker } from "./ReactionPicker.vue";

// typed component-override registry
export { default as ChatomComponents } from "./ChatomComponents.vue";
export {
  provideComponents,
  provideReactiveComponents,
  useComponents,
  resolveComponent,
  type ComponentOverrides,
  type ComponentKey,
} from "./registry.js";

// mention parsing (headless helper for custom bodies)
export {
  parseMentions,
  type BodySegment,
  type MentionResolver,
} from "./mentions.js";
