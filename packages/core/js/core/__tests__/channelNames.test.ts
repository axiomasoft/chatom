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

  it.each(vectors.tenants)("prefixes channel $channel of space $space in tenant $tenant", ({ tenant, space, channel, name }) => {
    expect(channelName(channel, space, tenant)).toBe(name);
  });

  it.each(vectors.tenant_users)("prefixes the user channel of $type:$id in tenant $tenant", ({ tenant, type, id, name }) => {
    expect(userChannelName({ type, id }, tenant)).toBe(name);
  });

  it("keeps the frozen default-space name when no space is given", () => {
    expect(channelName("c")).toBe("chatom.channel.c");
    expect(channelName("c", "default")).toBe("chatom.channel.c");
  });
});
