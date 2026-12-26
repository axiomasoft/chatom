import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render } from "@testing-library/react";
import type { ChatomNode, MessageDocument } from "@axiomasoft/chatom";
import {
  type NodeProps,
  ChatomComponents,
  ChatomContent,
  ChatomProvider,
  MessageBody,
  MessageItem,
} from "../index.js";
import { serverMessage } from "./helpers.js";

afterEach(cleanup);
const doc = (content: ChatomNode[]): MessageDocument => ({
  schemaVersion: 1,
  type: "doc",
  content,
});
describe("ChatomContent", () => {
  it("walks basic nodes with escaped text, marks, mentions and safe links", () => {
    const onMentionClick = vi.fn();
    const document = doc([
      {
        type: "paragraph",
        content: [
          {
            type: "text",
            text: "<script>x</script>",
            marks: [{ type: "bold" }, { type: "italic" }, { type: "code" }],
          },
          { type: "mention", attrs: { actorType: "bot", actorId: "42", label: "@Ada" } },
          { type: "emoji", attrs: { emoji: "😀" } },
          {
            type: "link",
            attrs: { href: " https://example.test " },
            content: [{ type: "text", text: "safe" }],
          },
          {
            type: "link",
            attrs: { href: "javascript:alert(1)" },
            content: [{ type: "text", text: "unsafe" }],
          },
        ],
      },
    ]);
    const view = render(
      <ChatomContent document={document} onMentionClick={onMentionClick} />,
    );
    expect(view.container.querySelector("script")).toBeNull();
    expect(
      view.container.querySelector(
        ".chatom-text--bold.chatom-text--italic.chatom-text--code",
      )?.textContent,
    ).toBe("<script>x</script>");
    expect(view.container.querySelectorAll("a")).toHaveLength(1);
    expect(view.container.querySelector("a")?.getAttribute("href")).toBe(
      "https://example.test",
    );
    expect(
      view.container.querySelector(".chatom-link--unsafe")?.textContent,
    ).toBe("unsafe");
    fireEvent.click(view.getByText("@Ada"));
    expect(onMentionClick).toHaveBeenCalledWith({ type: "bot", id: "42" });
  });
  it("hands the callback the ActorRef: bot:7 and user:7 are two mentions, and plain text '@bot:7' is none", () => {
    const onMentionClick = vi.fn();
    const view = render(
      <ChatomContent
        document={doc([
          {
            type: "paragraph",
            content: [
              { type: "mention", attrs: { actorType: "bot", actorId: "7", label: "@bot" } },
              { type: "text", text: " @bot:7 " },
              { type: "mention", attrs: { actorType: "user", actorId: "7", label: "@user" } },
              { type: "mention", attrs: { userId: "8", label: "@former" } },
            ],
          },
        ])}
        onMentionClick={onMentionClick}
      />,
    );

    fireEvent.click(view.getByText("@bot"));
    fireEvent.click(view.getByText("@user"));
    // A userId attribute names no actor: the chip is plain text, not a link.
    expect(view.getByText("@former").classList.contains("chatom-mention--link")).toBe(false);

    expect(onMentionClick.mock.calls).toEqual([[{ type: "bot", id: "7" }], [{ type: "user", id: "7" }]]);
    expect(view.container.querySelectorAll(".chatom-mention--link")).toHaveLength(2);
  });
  it("renders link cards, unknown nodes and readable unknown containers", () => {
    const view = render(
      <ChatomContent
        document={doc([
          {
            type: "extension",
            attrs: {
              status: "ok",
              reason: null,
              ext: "chatom.link-card",
              instanceId: "card",
              version: 1,
              data: { url: "https://example.test", title: "card" },
              fallbackText: "preview",
            },
          },
          {
            type: "extension",
            attrs: {
              status: "ok",
              reason: null,
              ext: "acme.future",
              instanceId: "future",
              version: 1,
              data: {},
              fallbackText: "future",
            },
          },
          {
            type: "future-container",
            content: [{ type: "text", text: "readable" }],
          },
        ])}
      />,
    );
    expect(
      view.container.querySelector(".chatom-link-card__title")?.textContent,
    ).toBe("card");
    expect(
      view.container.querySelector(".chatom-extension--fallback")?.textContent,
    ).toBe("future");
    expect(
      view.container.querySelector('[data-node-type="future-container"]')
        ?.textContent,
    ).toBe("readable");
  });
  it("merges resolved state and forwards message context to a plugin", () => {
    const renderer = vi.fn((props: NodeProps) => <span data-message-id={props.messageId}>plugin</span>);
    const node: ChatomNode = {
      type: "extension",
      attrs: {
        status: "ok",
        reason: null,
        ext: "acme.badge",
        instanceId: "badge",
        version: 1,
        data: { kept: 1, changed: 1 },
        fallbackText: "badge",
      },
    };
    render(
      <ChatomProvider
        plugins={[{ id: "acme.badge", renderers: { "acme.badge": renderer } }]}
      >
        <ChatomContent
          document={doc([node])}
          channelId="c"
          messageId="m"
          nodes={[
            {
              status: "ok",
              reason: null,
              type: "acme.badge",
              version: 1,
              instanceId: "badge",
              data: { changed: 2 },
              fallbackText: null,
            },
          ]}
        />
      </ChatomProvider>,
    );
    expect(renderer.mock.calls[0]?.[0]).toMatchObject({
      state: { kept: 1, changed: 2 },
      channelId: "c",
      messageId: "m",
      instanceId: "badge",
    });
  });
  it("caps recursive documents", () => {
    let node: ChatomNode = { type: "text", text: "too deep" };
    for (let i = 0; i < 500; i++)
      node = { type: "future-container", content: [node] };
    const view = render(<ChatomContent document={doc([node])} />);
    expect(view.container.textContent).not.toContain("too deep");
    expect(view.container.textContent).toContain("[future-container]");
  });
  it("MessageItem renders documents and preserves deleted/plain bodies", () => {
    const message = serverMessage({
      id: "m",
      body: "plain",
      content: doc([{ type: "text", text: "document" }]),
    });
    const view = render(<MessageItem message={message} />);
    expect(view.container.textContent).toContain("document");
    view.rerender(<MessageItem message={{ ...message, content: null }} />);
    expect(view.container.textContent).toContain("plain");
    view.rerender(<MessageItem message={{ ...message, type: "deleted" }} />);
    expect(view.container.textContent).toContain("Message deleted");
    expect(view.container.textContent).not.toContain("document");
  });

  it("MessageBody renders rich documents directly and respects MessageBody override in MessageItem", () => {
    const message = serverMessage({
      id: "m-doc",
      body: "fallback-plain",
      content: doc([
        {
          type: "extension",
          attrs: {
            status: "ok",
            reason: null,
            ext: "chatom.link-card",
            instanceId: "card-1",
            version: 1,
            data: { url: "https://example.test", title: "Card Title" },
            fallbackText: "preview",
          },
        },
      ]),
    });

    const direct = render(<MessageBody message={message} />);
    expect(direct.container.querySelector(".chatom-link-card__title")?.textContent).toBe("Card Title");
    direct.unmount();

    const overridden = render(
      <ChatomComponents overrides={{ MessageBody: () => <span data-testid="custom-body">custom</span> }}>
        <MessageItem message={message} />
      </ChatomComponents>,
    );
    expect(overridden.getByTestId("custom-body").textContent).toBe("custom");
    expect(overridden.container.querySelector(".chatom-link-card__title")).toBeNull();
  });

  it("LinkCardRenderer rejects mailto: urls and backslash protocol-relative imageUrl", () => {
    const view = render(
      <ChatomContent
        document={doc([
          {
            type: "extension",
            attrs: {
              status: "ok",
              reason: null,
              ext: "chatom.link-card",
              instanceId: "card-mailto",
              version: 1,
              data: { url: "mailto:phish@evil.test", title: "Mail card" },
              fallbackText: "preview",
            },
          },
          {
            type: "extension",
            attrs: {
              status: "ok",
              reason: null,
              ext: "chatom.link-card",
              instanceId: "card-img",
              version: 1,
              data: {
                url: "https://example.test",
                title: "Safe card",
                imageUrl: "/\\evil.com/tracker.png",
              },
              fallbackText: "preview",
            },
          },
        ])}
      />,
    );

    expect(view.container.querySelectorAll("a.chatom-link-card")).toHaveLength(1);
    expect(view.container.querySelector(".chatom-link-card--unsafe")).not.toBeNull();
    expect(view.container.querySelector("img.chatom-link-card__image")).toBeNull();
  });
});
