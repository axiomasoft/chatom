/**
 * Tests — message actions, reactions, attachments, mentions, avatars and the
 * component-override registry. Each test drives a real `ChatomChat` on the same
 * injectable-fetch + FakeTransport harness as the other component suites.
 */
import { describe, expect, it } from "vitest";
import { defineComponent, h, nextTick, type Component } from "vue";
import { mount } from "@vue/test-utils";
import {
  flush,
  makeChat,
  makeFetch,
  recovery,
  serverMessage,
} from "./helpers.js";
import ChatProvider from "../components/ChatProvider.vue";
import MessageList from "../components/MessageList.vue";
import MessageItem from "../components/MessageItem.vue";
import MessageBody from "../components/MessageBody.vue";
import MessageAttachments from "../components/MessageAttachments.vue";
import MessageReactions from "../components/MessageReactions.vue";
import Avatar from "../components/Avatar.vue";
import ChatomComponents from "../components/ChatomComponents.vue";
import { parseMentions } from "../components/mentions.js";

/** Mount `inner` under a `ChatProvider` bound to `chat`. */
function withChat(chat: unknown, inner: () => unknown) {
  return defineComponent({
    setup() {
      return () => h(ChatProvider, { chat } as never, { default: inner });
    },
  });
}

// ---------------------------------------------------------------------------
// Mentions parsing + rendering
// ---------------------------------------------------------------------------

describe("parseMentions", () => {
  it("splits a body into text + mention segments and never trusts HTML", () => {
    const segments = parseMentions("hi @anna look at <b>this</b> @ben", {
      actorFor: (h) => (h === "anna" ? { type: "user", id: "u-anna" } : undefined),
      nameFor: (h) => (h === "anna" ? "Anna" : h),
    });

    // 5 segments: "hi ", @anna, " look at <b>this</b> ", @ben, "" (trailing none)
    const mentions = segments.filter((s) => s.kind === "mention");
    expect(mentions).toHaveLength(2);
    expect(mentions[0]).toMatchObject({
      handle: "anna",
      label: "@Anna",
      actor: { type: "user", id: "u-anna" },
    });
    expect(mentions[1]).toMatchObject({ handle: "ben", actor: undefined });

    // The raw HTML stays in a TEXT segment — it is never promoted to markup.
    const text = segments
      .filter((s) => s.kind === "text")
      .map((s) => s.text)
      .join("");
    expect(text).toContain("<b>this</b>");
  });

  it("returns no segments for an empty/null body", () => {
    expect(parseMentions(null)).toEqual([]);
    expect(parseMentions("")).toEqual([]);
  });
});

describe("MessageBody", () => {
  it("renders a resolved mention as a clickable chip and escapes the body", () => {
    const message = serverMessage({ id: "m1", body: "ping @anna <script>" });
    const wrapper = mount(MessageBody, {
      props: {
        message,
        resolveMention: { actorFor: () => ({ type: "user", id: "u-anna" }), nameFor: () => "Anna" },
      },
    });

    const chip = wrapper.find(".chatom-mention--link");
    expect(chip.exists()).toBe(true);
    expect(chip.text()).toBe("@Anna");

    // The `<script>` text is rendered as literal text (escaped), not a node.
    expect(wrapper.find("script").exists()).toBe(false);
    expect(wrapper.text()).toContain("<script>");
  });

  it("renders a deleted message as a placeholder", () => {
    const message = serverMessage({ id: "m1", type: "deleted", body: null });
    const wrapper = mount(MessageBody, { props: { message } });
    expect(wrapper.find(".chatom-message__deleted").exists()).toBe(true);
    expect(wrapper.find(".chatom-message__body").exists()).toBe(false);
  });
});

// ---------------------------------------------------------------------------
// Attachments
// ---------------------------------------------------------------------------

