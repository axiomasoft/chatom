import { eventEnvelope } from "../../core/__tests__/eventEnvelope.js";
/**
 * Tests — the embeddable widget: launcher open/close, the summary unread
 * badge tracking the store, Esc-to-close + focus return, list→channel→back
 * navigation, and the focus trap keeping Tab inside the dialog.
 *
 * Each test drives a real `ChatomChat` on the same injectable-fetch + FakeTransport
 * harness as the other component suites, so the widget exercises the real reactive store.
 */
import { describe, expect, it } from "vitest";
import { defineComponent, h, nextTick } from "vue";
import { mount } from "@vue/test-utils";
import { channelName, type ChatomChat } from "@axiomasoft/chatom";
import {
  channelPage,
  channelRecord,
  flush,
  makeChat,
  makeFetch,
  recovery,
  serverMessage,
} from "./helpers.js";
import ChatProvider from "../components/ChatProvider.vue";
import ChatLauncher from "../widget/ChatLauncher.vue";
import ChatWindow from "../widget/ChatWindow.vue";
import ChatomWidget from "../widget/ChatomWidget.vue";

/** A channel-list response + one empty message page (per opened channel). */
function widgetFetch() {
  return makeFetch([
    {
      json: channelPage([
        channelRecord("a", "Alpha"),
        channelRecord("b", "Beta"),
      ]),
    },
    {
      json: recovery([
        serverMessage({ id: "m1", channel_id: "a", body: "hi from alpha" }),
      ]),
    },
    {
      json: recovery([
        serverMessage({ id: "m2", channel_id: "b", body: "hi from beta" }),
      ]),
    },
  ]);
}

/** Seed a member roster so unread badges have something to read. */
function seedUnread(
  chat: ChatomChat,
  channelId: string,
  me: string,
  unread: number,
): void {
  chat.store.upsertMembers(channelId, [
    {
      channel_id: channelId,
      member: { type: "user", id: me },
      role: "member",
      notifications: true,
      joined_at: "2026-06-30T10:00:00.000Z",
      left_at: null,
      muted_until: null,
      last_read_at: null,
      last_read_message_id: null,
    },
  ]);
  chat.store.applyMessageRead(channelId, me, null, unread);
}

describe("ChatLauncher", () => {
  it("is an accessible toggle and shows the unread badge only when closed", async () => {
    const wrapper = mount(ChatLauncher, {
      props: { open: false, unread: 3, controls: "dlg" },
    });

    const button = wrapper.find("button");
    expect(button.attributes("aria-haspopup")).toBe("dialog");
    expect(button.attributes("aria-expanded")).toBe("false");
    expect(button.attributes("aria-controls")).toBe("dlg");
    expect(button.attributes("aria-label")).toContain("3 unread");

    const badge = wrapper.find(".chatom-launcher__badge");
    expect(badge.exists()).toBe(true);
    expect(badge.text()).toBe("3");

    // Open → badge hidden, aria-expanded flips.
    await wrapper.setProps({ open: true });
    expect(wrapper.find("button").attributes("aria-expanded")).toBe("true");
    expect(wrapper.find(".chatom-launcher__badge").exists()).toBe(false);
  });

  it("caps the badge at 99+ and emits toggle on click", async () => {
    const wrapper = mount(ChatLauncher, { props: { unread: 250 } });
    expect(wrapper.find(".chatom-launcher__badge").text()).toBe("99+");

    await wrapper.find("button").trigger("click");
    expect(wrapper.emitted("toggle")).toHaveLength(1);
  });
});

describe("ChatomWidget — launcher opens/closes the window", () => {
  it("starts closed; clicking the launcher mounts the ChatWindow, clicking again closes it", async () => {
    const { fetch } = widgetFetch();
    const { chat } = makeChat(fetch, { userId: "u-me" });

    const wrapper = mount(ChatomWidget, { props: { chat } });
    await flush();
    await nextTick();

    // Closed → no dialog yet.
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);

    await wrapper.find(".chatom-launcher").trigger("click");
    await flush();
    await nextTick();
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
    expect(wrapper.emitted("toggle")?.at(-1)).toEqual([true]);

    // The list shows the channels.
    expect(wrapper.text()).toContain("Alpha");
    expect(wrapper.text()).toContain("Beta");

    await wrapper.find(".chatom-launcher").trigger("click");
    await nextTick();
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    expect(wrapper.emitted("toggle")?.at(-1)).toEqual([false]);
  });
});

