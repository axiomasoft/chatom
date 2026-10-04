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
export type HttpMethod = "GET" | "POST" | "PATCH" | "DELETE";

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
}

/**
 * A typed error for any non-2xx response. Carries the HTTP status, the parsed
 * `error` code and human `message` from the domain-error body, the raw parsed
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

function isFormDataBody(value: unknown): value is FormData {
  return typeof FormData !== "undefined" && value instanceof FormData;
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

export class HttpClient {
  private readonly baseUrl: string;
  private readonly auth: AuthHeaders | undefined;
  private readonly staticHeaders: HeaderRecord;
  private readonly fetchImpl: FetchLike;

  constructor(options: HttpClientOptions) {
    this.baseUrl = options.baseUrl.replace(/\/+$/, "");
    this.auth = options.auth;
    this.staticHeaders = options.headers ?? {};

    const injected = options.fetch;
    if (injected) {
      this.fetchImpl = injected;
    } else if (typeof globalThis.fetch === "function") {
      this.fetchImpl = globalThis.fetch.bind(globalThis);
    } else {
      throw new Error(
        "No fetch implementation available. Pass `fetch` to the client (Node < 18 or a non-fetch runtime).",
      );
    }
  }

  /** Resolve the configured auth headers (record or factory). */
  private async resolveAuth(): Promise<HeaderRecord> {
    if (!this.auth) {
      return {};
    }
    return typeof this.auth === "function" ? this.auth() : this.auth;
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
    const url = this.baseUrl + appendQuery(path, options.query);
    const authHeaders = await this.resolveAuth();

    const headers: HeaderRecord = {
      Accept: "application/json",
      ...this.staticHeaders,
      ...authHeaders,
      ...(options.headers ?? {}),
    };

    const init: RequestInit = { method, headers };

    if (options.form !== undefined) {
      // Do not set Content-Type — the runtime sets the multipart boundary.
      init.body = options.form;
    } else if (options.body !== undefined) {
      headers["Content-Type"] = "application/json";
      init.body = JSON.stringify(options.body);
    }

    if (options.signal) {
      init.signal = options.signal;
    }

    const response = await this.fetchImpl(url, init);
    return this.parse<T>(response);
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
      const errors: Record<string, string[]> = {};
      for (const entry of parsed.errors ?? []) {
        const details = errors[entry.pointer] ?? [];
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
      message: `Request failed with status ${response.status}.`,
      body: parsed ?? text,
      ...(retryAfter !== undefined && !Number.isNaN(retryAfter)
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