describe("MessageAttachments", () => {
  it("renders an image thumbnail and a file chip", () => {
    const message = serverMessage({
      id: "m1",
      attachments: [
        {
          type: "image",
          url: "https://cdn/x.png",
          size_bytes: 2048,
          name: "x.png",
          meta: null,
        },
        {
          type: "document",
          url: "https://cdn/y.pdf",
          size_bytes: 1048576,
          name: "y.pdf",
          meta: null,
        },
      ],
    });
    const wrapper = mount(MessageAttachments, { props: { message } });

    const img = wrapper.find(".chatom-attachment--image img");
    expect(img.exists()).toBe(true);
    expect(img.attributes("src")).toBe("https://cdn/x.png");
    expect(img.attributes("loading")).toBe("lazy");

    const file = wrapper.find(".chatom-attachment--file");
    expect(file.exists()).toBe(true);
    expect(file.text()).toContain("y.pdf");
    expect(file.text()).toContain("1.0 MB");
  });

  it("renders nothing without attachments", () => {
    const wrapper = mount(MessageAttachments, {
      props: { message: serverMessage({ id: "m1" }) },
    });
    expect(wrapper.find(".chatom-attachments").exists()).toBe(false);
  });

  it("renders INERT (no anchor/img) for an UNSAFE attachment url", () => {
    const message = serverMessage({
      id: "m1",
      attachments: [
        // A hostile javascript: url and a data: image — both must be guarded.
        {
          type: "document",
          url: "javascript:alert(1)",
          size_bytes: 10,
          name: "evil",
          meta: null,
        },
        {
          type: "image",
          url: "data:text/html,<script>x</script>",
          size_bytes: 10,
          name: "x",
          meta: null,
        },
      ],
    });
    let wrapper!: ReturnType<typeof mount>;
    expect(() => {
      wrapper = mount(MessageAttachments, { props: { message } });
    }).not.toThrow();

    // No live anchor, no img — the unsafe urls are never bound.
    expect(wrapper.find("a").exists()).toBe(false);
    expect(wrapper.find("img").exists()).toBe(false);
    // But the chips are not blank — the filenames still show (inert).
    expect(wrapper.findAll(".chatom-attachment--unsafe")).toHaveLength(2);
    expect(wrapper.text()).toContain("evil");
    expect(wrapper.text()).toContain("x");
  });
});

// ---------------------------------------------------------------------------
// Avatar fallback
// ---------------------------------------------------------------------------

describe("Avatar", () => {
  it("renders an image when a src is given", () => {
    const wrapper = mount(Avatar, {
      props: { id: "u1", name: "Anna", src: "https://cdn/a.png" },
    });
    expect(wrapper.find("img.chatom-avatar--image").exists()).toBe(true);
  });

  it("falls back to deterministic initials when there is no src", () => {
    const a = mount(Avatar, { props: { id: "u1", name: "Anna" } });
    const b = mount(Avatar, { props: { id: "u1", name: "Anna" } });

    expect(a.find("img").exists()).toBe(false);
    expect(a.text()).toBe("A");
    // Same id → same tint (deterministic colour-by-id).
    expect(a.attributes("style")).toBe(b.attributes("style"));
    expect(a.attributes("style")).toContain("--chatom-avatar-hue");
  });

  it("falls back to initials when the image fails to load", async () => {
    const wrapper = mount(Avatar, {
      props: { id: "u1", name: "Anna", src: "https://cdn/broken.png" },
    });
    expect(wrapper.find("img").exists()).toBe(true);
    await wrapper.find("img").trigger("error");
    await nextTick();
    expect(wrapper.find("img").exists()).toBe(false);
    expect(wrapper.text()).toBe("A");
  });
});

// ---------------------------------------------------------------------------
// Reactions toggle
// ---------------------------------------------------------------------------

