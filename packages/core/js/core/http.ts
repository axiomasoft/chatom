/**
 * Thin, typed transport over the chatom REST surface.
 *
 * Responsibilities only: build the URL (base + prefix + query), inject auth and
 * default headers, send JSON or multipart bodies, parse the response into a typed
 * value, and turn any non-2xx into a typed {@link ChatomApiError}. No domain
 * knowledge — that lives in `client.ts`.
 */

import type { Problem, ChatomErrorCode } from "./types.js";

/** The HTTP verbs the API uses. */
export type HttpMethod = "GET" | "POST" | "PUT" | "PATCH" | "DELETE";

/** A minimal structural type for the global `fetch`, so it can be injected. */
export type FetchLike = (
  input: string,
  init?: RequestInit,
) => Promise<Response>;

/** Headers as a plain record (the only shape the client builds internally). */
export type HeaderRecord = Record<string, string>;

/**
 * Auth providers. `headers` may be a static record or a (possibly async) factory
 * resolved per request — so a consumer can inject a Bearer token, a custom actor
 * header (e.g. `a host actor header`), or both, without the client hardcoding a scheme.
 */
export type AuthHeaders =
  HeaderRecord | (() => HeaderRecord | Promise<HeaderRecord>);

/** Query values accepted by the request builder. */
export type QueryValue = string | number | boolean | undefined | null;
export type QueryParams = Record<string, QueryValue>;

/** Options for a single request. */
export interface RequestOptions {
  /** Query string parameters; `undefined`/`null` values are dropped. */
  query?: QueryParams;
  /** JSON body. Mutually exclusive with `form`. */
  body?: unknown;
  /** Multipart body (file upload). Mutually exclusive with `body`. */
  form?: FormData;
  /** Extra per-request headers (merged over defaults + auth). */
  headers?: HeaderRecord;
  /** Per-request abort signal. */
  signal?: AbortSignal;
  /** Per-request `fetch` credentials mode (overrides client default). */
  credentials?: RequestCredentials;
  /** Per-request timeout in milliseconds (overrides client default). */
  timeoutMs?: number;
}

/** Construction options for {@link HttpClient}. */
export interface HttpClientOptions {
  /** Origin + route prefix, e.g. `https://app.test/api/v1/chatom`. */
  baseUrl: string;
  /** Static or per-request auth headers. */
  auth?: AuthHeaders;
  /** Extra static headers sent on every request. */
  headers?: HeaderRecord;
  /** Injected fetch (defaults to the global). */
  fetch?: FetchLike;
  /** Default `fetch` credentials mode (`"include"`, `"same-origin"`, `"omit"`). */
  credentials?: RequestCredentials;
  /** Default request timeout in milliseconds. */
  timeoutMs?: number;
  /**
   * Hook called right before `fetch` on each attempt. May mutate `context`
   * (`headers`, `url`, `body`) in place.
   */
  onRequest?: (context: {
    url: string;
    method: HttpMethod;
    headers: HeaderRecord;
    body?: BodyInit | null;
  }) => void | Promise<void>;
  /** Hook called after each `fetch` response before parsing. */
  onResponse?: (
    response: Response,
    context: { url: string; method: HttpMethod },
  ) => void | Promise<void>;
  /**
   * Hook called on a {@link ChatomApiError}. Return a replacement `Response`
   * (typically via `retry()`) to recover, or return `undefined`/`void` to rethrow.
   */
  onError?:
    | ((
        error: ChatomApiError,
        context: { url: string; method: HttpMethod; attempt: number },
        retry: () => Promise<Response>,
      ) => Promise<Response | undefined> | Response | undefined)
    | ((
        error: ChatomApiError,
        context: { url: string; method: HttpMethod; attempt: number },
        retry: () => Promise<Response>,
      ) => void | Promise<void>);
  /** How `query.space` is transmitted: query param (default), custom header, or omitted. */
  spaceTransport?: "query" | { header: string } | "none";
}

