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

interface Manifest {
  schema_version: string;
  fixtures: { id: string; file: string; case: string }[];
  negative_controls: {
    file: string;
    case: string;
    mutate: Record<string, unknown>;
  }[];
}

interface FixtureDoc {
  cases: Record<
    string,
    { input: Record<string, unknown>; expected: Record<string, unknown> }
  >;
}

function loadJson(path: string): unknown {
  return JSON.parse(readFileSync(path, "utf8")) as unknown;
}

describe("contract fixture parity (P02.4)", () => {
  const manifest = (loadJson(join(fixtureRoot, "manifest.json")) as Manifest);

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
      const doc = (loadJson(join(fixtureRoot, entry.file)) as FixtureDoc);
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
    const doc = (loadJson(join(fixtureRoot, control.file)) as FixtureDoc);
    const fixtureCase = doc.cases[control.case];
    if (fixtureCase === undefined) {
      throw new Error(`Missing fixture case ${control.case}.`);
    }
    const mutated = { ...fixtureCase.expected, ...control.mutate };
    const actual = normalizeWire(fixtureCase.input);
    expect(actual).not.toEqual(mutated);
  });
});
