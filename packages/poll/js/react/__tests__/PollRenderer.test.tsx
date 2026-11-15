import { afterEach, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, waitFor } from "@testing-library/react";
import {
  ChatomChat,
  ChatomClient,
  FakeTransport,
  type FetchLike,
} from "@axiomasoft/chatom";
import { ChatomProvider, type NodeProps } from "@axiomasoft/chatom/react";
import { PollRenderer } from "../index.js";

afterEach(cleanup);
const node: NodeProps["node"] = {
  type: "extension",
  attrs: {
    status: "ok",
    reason: null,
    ext: "chatom.poll",
    instanceId: "poll-1",
    version: 1,
    fallbackText: "poll",
    data: {
      question: "Lunch?",
      options: [{ id: "a", label: "Soup" }],
      allowMultiselect: false,
    },
  },
};
it("dispatches votes through the channel action API and disables pending controls", async () => {
  const fetch = vi.fn<FetchLike>(
     () =>
      Promise.resolve(new Response(
        JSON.stringify({
          data: {
            instanceId: "poll-1",
            tallies: { a: 1 },
            totalVotes: 1,
            voted: "a",
          },
        }),
        { status: 200, headers: { "Content-Type": "application/json" } },
      )),
  );
  const chat = new ChatomChat({
    client: new ChatomClient({ baseUrl: "https://test.invalid", fetch }),
    transport: new FakeTransport(),
  });
  const view = render(
    <ChatomProvider chat={chat}>
      <PollRenderer node={node} channelId="c" messageId="m" />
    </ChatomProvider>,
  );
  const control = view.getByRole("radio");
  fireEvent.click(control);
  expect(control.hasAttribute("disabled")).toBe(true);
  await waitFor(() => { expect(control.getAttribute("aria-checked")).toBe("true"); },
  );
  expect(fetch).toHaveBeenCalledTimes(1);
  expect(fetch.mock.calls[0]?.[0]).toContain("messages/m/nodes/poll-1/actions");
  const body = fetch.mock.calls[0]?.[1]?.body;
  expect(JSON.parse(typeof body === "string" ? body : "")).toMatchObject({
    action_id: "vote",
    value: "a",
  });
  chat.disconnect();
});
it("does not dispatch a vote when the poll is closed", () => {
  const fetch = vi.fn<FetchLike>(
    () => Promise.resolve(new Response("{}", { status: 200 })),
  );
  const chat = new ChatomChat({
    client: new ChatomClient({ baseUrl: "https://test.invalid", fetch }),
    transport: new FakeTransport(),
  });
  const view = render(
    <ChatomProvider chat={chat}>
      <PollRenderer
        node={node}
        state={{ tallies: { a: 1 }, totalVotes: 1, closed: true }}
        channelId="c"
        messageId="m"
      />
    </ChatomProvider>,
  );

  expect(view.getByTestId("poll-closed").textContent).toBe("Closed");
  const control = view.getByRole("radio");
  expect(control.hasAttribute("disabled")).toBe(true);
  fireEvent.click(control);
  expect(fetch).not.toHaveBeenCalled();
  chat.disconnect();
});
it("surfaces failed votes without changing the selection", async () => {

  const chat = new ChatomChat({
    client: new ChatomClient({
      baseUrl: "https://test.invalid",
      fetch:  () => Promise.resolve(new Response("{}", { status: 403 })),
    }),
    transport: new FakeTransport(),
  });
  const view = render(
    <ChatomProvider chat={chat}>
      <PollRenderer node={node} channelId="c" messageId="m" />
    </ChatomProvider>,
  );
  fireEvent.click(view.getByRole("radio"));
  await waitFor(() => { expect(view.getByRole("alert").textContent).toBe("vote failed"); },
  );
  expect(view.getByRole("radio").getAttribute("aria-checked")).toBe("false");
  chat.disconnect();
});
