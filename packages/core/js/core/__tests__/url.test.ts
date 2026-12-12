import { describe, expect, it } from "vitest";
import { safeLinkUrl, safeMediaUrl } from "../url.js";

describe("url sanitization", () => {
  it("allows safe trimmed http/https/mailto links and rejects unsafe protocols or control chars", () => {
    expect(safeLinkUrl("  https://example.test/path?q=1  ")).toBe("https://example.test/path?q=1");
    expect(safeLinkUrl("http://localhost:8080/chat")).toBe("http://localhost:8080/chat");
    expect(safeLinkUrl("mailto:support@example.test")).toBe("mailto:support@example.test");

    expect(safeLinkUrl("javascript:alert(1)")).toBeUndefined();
    expect(safeLinkUrl("data:text/html,<script>")).toBeUndefined();
    expect(safeLinkUrl("vbscript:msgbox(1)")).toBeUndefined();
    expect(safeLinkUrl("https:")).toBeUndefined();
    expect(safeLinkUrl("mailto:")).toBeUndefined();
    expect(safeLinkUrl("https://example.test/\u0000bad")).toBeUndefined();
    expect(safeLinkUrl("https://example.test/\nbad")).toBeUndefined();
    expect(safeLinkUrl("//evil.test/steal")).toBeUndefined();
    expect(safeLinkUrl(null)).toBeUndefined();
    expect(safeLinkUrl({})).toBeUndefined();
  });

  it("allows http/https and single-slash relative media URLs while blocking mailto, data, and protocol-relative URLs", () => {
    expect(safeMediaUrl("https://cdn.example.test/img.png")).toBe("https://cdn.example.test/img.png");
    expect(safeMediaUrl("/storage/attachments/1.png")).toBe("/storage/attachments/1.png");

    expect(safeMediaUrl("mailto:user@example.test")).toBeUndefined();
    expect(safeMediaUrl("//evil.test/img.png")).toBeUndefined();
    expect(safeMediaUrl("data:image/svg+xml,<svg/>")).toBeUndefined();
    expect(safeMediaUrl("javascript:alert(1)")).toBeUndefined();
    expect(safeMediaUrl("/bad\u0007path")).toBeUndefined();
  });
});
