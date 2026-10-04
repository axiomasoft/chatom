import { expect, it, vi } from "vitest";
import { Webhook } from "standardwebhooks";
import fixture from "../../../../tests/Fixtures/Contracts/webhooks.json";

it("verifies the PHP signing vector with the reference library", () => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date(fixture.timestamp * 1000));
  try {
    const verifier = new Webhook(fixture.secret);
    const headers = {
      "webhook-id": fixture.id,
      "webhook-timestamp": String(fixture.timestamp),
      "webhook-signature": fixture.signature,
    };
    expect(verifier.verify(fixture.body, headers)).toEqual(JSON.parse(fixture.body));
    expect(() => verifier.verify(fixture.body + " ", headers)).toThrow();
  } finally {
    vi.useRealTimers();
  }
});
