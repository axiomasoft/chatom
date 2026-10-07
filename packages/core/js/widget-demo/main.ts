/**
 * `@axiomasoft/chatom/widget` demo driver (plan §5.2). Pure DOM, no framework on the host.
 *
 * It imports the widget entry (which registers `<chatom-widget>`) and configures
 * an element via the JS API against the in-memory mock — proving the Web
 * Component works end-to-end with no backend and no Vue on the page.
 *
 * The host page (index.html) deliberately ships hostile global CSS
 * (`* { font-family: serif !important }`, colour/box-shadow resets …). Because
 * the widget lives in a Shadow DOM, none of it reaches the chat — that is the
 * isolation proof the demo exists to show.
 */
import "../widget/index.js"; // side effect: defines <chatom-widget>
import type { ChatomChat } from "@axiomasoft/chatom";
import type { ChatomWidgetElement } from "../widget/index.js";
import {
  ME,
  avatarFor,
  createWidgetMock,
  nameFor,
} from "./mock.js";

const mock = createWidgetMock();

const el = document.querySelector<ChatomWidgetElement>("#widget chatom-widget");
if (el === null) {
  throw new Error("demo: <chatom-widget> not found");
}

// Configure via the JS API: inject the mock fetch + transport, set the actor
// and the display-name / avatar resolvers. No `base-url` attribute is needed —
// we set it here (the mock fetch ignores the origin, only the path matters).
el.configure({
  baseUrl: "https://demo.local/api/v1/chatom",
  actorId: ME,
  fetch: mock.fetch,
  transport: mock.transport,
  nameFor,
  avatarFor,
  title: "Messages",
});

// When the widget builds its chat, preload the seed rosters so unread badges
// render before any channel is opened.
el.addEventListener("chatom:chat-ready", (event) => {
  const chat = (event as CustomEvent<{ chat: ChatomChat }>).detail.chat;
  for (const { channelId, members, unreadCount } of mock.rosters()) {
    chat.store.upsertMembers(
      channelId,
      members,
    );
    chat.store.applyMessageRead(channelId, ME, undefined, unreadCount);
  }
});

// ---- demo controls (host-page chrome, not part of the widget) --------------

const variantSelect = document.querySelector<HTMLSelectElement>("#variant");
variantSelect?.addEventListener("change", () => {
  el.setAttribute("variant", variantSelect.value);
});

const themeButton = document.querySelector<HTMLButtonElement>("#theme");
let dark = false;
themeButton?.addEventListener("click", () => {
  dark = !dark;
  el.setAttribute("theme", dark ? "dark" : "light");
  themeButton.textContent = dark ? "Light theme" : "Dark theme";
});

const simulateButton = document.querySelector<HTMLButtonElement>("#simulate");
simulateButton?.addEventListener("click", () => {
  mock.simulateIncoming();
});
