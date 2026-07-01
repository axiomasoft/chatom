import { expect, test } from "@playwright/test";
import { gotoEmbedded, lastMessage, messages } from "./helpers.js";

/**
 * Embedded layout (U4a/U4b) — the two-pane messenger the playground opens with.
 * Covers the flows verified by hand: channel list + seeded history, optimistic
 * own send, realtime incoming over the FakeTransport, the composer, the runtime
 * theme toggle, reaction toggle, and the component-override (custom avatar).
 */
test.describe("embedded messenger", () => {
  test.beforeEach(async ({ page }) => {
    await gotoEmbedded(page);
  });

  test("loads the channel list and the active channel's messages", async ({ page }) => {
    const channels = page.getByTestId("channel-list-item");
    // The mock seeds four channels.
    await expect(channels).toHaveCount(4);
    await expect(channels.first()).toContainText("Design crew");

    // The first channel auto-opens with its seeded history.
    await expect(messages(page).first()).toBeVisible();
    await expect(messages(page).first()).toContainText("token palette");
  });

  test("Send test appends an optimistic own message on the right", async ({ page }) => {
    const before = await messages(page).count();

    await page.getByTestId("pg-send-test").click();

    await expect(messages(page)).toHaveCount(before + 1);
    const newest = lastMessage(page);
    await expect(newest).toContainText("Test message #1");
    // Own messages align right via the `--own` modifier.
    await expect(newest).toHaveClass(/chatom-message--own/);
  });

  test("Simulate incoming appends a realtime message via FakeTransport", async ({ page }) => {
    const before = await messages(page).count();

    await page.getByTestId("pg-simulate-incoming").click();

    await expect(messages(page)).toHaveCount(before + 1);
    // An incoming (peer) message is NOT own → no right-align modifier.
    await expect(lastMessage(page)).not.toHaveClass(/chatom-message--own/);
  });

  test("composer: typing enables Send, submitting appends the message", async ({ page }) => {
    const input = page.getByTestId("composer-input");
    const send = page.getByTestId("composer-send");

    // Empty draft → Send disabled.
    await expect(send).toBeDisabled();

    const text = `Hello from e2e ${Date.now()}`;
    await input.fill(text);
    await expect(send).toBeEnabled();

    const before = await messages(page).count();
    await send.click();

    await expect(messages(page)).toHaveCount(before + 1);
    await expect(lastMessage(page)).toContainText(text);
    // Composer clears after a successful send.
    await expect(input).toHaveValue("");
  });

  test("composer: Enter submits without Shift", async ({ page }) => {
    const input = page.getByTestId("composer-input");
    const text = `Enter-sent ${Date.now()}`;

    const before = await messages(page).count();
    await input.fill(text);
    await input.press("Enter");

    await expect(messages(page)).toHaveCount(before + 1);
    await expect(lastMessage(page)).toContainText(text);
  });

  test("theme toggle flips the root data-chatom-theme attribute", async ({ page }) => {
    const root = page.getByTestId("pg-root");
    await expect(root).toHaveAttribute("data-chatom-theme", "light");

    await page.getByTestId("pg-toggle-theme").click();
    await expect(root).toHaveAttribute("data-chatom-theme", "dark");

    // And back, to prove it is a real toggle.
    await page.getByTestId("pg-toggle-theme").click();
    await expect(root).toHaveAttribute("data-chatom-theme", "light");
  });

  test("reactions: clicking a chip toggles the count and pressed state", async ({ page }) => {
    // The seeded "Design crew" history carries reactions (👍 ×2 etc.).
    const reaction = page.getByTestId("reaction").first();
    await expect(reaction).toBeVisible();

    const countOf = async (): Promise<number> =>
      Number((await reaction.locator(".chatom-reaction__count").innerText()).trim());

    const initial = await countOf();
    const pressedInitially = (await reaction.getAttribute("aria-pressed")) === "true";

    await reaction.click();

    // Toggling flips the pressed state and moves the count by exactly one.
    await expect(reaction).toHaveAttribute(
      "aria-pressed",
      String(!pressedInitially),
    );
    await expect
      .poll(countOf)
      .toBe(pressedInitially ? initial - 1 : initial + 1);
  });

  test("override avatars: the toolbar swaps in the custom brand avatar", async ({ page }) => {
    // Default avatars render as `.chatom-avatar`; none of the brand chips yet.
    await expect(page.locator(".chatom-avatar").first()).toBeVisible();
    await expect(page.locator(".brand-avatar")).toHaveCount(0);

    await page.getByTestId("pg-toggle-avatars").click();

    // The override registry replaces every Avatar with the square brand chip.
    await expect(page.locator(".brand-avatar").first()).toBeVisible();
    await expect(page.locator(".chatom-avatar")).toHaveCount(0);

    // Toggling back restores the default avatar component.
    await page.getByTestId("pg-toggle-avatars").click();
    await expect(page.locator(".brand-avatar")).toHaveCount(0);
    await expect(page.locator(".chatom-avatar").first()).toBeVisible();
  });
});
