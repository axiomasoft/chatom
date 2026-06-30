/** Components barrel (U3 + U4b). Re-exports every base component + the override registry. */

export { Avatar, type AvatarProps } from "./Avatar.js";
export { MessageBody, type MessageBodyProps } from "./MessageBody.js";
export { MessageItem, type MessageItemProps } from "./MessageItem.js";
export {
  MessageList,
  type MessageListProps,
  type MessageRowRenderProps,
} from "./MessageList.js";
export { MessageInput, type MessageInputProps } from "./MessageInput.js";
export { TypingIndicator, type TypingIndicatorProps } from "./TypingIndicator.js";
export { ChannelList, type ChannelListProps } from "./ChannelList.js";
export { ChannelView, type ChannelViewProps } from "./ChannelView.js";

// U4b — typed component-override registry (plan §4.1)
export {
  ChatomComponents,
  type ChatomComponentsProps,
  useComponents,
  resolveComponent,
  type ComponentOverrides,
  type ComponentKey,
} from "./registry.js";

// U4b — mention parsing (headless helper for custom bodies)
export {
  parseMentions,
  type BodySegment,
  type MentionResolver,
} from "./mentions.js";