describe("ChatomWidget — summary unread badge reflects the store", () => {
  it("sums unread across channels for the acting user and clears when the roster zeroes", async () => {
    const { fetch } = widgetFetch();
    const { chat } = makeChat(fetch, { userId: "u-me" });
    seedUnread(chat, "a", "u-me", 2);
    seedUnread(chat, "b", "u-me", 5);

    const wrapper = mount(ChatomWidget, { props: { chat } });
    await nextTick();

    // 2 + 5 = 7 across channels.
    expect(wrapper.find(".chatom-launcher__badge").text()).toBe("7");

    // Zeroing one roster (a read) drops the total live.
    seedUnread(chat, "a", "u-me", 0);
    await nextTick();
    expect(wrapper.find(".chatom-launcher__badge").text()).toBe("5");

    seedUnread(chat, "b", "u-me", 0);
    await nextTick();
    expect(wrapper.find(".chatom-launcher__badge").exists()).toBe(false);
  });
});

describe("ChatomWidget — channel navigation", () => {
  it("selecting a channel shows the ChannelView; Back returns to the list", async () => {
    const { fetch } = widgetFetch();
    const { chat } = makeChat(fetch, { userId: "u-me" });

    const wrapper = mount(ChatomWidget, { props: { chat } });
    await flush();
    await nextTick();

    await wrapper.find(".chatom-launcher").trigger("click");
    await flush();
    await nextTick();

    // In LIST mode there is no back button and no channel view.
    expect(wrapper.find(".chatom-channel-view").exists()).toBe(false);
    expect(wrapper.find('[aria-label="Back to conversations"]').exists()).toBe(
      false,
    );

    // Open the first channel.
    await wrapper.find(".chatom-channel-list__button").trigger("click");
    await flush();
    await nextTick();

    expect(wrapper.find(".chatom-channel-view").exists()).toBe(true);
    expect(wrapper.emitted("open-channel")).toBeTruthy();
    const back = wrapper.find('[aria-label="Back to conversations"]');
    expect(back.exists()).toBe(true);

    // Back → list again.
    await back.trigger("click");
    await nextTick();
    expect(wrapper.find(".chatom-channel-view").exists()).toBe(false);
    expect(wrapper.find(".chatom-channel-list").exists()).toBe(true);
  });
});

describe("ChatomWidget — Escape closes and restores focus to the launcher", () => {
  it("Esc inside the dialog closes it and focus returns to the launcher button", async () => {
    const { fetch } = widgetFetch();
    const { chat } = makeChat(fetch, { userId: "u-me" });

    // Attach to the document so focus is observable.
    const wrapper = mount(ChatomWidget, {
      props: { chat },
      attachTo: document.body,
    });
    await flush();
    await nextTick();

    const launcher = wrapper.find(".chatom-launcher")
      .element as HTMLButtonElement;
    await wrapper.find(".chatom-launcher").trigger("click");
    await flush();
    await nextTick();

    const dialog = wrapper.find('[role="dialog"]');
    expect(dialog.exists()).toBe(true);
    expect(dialog.attributes("aria-modal")).toBe("true");

    // Esc on the dialog closes it ...
    await dialog.trigger("keydown", { key: "Escape" });
    await nextTick();
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false);

    // ... and focus is returned to the launcher.
    expect(document.activeElement).toBe(launcher);

    wrapper.unmount();
  });
});

