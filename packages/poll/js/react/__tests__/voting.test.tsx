import { afterEach, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, waitFor } from "@testing-library/react";
import { ChatomChat, ChatomClient, FakeTransport, type FetchLike } from "@axiomasoft/chatom";
import { ChatomProvider, type NodeProps } from "@axiomasoft/chatom/react";
import { PollRenderer } from "../index.js";
import { MinimalMessage } from "../../../../core/js/generated/fixtures.js";

afterEach(cleanup);
const node: NodeProps["node"] = {
  type: "extension",
  attrs: { status: "ok", reason: null, ext: "chatom.poll", instanceId: "poll", version: 1, fallbackText: "poll", data: {} },
};
function create(fetch: FetchLike, props: Partial<NodeProps> = {}) {
  const chat = new ChatomChat({ client: new ChatomClient({ baseUrl: "https://test.invalid", fetch }), transport: new FakeTransport() });
  return { chat, view: render(<ChatomProvider chat={chat}><PollRenderer node={node} channelId="c" messageId="m" {...props} /></ChatomProvider>) };
}
function response(voted?: unknown): Response {
  return new Response(JSON.stringify({ data: { instanceId: "poll", voted } }), { status: 200, headers: { "Content-Type": "application/json" } });
}

it("seeds a returning viewer's ballot and clears it when a fresh projection has no ballot", () => {
  const chat = new ChatomChat({ client: new ChatomClient({ baseUrl: "https://test.invalid", fetch: vi.fn<FetchLike>() }) });
  const message = { ...MinimalMessage, id: "m", channel_id: "c", viewer_state: { poll: { poll: { voted: true, option_ids: ["a"] } } } };
  chat.store.upsertMessage(message);
  const view = render(<ChatomProvider chat={chat}><PollRenderer node={node} channelId="c" messageId="m" state={{ options: [{ id: "a" }], totalVotes: 1, tallies: { a: 1 } }} /></ChatomProvider>);
  expect(view.getByRole("radio").getAttribute("aria-checked")).toBe("true");
  act(() => { chat.store.upsertMessage({ ...message, viewer_state: null }); });
  expect(view.getByRole("radio").getAttribute("aria-checked")).toBe("false");
  chat.disconnect();
});

it("toggles multiselect ballots, reconciles array responses and falls back to the submitted ballot", async () => {
  const fetch = vi.fn<FetchLike>().mockResolvedValueOnce(response(["a", 1])).mockResolvedValueOnce(response()).mockResolvedValueOnce(response());
  const { chat, view } = create(fetch, { state: { options: [{ id: "a", label: "First" }, { id: "b", label: "Second" }], allowMultiselect: true } });
  const first = view.getByRole("checkbox", { name: /First/ });
  const second = view.getByRole("checkbox", { name: /Second/ });
  fireEvent.click(first);
  await waitFor(() => { expect(first.getAttribute("aria-checked")).toBe("true"); });
  fireEvent.click(second);
  await waitFor(() => { expect(second.getAttribute("aria-checked")).toBe("true"); });
  fireEvent.click(first);
  await waitFor(() => { expect(first.getAttribute("aria-checked")).toBe("false"); });
  expect(second.getAttribute("aria-checked")).toBe("true");
  expect(fetch.mock.calls.map(([, init]) => JSON.parse(typeof init?.body === "string" ? init.body : "") as unknown)).toMatchObject([
    { action_id: "vote", value: ["a"] },
    { action_id: "vote", value: ["b"] },
    { action_id: "vote", value: ["a"] },
  ]);
  chat.disconnect();
});

it("filters malformed options, uses id labels and derives totals from finite tallies", () => {
  const fetch = vi.fn<FetchLike>();
  const { chat, view } = create(fetch, { state: { question: 17, options: [null, "bad", {}, { id: "" }, { id: "a", label: 9 }, { id: "b" }], tallies: { a: 1, b: Infinity } } });
  expect(view.getByRole("group").getAttribute("aria-label")).toBe("Poll");
  expect(view.getAllByRole("radio")).toHaveLength(2);
  expect(view.getByRole("radio", { name: /a/ }).textContent).toContain("1 (100%)");
  expect(view.getByRole("radio", { name: /b/ }).textContent).toContain("0 (0%)");
  expect(view.container.textContent).toContain("1 vote");
  chat.disconnect();
});

it("disables voting when message context is incomplete and tolerates absent options", () => {
  const fetch = vi.fn<FetchLike>();
  const { chat, view } = create(fetch, { channelId: undefined, state: { options: [{ id: "a" }], totalVotes: 0, tallies: null } });
  const control = view.getByRole("radio");
  expect(control.hasAttribute("disabled")).toBe(true);
  fireEvent.click(control);
  expect(fetch).not.toHaveBeenCalled();
  expect(control.textContent).toContain("0 (0%)");
  view.rerender(<ChatomProvider chat={chat}><PollRenderer node={node} /></ChatomProvider>);
  expect(view.queryAllByRole("radio")).toHaveLength(0);
  expect(view.container.textContent).toContain("0 votes");
  chat.disconnect();
});

it("keeps the failed ballot unselected and clears the error on retry", async () => {
  const fetch = vi.fn<FetchLike>().mockResolvedValueOnce(new Response("{}", { status: 403 })).mockResolvedValueOnce(response("a"));
  const { chat, view } = create(fetch, { state: { options: [{ id: "a" }] } });
  const control = view.getByRole("radio");
  fireEvent.click(control);
  await waitFor(() => { expect(view.getByRole("alert").textContent).toBe("vote failed"); });
  expect(control.getAttribute("aria-checked")).toBe("false");
  expect(control.hasAttribute("disabled")).toBe(false);
  fireEvent.click(control);
  expect(view.queryByRole("alert")).toBeNull();
  await waitFor(() => { expect(control.getAttribute("aria-checked")).toBe("true"); });
  expect(fetch).toHaveBeenCalledTimes(2);
  chat.disconnect();
});