/**
 * A typed error for any non-2xx response. Carries the HTTP status, the parsed
 * problem `code` as `error` and `detail` as the human `message`, the raw parsed
 * body, and validation `errors` when the response was a `422`.
 */
export class ChatomApiError extends Error {
  readonly status: number;
  readonly error: ChatomErrorCode;
  readonly body: unknown;
  readonly errors: Record<string, string[]> | undefined;
  readonly retryAfter: number | undefined;

  constructor(init: {
    status: number;
    error: ChatomErrorCode;
    message: string;
    body: unknown;
    errors?: Record<string, string[]>;
    retryAfter?: number;
  }) {
    super(init.message);
    this.name = "ChatomApiError";
    this.status = init.status;
    this.error = init.error;
    this.body = init.body;
    this.errors = init.errors;
    this.retryAfter = init.retryAfter;
    Object.setPrototypeOf(this, ChatomApiError.prototype);
  }

  /** True when the request failed validation (`422` with an `errors` map). */
  isValidation(): boolean {
    return this.status === 422 && this.errors !== undefined;
  }
}

function isProblem(body: unknown): body is Problem {
  return (
    typeof body === "object" &&
    body !== null &&
    "type" in body &&
    typeof body.type === "string" &&
    body.type.startsWith("urn:chatom:problem:") &&
    "code" in body &&
    typeof body.code === "string" &&
    "detail" in body &&
    typeof body.detail === "string" &&
    "title" in body &&
    typeof body.title === "string" &&
    "status" in body &&
    typeof body.status === "number"
  );
}

/** Append `?a=b&c=d` to a path, skipping `undefined`/`null` values. */
function appendQuery(path: string, query?: QueryParams): string {
  if (!query) {
    return path;
  }

  const search = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value === undefined || value === null) {
      continue;
    }
    search.append(key, String(value));
  }

  const qs = search.toString();
  if (qs === "") {
    return path;
  }

  return path.includes("?") ? `${path}&${qs}` : `${path}?${qs}`;
}

function withTimeoutSignal(
  signal: AbortSignal | undefined,
  timeoutMs: number | undefined,
): [AbortSignal | undefined, (() => void) | undefined] {
  if (!timeoutMs || timeoutMs <= 0) return [signal, undefined];
  const controller = new AbortController();
  const timer = setTimeout(() => {
    controller.abort(new DOMException("Request timed out.", "TimeoutError"));
  }, timeoutMs);
  const clear = (): void => { clearTimeout(timer); };
  if (!signal) return [controller.signal, clear];
  if (typeof AbortSignal.any === "function") return [AbortSignal.any([signal, controller.signal]), clear];
  const onAbort = (): void => { controller.abort(signal.reason); };
  if (signal.aborted) onAbort();
  else signal.addEventListener("abort", onAbort, { once: true });
  return [controller.signal, () => { clear(); signal.removeEventListener("abort", onAbort); }];
}

export class HttpClient {
  private readonly baseUrl: string;
  private readonly fetchImpl: FetchLike;
  private readonly opts: HttpClientOptions;

  constructor(options: HttpClientOptions) {
    this.baseUrl = options.baseUrl.replace(/\/+$/, "");
    this.opts = options;

    if (options.fetch) {
      this.fetchImpl = options.fetch;
    } else if (typeof globalThis.fetch === "function") {
      this.fetchImpl = globalThis.fetch.bind(globalThis);
    } else {
      throw new Error(
        "No fetch implementation available. Pass `fetch` to the client (Node < 18 or a non-fetch runtime).",
      );
    }
  }