describe("ChatWindow — focus trap keeps Tab inside the dialog", () => {
  it("wrapping Tab off the last focusable returns to the first; the window is the dialog", async () => {
    const { fetch } = makeFetch([
      { json: channelPage([channelRecord("a", "Alpha")]) },
    ]);
    const { chat } = makeChat(fetch, { userId: "u-me" });

    const wrapper = mount(
      defineComponent({
        setup() {
          return () =>
            h(ChatProvider, { chat } as never, {
              default: () =>
                h(ChatWindow, {
                  open: true,
                  activeChannelId: null,
                  dialogId: "dlg",
                }),
            });
        },
      }),
      { attachTo: document.body },
    );
    await flush();
    await nextTick();

    const dialog = wrapper.find('[role="dialog"]');
    expect(dialog.exists()).toBe(true);
    const root = dialog.element as HTMLElement;

    // Collect the dialog's tabbable controls (close button, channel buttons, …).
    const focusables = Array.from(root.querySelectorAll<HTMLElement>("button"));
    expect(focusables.length).toBeGreaterThan(0);

    // Focus the last one, then Tab forward → the trap wraps to the first.
    const last = required(focusables[focusables.length - 1]);
    const first = required(focusables[0]);
    last.focus();
    expect(document.activeElement).toBe(last);

    document.dispatchEvent(
      new KeyboardEvent("keydown", { key: "Tab", bubbles: true }),
    );
    await nextTick();
    expect(document.activeElement).toBe(first);

    // Shift+Tab off the first wraps back to the last.
    first.focus();
    document.dispatchEvent(
      new KeyboardEvent("keydown", {
        key: "Tab",
        shiftKey: true,
        bubbles: true,
      }),
    );
    await nextTick();
    expect(document.activeElement).toBe(last);

    wrapper.unmount();
  });

  it("reads activeElement from ShadowRoot when mounted inside a shadow host", async () => {
    const host = document.createElement("div");
    const shadow = host.attachShadow({ mode: "open" });
    document.body.appendChild(host);
    const mountTarget = document.createElement("div");
    shadow.appendChild(mountTarget);

    const { fetch } = makeFetch([{ json: channelPage([channelRecord("a", "Alpha")]) }]);
    const { chat } = makeChat(fetch, { userId: "u-me" });

    const wrapper = mount(
      defineComponent({
        setup() {
          return () =>
            h(ChatProvider, { chat } as never, {
              default: () =>
                h(ChatWindow, {
                  open: true,
                  activeChannelId: null,
                  dialogId: "shadow-dlg",
                }),
            });
        },
      }),
      { attachTo: mountTarget },
    );
    await flush();
    await nextTick();

    const root = required(shadow.querySelector<HTMLElement>('[role="dialog"]'));
    const focusables = Array.from(root.querySelectorAll<HTMLElement>("button"));
    const first = required(focusables[0]);
    const last = required(focusables[focusables.length - 1]);
    last.focus();
    expect(shadow.activeElement).toBe(last);

    document.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", bubbles: true }));
    await nextTick();
    expect(shadow.activeElement).toBe(first);

    wrapper.unmount();
    host.remove();
  });
});

describe("ChatWindow — polite live region announces incoming messages", () => {
  it("a peer's new message updates the aria-live region; own sends do not", async () => {
    const { fetch } = makeFetch([
      {
        json: recovery([
          serverMessage({
            id: "m1",
            channel_id: "a",
            sender: { type: "user", id: "u-me" },
            body: "hi",
          }),
        ]),
      },
    ]);
    const { chat, transport } = makeChat(fetch, { userId: "u-me" });

    const wrapper = mount(
      defineComponent({
        setup() {
          return () =>
            h(ChatProvider, { chat } as never, {
              default: () =>
                h(ChatWindow, {
                  open: true,
                  activeChannelId: "a",
                  dialogId: "dlg",
                  nameFor: (id: string) => (id === "u-anna" ? "Anna" : id),
                }),
            });
        },
      }),
    );
    await flush();
    await nextTick();

    const live = wrapper.find('[aria-live="polite"]');
    expect(live.exists()).toBe(true);
    expect(live.text()).toBe("");

    // A peer's message arrives → the live region announces it by name.
    transport.emit(channelName("a"), "message.created", eventEnvelope("message.created", {
      id: "m2",
      channel_id: "a",
      sender: { type: "user", id: "u-anna" },
      type: "regular",
      body: "ping",
      chatomrevision: 1,
      chatomposition: 2,
    }));
    await nextTick();
    expect(live.text()).toContain("Anna");

    // The acting user's own message does NOT re-announce (no self-spam).
    void chat.channel("a").send("my reply");
    await flush();
    await nextTick();
    expect(live.text()).toContain("Anna");
  });
});

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
