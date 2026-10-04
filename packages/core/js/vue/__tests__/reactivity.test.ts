import { describe, expect, it } from "vitest";
import { effectScope, nextTick } from "vue";
import { createSignal } from "@axiomasoft/chatom";
import { useSignal, useSelector } from "../reactivity.js";

describe("useSignal", () => {
  it("seeds from the current value and updates on change", async () => {
    const signal = createSignal(1);
    const scope = effectScope();
    const r = required(scope.run(() => useSignal(signal)));

    expect(r.value).toBe(1);
    signal.set(2);
    await nextTick();
    expect(r.value).toBe(2);

    scope.stop();
  });

  it("stops updating after its effect scope disposes (onScopeDispose)", () => {
    const signal = createSignal(1);
    const scope = effectScope();
    const r = required(scope.run(() => useSignal(signal)));

    scope.stop();
    signal.set(99);
    // No subscription remains → the ref keeps its last value.
    expect(r.value).toBe(1);
  });
});

describe("useSelector", () => {
  it("projects a slice and tracks changes to it", () => {
    const signal = createSignal({ a: 1, b: 2 });
    const scope = effectScope();
    const r = required(scope.run(() => useSelector(signal, (s) => s.a)));

    expect(r.value).toBe(1);
    signal.set({ a: 5, b: 2 });
    expect(r.value).toBe(5);

    scope.stop();
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