describe("MessageReactions", () => {
  it("toggling a chip sends a reaction and marks it as mine", async () => {
    const { fetch, calls } = makeFetch([
      {
        status: 201,
        json: {
          id: "r1",
          message_id: "m1",
          reactor: { type: "user", id: "42" },
          emoji: "👍",
          created_at: "2026-01-01T00:00:00Z",
        },
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "42" });

    const message = serverMessage({ id: "m1", reaction_summary: { "👍": 1 } });
    const wrapper = mount(
      withChat(chat, () => h(MessageReactions, { message })),
    );
    await nextTick();

    const chip = wrapper.find(".chatom-reaction");
    expect(chip.exists()).toBe(true);
    expect(chip.classes()).not.toContain("chatom-reaction--mine");

    await chip.trigger("click");
    await flush();
    await nextTick();

    // The REST add was issued (POST .../reactions) ...
    expect(
      calls.some((c) => c.method === "POST" && c.url.includes("/reactions")),
    ).toBe(true);
    // ... and the chip is now highlighted as the acting user's own.
    expect(wrapper.find(".chatom-reaction").classes()).toContain(
      "chatom-reaction--mine",
    );
  });
});

// ---------------------------------------------------------------------------
// Message actions: edit-in-place + delete
// ---------------------------------------------------------------------------

describe("MessageItem actions", () => {
  it("edit-in-place saves via messages.edit (PATCH)", async () => {
    const { fetch, calls } = makeFetch([
      {
        status: 200,
        json: serverMessage({
          id: "m1",
          body: "edited",
          edited_at: "2026-07-01T10:00:00.000Z",
        }),
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "42" });

    const message = serverMessage({
      id: "m1",
      sender: { type: "user", id: "42" },
      body: "before",
    });
    chat.store.upsertMessages("c", [message]);
    const wrapper = mount(
      withChat(chat, () => h(MessageItem, { message, own: true })),
    );
    await nextTick();

    // Enter edit mode via the actions menu's edit button.
    await wrapper.find('[aria-label="Edit message"]').trigger("click");
    await nextTick();

    const box = wrapper.find(".chatom-message__edit-box");
    expect(box.exists()).toBe(true);
    await box.setValue("edited");
    // Submitting the edit form runs saveEdit (the save button is type="submit").
    await wrapper.find(".chatom-message__edit").trigger("submit");
    await flush();
    await nextTick();

    const patch = calls.find(
      (c) => c.method === "PATCH" && c.url.includes("/messages/m1"),
    );
    expect(patch).toBeDefined();
  });

  it("delete issues messages.delete (DELETE) with self scope for own message", async () => {
    const { fetch, calls } = makeFetch([{ status: 204 }]);
    const { chat } = makeChat(fetch, { userId: "42" });

    const message = serverMessage({
      id: "m1",
      sender: { type: "user", id: "42" },
      body: "bye",
    });
    chat.store.upsertMessages("c", [message]);
    const wrapper = mount(
      withChat(chat, () => h(MessageItem, { message, own: true })),
    );
    await nextTick();

    await wrapper.find('[aria-label="Delete message"]').trigger("click");
    await flush();
    await nextTick();

    const del = calls.find(
      (c) => c.method === "DELETE" && c.url.includes("/messages/m1"),
    );
    expect(del).toBeDefined();
    const body = required(del).body;
    expect(JSON.parse(typeof body === "string" ? body : "")).toEqual({
      revision: 1,
      scope: "self",
    });
  });
});

// ---------------------------------------------------------------------------
// Component-override registry
// ---------------------------------------------------------------------------

describe("component-override registry", () => {
  it("resolves a custom Avatar through ChatomComponents over the default row", async () => {
    const CustomAvatar: Component = defineComponent({
      props: { id: String, name: String, src: String, size: String },
      setup(props) {
        return () => h("span", { class: "my-avatar" }, `★${props.name ?? ""}`);
      },
    });

    const { fetch } = makeFetch([
      {
        json: recovery([
          serverMessage({
            id: "m1",
            sender: { type: "user", id: "99" },
            body: "hi",
          }),
        ]),
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "42" });

    const wrapper = mount(
      withChat(chat, () =>
        h(
          ChatomComponents,
          { overrides: { Avatar: CustomAvatar } },
          {
            default: () =>
              h(MessageList, { channelId: "c", nameFor: () => "Bob" }),
          },
        ),
      ),
    );
    await flush();
    await nextTick();

    // The custom avatar rendered (override resolved), the default initials chip did not.
    expect(wrapper.find(".my-avatar").exists()).toBe(true);
    expect(wrapper.find(".my-avatar").text()).toContain("★Bob");
  });

  it("applies and removes an Avatar override toggled at runtime", async () => {
    const CustomAvatar: Component = defineComponent({
      props: { id: String, name: String, src: String, size: String },
      setup(props) {
        return () => h("span", { class: "my-avatar" }, `★${props.name ?? ""}`);
      },
    });

    const { fetch } = makeFetch([
      {
        json: recovery([
          serverMessage({
            id: "m1",
            sender: { type: "user", id: "99" },
            body: "hi",
          }),
        ]),
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "42" });

    // A root host whose reactive `overrides` prop we flip, like the playground's
    // toggle. The provider lives inside it so `setProps` (root-only) drives it.
    const Host = defineComponent({
      props: { overrides: { type: Object, required: true } },
      setup(props) {
        return () =>
          h(ChatProvider, { chat } as never, {
            default: () =>
              h(
                ChatomComponents,
                { overrides: props.overrides as never },
                {
                  default: () =>
                    h(MessageList, { channelId: "c", nameFor: () => "Bob" }),
                },
              ),
          });
      },
    });

    const wrapper = mount(Host, { props: { overrides: {} } });
    await flush();
    await nextTick();

    // Starts on the default avatar (no override yet).
    expect(wrapper.find(".my-avatar").exists()).toBe(false);
    expect(wrapper.find(".chatom-avatar").exists()).toBe(true);

    // Flip the override ON → the subtree re-skins live.
    await wrapper.setProps({ overrides: { Avatar: CustomAvatar } });
    await nextTick();
    expect(wrapper.find(".my-avatar").exists()).toBe(true);
    expect(wrapper.find(".chatom-avatar").exists()).toBe(false);

    // Flip it OFF → the base default is restored.
    await wrapper.setProps({ overrides: {} });
    await nextTick();
    expect(wrapper.find(".my-avatar").exists()).toBe(false);
    expect(wrapper.find(".chatom-avatar").exists()).toBe(true);
  });

  it("override of the Message row replaces the whole row", async () => {
    const CustomRow: Component = defineComponent({
      props: { message: { type: Object, required: true } },
      setup(props) {
        return () =>
          h(
            "div",
            { class: "my-row" },
            (props.message as { body: string }).body,
          );
      },
    });

    const { fetch } = makeFetch([
      {
        json: recovery([serverMessage({ id: "m1", body: "custom-row-body" })]),
      },
    ]);
    const { chat } = makeChat(fetch, { userId: "42" });

    const wrapper = mount(
      withChat(chat, () =>
        h(
          ChatomComponents,
          { overrides: { Message: CustomRow } },
          { default: () => h(MessageList, { channelId: "c" }) },
        ),
      ),
    );
    await flush();
    await nextTick();

    expect(wrapper.find(".my-row").exists()).toBe(true);
    expect(wrapper.find(".my-row").text()).toBe("custom-row-body");
    // The default message bubble is NOT rendered for this row.
    expect(wrapper.find(".chatom-message__bubble").exists()).toBe(false);
  });
});

// ---------------------------------------------------------------------------
// Composer attachments
// ---------------------------------------------------------------------------

describe("MessageInput attachments", () => {
  it("uploads a chosen file and stages a preview, then folds it into send", async () => {
    const { fetch, calls } = makeFetch([
      {
        status: 201,
        json: {
          type: "image",
          url: "https://cdn/up.png",
          size_bytes: 1234,
          name: "up.png",
          meta: null,
        },
      },
      {
        status: 201,
        json: serverMessage({
          id: "s1",
          client_message_id: "cmid-1",
          body: "with file",
        }),
      },
    ]);
    const { chat } = makeChat(fetch, {
      userId: "42",
      generateId: () => "cmid-1",
    });

    // Import lazily so the earlier helpers stay shared.
    const MessageInput = (await import("../components/MessageInput.vue"))
      .default;
    const wrapper = mount(
      withChat(chat, () => h(MessageInput, { channelId: "c" })),
    );
    await nextTick();

    const file = new File([new Uint8Array([1, 2, 3])], "up.png", {
      type: "image/png",
    });
    const input = wrapper.find('input[type="file"]');
    // Drive the change handler directly with a files list.
    Object.defineProperty(input.element, "files", {
      value: [file],
      configurable: true,
    });
    await input.trigger("change");
    await flush();
    await nextTick();

    // Upload was issued and a preview chip is staged.
    expect(
      calls.some((c) => c.method === "POST" && c.url.includes("/attachments")),
    ).toBe(true);
    expect(wrapper.find(".chatom-attachment-preview").exists()).toBe(true);

    // Sending folds the staged attachment into the send body.
    await wrapper.find("form").trigger("submit");
    await flush();
    await nextTick();

    const send = calls.find(
      (c) =>
        c.method === "POST" &&
        new URL(c.url).pathname.endsWith("/channels/c/messages"),
    );
    expect(send).toBeDefined();
    // The preview strip clears after send.
    expect(wrapper.find(".chatom-attachment-preview").exists()).toBe(false);
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
