import type { Locator, Page } from "@playwright/test";
import { expect } from "@playwright/test";

/**
 * Shared locators/helpers for the playground specs. Everything is anchored on the
 * `data-testid` hooks added in U4d (or stable ARIA roles) so the specs survive a
 * restyle. No business terms — the playground is a neutral chat demo.
 */

/** The playground topbar layout switch (Embedded / Widget / Drawer). */
export async function selectLayout(
  page: Page,
  layout: "embedded" | "widget" | "drawer",
): Promise<void> {
  await page.getByTestId(`pg-layout-${layout}`).click();
}

/** All visible message rows in the active conversation. */
export function messages(page: Page): Locator {
  return page.getByTestId("message");
}

/** The newest (last) message row. */
export function lastMessage(page: Page): Locator {
  return messages(page).last();
}

/**
 * Open the playground in embedded mode and wait for the seeded conversation to
 * paint (the first channel is auto-opened on mount).
 */
export async function gotoEmbedded(page: Page): Promise<void> {
  await page.goto("/");
  // App mounts in embedded mode and auto-opens the first channel.
  await expect(page.getByTestId("pg-embedded")).toBeVisible();
  await expect(messages(page).first()).toBeVisible();
}

/** The floating widget launcher button. */
export function launcher(page: Page): Locator {
  return page.getByTestId("widget-launcher");
}

/** The widget dialog (role=dialog), present only while the window is open. */
export function dialog(page: Page): Locator {
  return page.getByRole("dialog");
}
