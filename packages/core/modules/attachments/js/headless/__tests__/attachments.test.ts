import { describe, expect, it } from "vitest";
import { ChatomClient } from "@axiomasoft/chatom";
import { createAttachmentsClient } from "../index.js";

const BASE = "https://app.test/api/v1/chatom";

interface Call {
  method: string;
  url: string;
  headers: Record<string, string>;
  body: unknown;
  signal: AbortSignal | null | undefined;
}

function fixture(responses: { status?: number; json: unknown }[], options: { space?: string } = {}) {
  const calls: Call[] = [];
  const queue = [...responses];
  const client = new ChatomClient({
    baseUrl: BASE,
    auth: { Authorization: "Bearer t0ken" },
    ...options,
    fetch: (url, init) => {
      calls.push({ method: init?.method ?? "GET", url, headers: (init?.headers ?? {}) as Record<string, string>, body: init?.body, signal: init?.signal });
      const next = queue.shift() ?? { json: {} };
      return Promise.resolve(new Response(JSON.stringify(next.json), { status: next.status ?? 200, headers: { "Content-Type": "application/json" } }));
    },
  });
  return { files: createAttachmentsClient(client), calls };
}

describe("createAttachmentsClient", () => {
  it("POSTs multipart/form-data without a JSON Content-Type and unwraps the resource", async () => {
    const attachment = { type: "image", url: "https://cdn/x.jpg", size_bytes: 1 };
    const { files, calls } = fixture([{ status: 201, json: { data: attachment } }]);

    const result = await files.upload("01J", new Blob(["binary"], { type: "image/jpeg" }), { filename: "photo.jpg" });

    const call = calls[0];
    expect(call?.method).toBe("POST");
    expect(call?.url).toBe(`${BASE}/channels/01J/attachments`);
    expect(call?.headers.Authorization).toBe("Bearer t0ken");
    expect(call?.headers["Content-Type"]).toBeUndefined();
    expect(call?.body).toBeInstanceOf(FormData);
    expect((call?.body as FormData).get("file")).toBeInstanceOf(Blob);
    expect(result).toEqual(attachment);
  });

  it("accepts an unwrapped body, encodes the channel id, and carries the client and per-call space", async () => {
    const { files, calls } = fixture([{ status: 201, json: { url: "https://cdn/file" } }, { status: 201, json: { url: "https://cdn/other" } }], { space: "crm" });

    await expect(files.upload("a b", new Blob(["file"]))).resolves.toEqual({ url: "https://cdn/file" });
    await files.upload("c", new Blob(["file"]), { space: "other" });

    expect(calls[0]?.url).toBe(`${BASE}/channels/a%20b/attachments?space=crm`);
    expect(calls[1]?.url).toBe(`${BASE}/channels/c/attachments?space=other`);
  });

  it("forwards the abort signal", async () => {
    const { files, calls } = fixture([{ status: 201, json: {} }]);
    const controller = new AbortController();
    await files.upload("c", new Blob(["x"]), { signal: controller.signal });
    expect(calls[0]?.signal).toBe(controller.signal);
  });
});
