import { describe, expect, it } from "vitest";

import { mentionActor } from "../mentions.js";

describe("mentionActor", () => {
  it("reads the canonical actorType and actorId as an ActorRef", () => {
    expect(mentionActor({ actorType: "bot", actorId: "7" })).toEqual({ type: "bot", id: "7" });
    expect(mentionActor({ actorType: "user", actorId: 7 })).toEqual({ type: "user", id: "7" });
  });

  it("keeps one id of two actor types apart", () => {
    expect(mentionActor({ actorType: "bot", actorId: "7" })).not.toEqual(mentionActor({ actorType: "user", actorId: "7" }));
  });

  it("does not read a userId attribute as the target", () => {
    expect(mentionActor({ userId: "42" })).toBeUndefined();
    expect(mentionActor({ userId: "43", actorType: "bot" })).toBeUndefined();
    expect(mentionActor({ actorType: "user", actorId: "44", userId: "45" })).toEqual({ type: "user", id: "44" });
  });

  it("is undefined for a node that names no usable actor", () => {
    for (const attrs of [
      undefined,
      {},
      { actorId: "7" },
      { actorType: "bot" },
      { actorType: "Bot", actorId: "7" },
      { actorType: "bot", actorId: "" },
      { actorType: "bot", actorId: "x".repeat(65) },
      { userId: "8" },
    ]) {
      expect(mentionActor(attrs)).toBeUndefined();
    }
  });
});
