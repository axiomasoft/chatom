import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";

import { normalizeWire } from "../contractFixtures/normalizeWire.js";
import {
  MembershipDenied,
  MessageSentEnvelope,
  MinimalMessage,
} from "../../generated/fixtures.js";

const repoRoot = join(
  dirname(fileURLToPath(import.meta.url)),
  "../../../../..",
);
const fixtureRoot = join(repoRoot, "tests/Fixtures/Contracts");

type Manifest = {
  schema_version: string;
  fixtures: Array<{ id: string; file: string; case: string }>;
  negative_controls: Array<{
    file: string;
    case: string;
    mutate: Record<string, unknown>;
  }>;
};

type FixtureDoc = {
  cases: Record<
    string,
    { input: Record<string, unknown>; expected: Record<string, unknown> }
  >;
};

function loadJson<T>(path: string): T {
  return JSON.parse(readFileSync(path, "utf8")) as T;
}

describe("contract fixture parity (P02.4)", () => {
  const manifest = loadJson<Manifest>(join(fixtureRoot, "manifest.json"));

  it("matches the shared manifest schema version", () => {
    expect(manifest.schema_version).toBe("1");
  });

  it("shares schema-checked CloudEvents, problem and resource shapes with PHP", () => {
    expect(MessageSentEnvelope.type).toBe("chatom.message.created");
    expect(MessageSentEnvelope.data.sender).toEqual({ type: "user", id: "7" });
    expect(MembershipDenied.code).toBe("not_a_member");
    expect(MinimalMessage.sender).toEqual({ type: "user", id: "42" });
    expect(normalizeWire(MessageSentEnvelope)).toEqual(MessageSentEnvelope);
  });

  it.each(manifest.fixtures.map((entry) => [entry.id, entry] as const))(
    "%s normalizes like PHP",
    (_id, entry) => {
      const doc = loadJson<FixtureDoc>(join(fixtureRoot, entry.file));
      const fixtureCase = doc.cases[entry.case];
      expect(fixtureCase).toBeDefined();
      if (fixtureCase === undefined) {
        throw new Error(`Missing fixture case ${entry.case}.`);
      }
      const actual = normalizeWire(fixtureCase.input);
      expect(actual).toEqual(fixtureCase.expected);
    },
  );

  it("negative control detects a mutated error code", () => {
    const control = manifest.negative_controls[0];
    if (control === undefined) {
      throw new Error("Missing negative control.");
    }
    const doc = loadJson<FixtureDoc>(join(fixtureRoot, control.file));
    const fixtureCase = doc.cases[control.case];
    if (fixtureCase === undefined) {
      throw new Error(`Missing fixture case ${control.case}.`);
    }
    const mutated = { ...fixtureCase.expected, ...control.mutate };
    const actual = normalizeWire(fixtureCase.input);
    expect(actual).not.toEqual(mutated);
  });
});
