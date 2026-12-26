import { describe, expect, it, vi } from "vitest";
import { FakeTransport, NullTransport, LaravelEchoTransport, normalizeEventName, userChannelName, type EchoChannelLike } from "../transport.js";
import { KNOWN_EVENT_TYPES } from "../types.js";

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
    expect(fake.echo.leaveChannel).toHaveBeenCalledWith("private-c");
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

  it("joins the presence channel for typing and presence and leaves both sockets", () => {
    const privateListeners = new Map<string, (payload: unknown) => void>();
    const presenceListeners = new Map<string, (payload: unknown) => void>();
    const privateChannel: EchoChannelLike = { listen(event, callback) { privateListeners.set(event, callback); return this; } };
    const presenceChannel: EchoChannelLike = { listen(event, callback) { presenceListeners.set(event, callback); return this; } };
    const echo = {
      private: vi.fn(() => privateChannel),
      join: vi.fn(() => presenceChannel),
      leaveChannel: vi.fn(),
    };
    const handler = vi.fn();
    const stop = new LaravelEchoTransport(echo).subscribe("chatom.channel.c", handler);
    expect(echo.join).toHaveBeenCalledWith("chatom.channel.c");
    expect([...presenceListeners.keys()]).toEqual([
      ".chatom.typing.started",
      ".chatom.typing.stopped",
      ".chatom.presence.changed",
    ]);
    presenceListeners.get(".chatom.typing.started")?.({ data: "typing" });
    expect(handler).toHaveBeenCalledWith("chatom.typing.started", { data: "typing" });
    stop();
    expect(echo.leaveChannel.mock.calls).toEqual([["private-chatom.channel.c"], ["presence-chatom.channel.c"]]);
  });

  it("keeps the private channel when presence auth throws", () => {
    const echo = {
      private: vi.fn(() => ({ listen: vi.fn() })),
      join: vi.fn(() => { throw new Error("auth"); }),
      leaveChannel: vi.fn(),
    };
    const stop = new LaravelEchoTransport(echo).subscribe("chatom.channel.c", vi.fn());
    expect(echo.private).toHaveBeenCalledOnce();
    stop();
    expect(echo.leaveChannel.mock.calls).toEqual([["private-chatom.channel.c"]]);
  });
});

describe("transport lifecycle", () => {
  it("reports NullTransport transitions and reconnects with removable observers", () => {
    const transport = new NullTransport();
    const state = vi.fn(); const reconnect = vi.fn();
    const stopState = transport.onStateChange(state);
    const stopReconnect = transport.onReconnect(reconnect);
    const unsubscribe = transport.subscribe();
    unsubscribe(); unsubscribe();
    expect(transport.state()).toBe("closed");
    transport.connect(); transport.connect();
    expect(state.mock.calls).toEqual([["open"]]);
    expect(reconnect).not.toHaveBeenCalled();
    transport.disconnect(); transport.connect();
    expect(reconnect).toHaveBeenCalledOnce();
    stopState(); stopReconnect();
    transport.disconnect(); transport.connect();
    expect(state.mock.calls).toEqual([["open"], ["closed"], ["open"]]);
    expect(reconnect).toHaveBeenCalledOnce();
  });

  it("keeps FakeTransport channel handlers independent and removes observers", () => {
    const transport = new FakeTransport();
    const states = vi.fn(); const reconnect = vi.fn(); const handler = vi.fn();
    const stopStates = transport.onStateChange(states);
    const stopReconnect = transport.onReconnect(reconnect);
    const stopFirst = transport.subscribe(userChannelName({ type: "user", id: "42" }), handler);
    const second = vi.fn();
    const stopSecond = transport.subscribe(userChannelName({ type: "user", id: "42" }), second);
    transport.connect(); transport.drop(); transport.restore();
    transport.emit(userChannelName({ type: "user", id: "42" }), "notice", { ok: true });
    expect(handler).toHaveBeenCalledWith("notice", { ok: true });
    expect(reconnect).toHaveBeenCalledOnce();
    expect(states.mock.calls).toEqual([["open"], ["closed"], ["connecting"], ["open"]]);
    stopFirst(); transport.emit(userChannelName({ type: "user", id: "42" }), "next", null);
    expect(handler).toHaveBeenCalledOnce();
    expect(second).toHaveBeenCalledTimes(2);
    stopSecond(); stopSecond(); stopStates(); stopReconnect();
    transport.disconnect(); transport.connect();
    transport.emit("absent", "ignored", {});
    expect(transport.hasSubscription(userChannelName({ type: "user", id: "42" }))).toBe(false);
    expect(states).toHaveBeenCalledTimes(4);
    expect(reconnect).toHaveBeenCalledOnce();
  });

  it("mirrors connector states and closes every owned Echo channel", () => {
    const fake = fakeEcho();
    const callbacks = new Map<string, (...args: unknown[]) => void>();
    const disconnect = vi.fn();
    const echo = { ...fake.echo, disconnect, connector: { pusher: { connection: { bind: (event: string, callback: (...args: unknown[]) => void) => { callbacks.set(event, callback); } } } } };
    const transport = new LaravelEchoTransport(echo);
    const state = vi.fn(); const reconnect = vi.fn();
    const stopState = transport.onStateChange(state);
    const stopReconnect = transport.onReconnect(reconnect);
    const stopChannel = transport.subscribe("first", vi.fn());
    transport.subscribe("second", vi.fn());
    expect(transport.state()).toBe("closed");
    transport.connect(); transport.connect();
    for (const event of ["connecting", "connected", "unavailable", "connected", "disconnected", "connected", "failed"]) callbacks.get(event)?.();
    expect(transport.state()).toBe("closed");
    expect(reconnect).toHaveBeenCalledTimes(3);
    stopState(); stopReconnect();
    transport.disconnect();
    expect(fake.echo.leaveChannel.mock.calls).toEqual([["private-first"], ["private-second"]]);
    expect(disconnect).toHaveBeenCalledOnce();
    stopChannel();
    expect(fake.echo.leaveChannel).toHaveBeenCalledTimes(2);
    transport.connect();
    expect(reconnect).toHaveBeenCalledTimes(3);
    expect(state).toHaveBeenCalledTimes(8);
  });

  it("joins presence channels according to custom presenceMatcher", () => {
    const fake = fakeEcho();
    const presenceChannel: EchoChannelLike = { listen() { return this; } };
    const echo = { ...fake.echo, join: vi.fn(() => presenceChannel) };
    const transport = new LaravelEchoTransport(echo, {
      presenceMatcher: (name) => name.startsWith("rooms."),
    });

    const unsubRoom = transport.subscribe("rooms.42", vi.fn());
    const unsubInbox = transport.subscribe("inbox.42", vi.fn());
    expect(echo.join).toHaveBeenCalledWith("rooms.42");
    expect(echo.join).not.toHaveBeenCalledWith("inbox.42");

    unsubRoom();
    unsubInbox();
    expect(echo.leaveChannel).toHaveBeenCalledWith("presence-rooms.42");
    expect(echo.leaveChannel).not.toHaveBeenCalledWith("presence-inbox.42");
  });
});

