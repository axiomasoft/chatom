import { describe, expect, it, vi } from "vitest";
import { LaravelEchoTransport, normalizeEventName, type EchoChannelLike } from "../transport.js";
import { KNOWN_EVENT_TYPES } from "../../generated/events.js";

function fakeEcho(all = false) {
  const listeners = new Map<string, (payload: unknown) => void>();
  let receiveAll: ((event: string, payload: unknown) => void) | undefined;
  const channel: EchoChannelLike = { listen(event, callback) { listeners.set(event, callback); return this; } };
  if (all) channel.listenToAll = (callback) => { receiveAll = callback; return channel; };
  const echo = { private: vi.fn(() => channel), leaveChannel: vi.fn() };
  return { echo, listeners, emitAll: (event: string, payload: unknown) => receiveAll?.(event, payload) };
}
describe("Echo forward-compatible transport", () => {
  it.each([".chatom.message.created", "App.Events.chatom.message.created", "App\\Events\\chatom.message.created"])("normalizes %s", (event) => {
    expect(normalizeEventName(event)).toBe("chatom.message.created");
  });
  it("forwards future families through listenToAll and shares channel subscriptions", () => {
    const fake = fakeEcho(true);
    const transport = new LaravelEchoTransport(fake.echo);
    const first = vi.fn(); const second = vi.fn();
    const stopFirst = transport.subscribe("c", first);
    const stopSecond = transport.subscribe("c", second);
    fake.emitAll(".chatom.future.v2", { data: true });
    expect(first).toHaveBeenCalledWith("chatom.future.v2", { data: true });
    expect(second).toHaveBeenCalledOnce();
    expect(fake.listeners.size).toBe(0);
    expect(fake.echo.private).toHaveBeenCalledOnce();
    stopFirst(); expect(fake.echo.leaveChannel).not.toHaveBeenCalled();
    stopSecond(); stopSecond(); expect(fake.echo.leaveChannel).toHaveBeenCalledOnce();
    expect(fake.echo.leaveChannel).toHaveBeenCalledWith("c");
  });
  it("falls back to every generated type", () => {
    const fake = fakeEcho(); const handler = vi.fn();
    new LaravelEchoTransport(fake.echo).subscribe("c", handler);
    expect([...fake.listeners.keys()]).toEqual(KNOWN_EVENT_TYPES.map((type) => `.${type}`));
    fake.listeners.get(".chatom.message.created")?.({ data: "fact" });
    expect(handler).toHaveBeenCalledWith("chatom.message.created", { data: "fact" });
  });
  it("honours the events override even with listenToAll available", () => {
    const fake = fakeEcho(true);
    new LaravelEchoTransport(fake.echo, { events: ["chatom.member.added"] }).subscribe("c", vi.fn());
    expect([...fake.listeners.keys()]).toEqual([".chatom.member.added"]);
  });
});