  /**
   * Perform a request and parse the body. `204`/empty responses resolve to
   * `undefined` (cast to `T`). Non-2xx throws {@link ChatomApiError}.
   */
  async request<T>(
    method: HttpMethod,
    path: string,
    options: RequestOptions = {},
  ): Promise<T> {
    const { auth, headers: staticHeaders, onRequest, onResponse, onError, spaceTransport } = this.opts;
    let query = options.query;
    let spaceHeader: HeaderRecord | undefined;
    if (spaceTransport && spaceTransport !== "query" && query && Object.hasOwn(query, "space")) {
      const { space, ...rest } = query;
      query = rest;
      if (typeof spaceTransport === "object" && typeof space === "string" && space) {
        spaceHeader = { [spaceTransport.header]: space };
      }
    }

    const baseUrl = this.baseUrl + appendQuery(path, query);
    const credentials = options.credentials ?? this.opts.credentials;
    const timeoutMs = options.timeoutMs ?? this.opts.timeoutMs;
    let activeUrl = baseUrl;
    let activeMethod = method;

    const send = async (): Promise<Response> => {
      const authHeaders = auth ? (typeof auth === "function" ? await auth() : auth) : undefined;
      const headers: HeaderRecord = {
        Accept: "application/json",
        ...staticHeaders,
        ...authHeaders,
        ...spaceHeader,
        ...options.headers,
      };
      let body: BodyInit | null | undefined;
      if (options.form !== undefined) {
        // Do not set Content-Type — the runtime sets the multipart boundary.
        body = options.form;
      } else if (options.body !== undefined) {
        headers["Content-Type"] = "application/json";
        body = JSON.stringify(options.body);
      }
      const reqCtx: { url: string; method: HttpMethod; headers: HeaderRecord; body?: BodyInit | null } = {
        url: baseUrl,
        method,
        headers,
        ...(body !== undefined ? { body } : {}),
      };
      await onRequest?.(reqCtx);
      activeUrl = reqCtx.url;
      activeMethod = reqCtx.method;

      const init: RequestInit = { method: activeMethod, headers: reqCtx.headers };
      if (reqCtx.body !== undefined) init.body = reqCtx.body;
      if (credentials !== undefined) init.credentials = credentials;
      const [signal, cleanup] = withTimeoutSignal(options.signal, timeoutMs);
      if (signal) init.signal = signal;
      try {
        const response = await this.fetchImpl(activeUrl, init);
        await onResponse?.(response, { url: activeUrl, method: activeMethod });
        return response;
      } finally {
        cleanup?.();
      }
    };

    let attempt = 1;
    let response = await send();
    for (;;) {
      try {
        return await this.parse<T>(response);
      } catch (error) {
        if (!(error instanceof ChatomApiError) || !onError) throw error;
        const retried = await onError(error, { url: activeUrl, method: activeMethod, attempt }, send);
        if (!(retried instanceof Response)) throw error;
        attempt += 1;
        response = retried;
      }
    }
  }

  private async parse<T>(response: Response): Promise<T> {
    const text = await response.text();
    const parsed = text === "" ? undefined : safeJsonParse(text);

    if (response.ok) {
      return parsed as T;
    }

    const retryAfterHeader = response.headers.get("Retry-After");
    const retryAfter =
      retryAfterHeader !== null && retryAfterHeader.trim() !== ""
        ? Number(retryAfterHeader)
        : undefined;

    if (isProblem(parsed)) {
      const errors = Object.create(null) as Record<string, string[]>;
      for (const entry of parsed.errors ?? []) {
        const details = Object.hasOwn(errors, entry.pointer)
          ? (errors[entry.pointer] ?? [])
          : [];
        details.push(entry.detail);
        errors[entry.pointer] = details;
      }
      throw new ChatomApiError({
        status: response.status,
        error: parsed.code,
        message: parsed.detail,
        body: parsed,
        ...(parsed.errors !== undefined ? { errors } : {}),
        ...(retryAfter !== undefined && Number.isFinite(retryAfter)
          ? { retryAfter }
          : {}),
      });
    }

    throw new ChatomApiError({
      status: response.status,
      error: "http_error",
      message: `Request failed with status ${String(response.status)}.`,
      body: parsed ?? text,
      ...(retryAfter !== undefined && Number.isFinite(retryAfter)
        ? { retryAfter }
        : {}),
    });
  }
}

function safeJsonParse(text: string): unknown {
  try {
    return JSON.parse(text);
  } catch {
    return text;
  }
}
