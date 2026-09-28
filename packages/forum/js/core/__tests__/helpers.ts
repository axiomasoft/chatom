import type { FetchLike } from "@axiomasoft/chatom";

/** A single captured request, for assertions. */
export interface CapturedRequest {
  url: string;
  method: string;
  headers: Record<string, string>;
  body: unknown;
}

/** A queued response the fake fetch will return, in order. */
export interface QueuedResponse {
  status?: number;
  json?: unknown;
  text?: string;
  headers?: Record<string, string>;
}

export interface FakeFetch {
  fetch: FetchLike;
  /** All requests captured so far, in call order. */
  calls: CapturedRequest[];
  /** The most recent captured request. */
  last(): CapturedRequest;
}

/**
 * Build an injectable fetch that returns the queued responses in order and records
 * every request. Never touches the network. Mirrors the `@axiomasoft/chatom` test helper so
 * the forum tests assert route/verb/body/cursor the same way.
 */
export function makeFetch(responses: QueuedResponse[]): FakeFetch {
  const calls: CapturedRequest[] = [];
  let index = 0;

  const fetch: FetchLike = async (url, init) => {
    const headers = normalizeHeaders(init?.headers);
    calls.push({
      url,
      method: init?.method ?? "GET",
      headers,
      body: decodeBody(init?.body),
    });

    const queued = responses[index] ?? {};
    index += 1;

    const status = queued.status ?? 200;
    const text =
      queued.text ??
      (queued.json !== undefined ? JSON.stringify(queued.json) : "");

    return new Response(text === "" ? null : text, {
      status,
      headers: queued.headers ?? { "Content-Type": "application/json" },
    });
  };

  return {
    fetch,
    calls,
    last() {
      const call = calls[calls.length - 1];
      if (!call) {
        throw new Error("No request captured.");
      }
      return call;
    },
  };
}

function normalizeHeaders(
  headers: HeadersInit | undefined,
): Record<string, string> {
  if (!headers) {
    return {};
  }
  if (headers instanceof Headers) {
    return Object.fromEntries(headers.entries());
  }
  if (Array.isArray(headers)) {
    return Object.fromEntries(headers);
  }
  return { ...(headers as Record<string, string>) };
}

function decodeBody(body: BodyInit | null | undefined): unknown {
  if (body == null) {
    return undefined;
  }
  if (typeof body === "string") {
    try {
      return JSON.parse(body);
    } catch {
      return body;
    }
  }
  return body;
}
