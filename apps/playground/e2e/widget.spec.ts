import { expect, test } from "@playwright/test";
import { dialog, launcher, selectLayout } from "./helpers.js";

/**
 * Widget layout (U4c) — the floating launcher over a host page. Covers the flows
 * a human checks by hand: the summary unread badge, open → channel list →
 * channel → Back, Esc-to-close with focus returned to the launcher, and the
 * Tab focus-trap inside the dialog.
 */
test.describe("widget launcher + dialog", () => {
  test.beforeEach(async ({ page }) => {
    await page.goto("/");
    await selectLayout(page, "widget");
    await expect(launcher(page)).toBeVisible();
  });

  test("shows the floating launcher with a summary unread badge", async ({ page }) => {
    const badge = page.getByTestId("widget-launcher-badge");
    await expect(badge).toBeVisible();
    // Seeded unread: 2 (Design crew) + 5 (Release ops) = 7 across channels.
    await expect(badge).toHaveText("7");

    // The dialog is not in the DOM until the launcher is opened.
    await expect(dialog(page)).toHaveCount(0);
  });

  test("opens the dialog with the channel list, selects a channel and goes back", async ({ page }) => {
    await launcher(page).click();

    const widget = dialog(page);
    await expect(widget).toBeVisible();
    await expect(launcher(page)).toHaveAttribute("aria-expanded", "true");

    // LIST mode: the channel rail is shown, no Back button yet.
    const channels = widget.getByTestId("channel-list-item");
    await expect(channels).toHaveCount(4);
    await expect(page.getByTestId("widget-back")).toHaveCount(0);

    // Pick a channel → CHANNEL mode: messages + a Back button appear.
    await channels.first().click();
    await expect(widget.getByTestId("message").first()).toBeVisible();
    const back = page.getByTestId("widget-back");
    await expect(back).toBeVisible();

    // Back → returns to the channel list.
    await back.click();
    await expect(widget.getByTestId("channel-list-item")).toHaveCount(4);
    await expect(page.getByTestId("widget-back")).toHaveCount(0);
  });

  test("Esc closes the dialog and returns focus to the launcher", async ({ page }) => {
    await launcher(page).click();
    await expect(dialog(page)).toBeVisible();

    await page.keyboard.press("Escape");

    await expect(dialog(page)).toHaveCount(0);
    await expect(launcher(page)).toHaveAttribute("aria-expanded", "false");
    // Focus is restored to the launcher (a11y: no focus stranded on <body>).
    await expect(launcher(page)).toBeFocused();
  });

  test("Tab keeps focus trapped inside the dialog", async ({ page }) => {
    await launcher(page).click();
    const widget = dialog(page);
    await expect(widget).toBeVisible();

    // Cycle through several tab stops; focus must stay within the dialog subtree.
    for (let i = 0; i < 6; i += 1) {
      await page.keyboard.press("Tab");
      const trapped = await widget.evaluate((el) =>
        el.contains(document.activeElement),
      );
      expect(trapped).toBe(true);
    }
  });
});
