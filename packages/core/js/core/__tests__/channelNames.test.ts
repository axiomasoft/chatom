import { describe, expect, it } from "vitest";
import vectors from "../../../../../tests/Fixtures/Realtime/channel-names.json";
import { channelName, channelSegment, userChannelName } from "../transport.js";

describe("channel names mirror the server's default namer", () => {
  it.each(vectors.segments)("encodes the segment $value", ({ value, segment }) => {
    expect(channelSegment(value)).toBe(segment);
  });

  it.each(vectors.channels)("names channel $channel of space $space", ({ space, channel, name }) => {
    expect(channelName(channel, space)).toBe(name);
  });

  it.each(vectors.users)("names the user channel of $type:$id", ({ type, id, name }) => {
    expect(userChannelName({ type, id })).toBe(name);
  });

  it("keeps the frozen default-space name when no space is given", () => {
    expect(channelName("c")).toBe("chatom.channel.c");
    expect(channelName("c", "default")).toBe("chatom.channel.c");
  });
});
