import { describe, expect, it } from "vitest";
import { forum } from "../index.js";

it("declares the forum plugin without claiming document nodes", () => {
  expect(forum()).toEqual({ id: "chatom.forum", nodes: [], renderers: {} });
});
