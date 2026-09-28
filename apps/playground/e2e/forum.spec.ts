import { expect, test } from "@playwright/test";

/**
 * Forum demo (F3) — the mock-backed `@axiomasoft/chatom-forum/vue` UI, reached via the
 * top-level Chat ↔ Forum switch. Drives the flows verified by hand: the topic
 * feed (sort tabs, rows, solved/unread badges), opening a topic (posts, votes,
 * the accepted highlight, the inline poll), a reply, create-topic and search.
 * All against the in-memory `ForumClient` — no backend.
 *
 * Kept intentionally minimal: screenshots are driven separately.
 */
const POLL_TOPIC_ROW = "forum-topic-row-which-token-strategy";

test.describe("forum demo", () => {
  test.beforeEach(async ({ page }) => {
    await page.goto("/");
    await page.getByTestId("pg-demo-forum").click();
    await expect(page.getByTestId("forum-topic-list")).toBeVisible();
  });

  test("renders the topic feed with sort tabs and badges", async ({ page }) => {
    await expect(page.locator('[data-testid^="forum-sort-"]')).toHaveCount(4);
    await expect(
      page.locator('[data-testid^="forum-topic-row-"]'),
    ).toHaveCount(6);
    // The seed carries solved + unread variety.
    await expect(
      page.getByTestId("forum-badge-solved").first(),
    ).toBeVisible();
    await expect(
      page.getByTestId("forum-badge-unread").first(),
    ).toBeVisible();
  });

  test("opens a topic showing posts, the accepted answer and the inline poll", async ({
    page,
  }) => {
    await page.getByTestId(POLL_TOPIC_ROW).click();
    await expect(page.getByTestId("forum-topic-view")).toBeVisible();
    await expect(page.getByTestId("forum-topic-title")).toContainText(
      "token strategy",
    );
    // The topic is solved → the accepted-answer badge is on one post.
    await expect(page.getByTestId("forum-topic-solved")).toBeVisible();
    await expect(page.getByTestId("forum-accepted-badge")).toBeVisible();
    // The accepted answer carries a real, votable @axiomasoft/chatom-poll/vue renderer.
    await expect(page.getByTestId("poll-option-css-vars")).toBeVisible();
    await expect(page.getByTestId("poll-total")).toContainText("votes");
    // The poll options are interactive (not disabled).
    await expect(page.getByTestId("poll-option-css-vars")).toBeEnabled();
  });

  test("casts an optimistic vote that moves the score", async ({ page }) => {
    await page.getByTestId(POLL_TOPIC_ROW).click();
    await expect(page.getByTestId("forum-topic-view")).toBeVisible();
    const firstPost = page.locator('[data-testid^="forum-post-"]').first();
    const testid = await firstPost.getAttribute("data-testid");
    const id = testid!.replace("forum-post-", "");
    const score = page.getByTestId(`forum-score-${id}`);
    const before = Number((await score.textContent())!.trim());
    await page.getByTestId(`forum-vote-up-${id}`).click();
    await expect(score).toHaveText(String(before + 1));
  });

  test("posts a reply", async ({ page }) => {
    await page.getByTestId(POLL_TOPIC_ROW).click();
    await expect(page.getByTestId("forum-topic-view")).toBeVisible();
    // Wait for the seeded thread to settle (4 posts) before capturing the count,
    // so the reply assertion is not racing the async topic load.
    const posts = page.locator('[data-testid^="forum-post-"]');
    await expect(posts).toHaveCount(4);
    await page.getByTestId("forum-reply-input").fill("Thanks — that helps!");
    await page.getByTestId("forum-reply-submit").click();
    await expect(posts).toHaveCount(5);
  });

  test("creates a topic and opens it", async ({ page }) => {
    await page.getByTestId("forum-composer-title").fill("A brand new topic");
    await page.getByTestId("forum-composer-body").fill("With some body text.");
    await page.getByTestId("forum-composer-submit").click();
    await expect(page.getByTestId("forum-topic-view")).toBeVisible();
    await expect(page.getByTestId("forum-topic-title")).toContainText(
      "A brand new topic",
    );
  });

  test("searches topics", async ({ page }) => {
    await page.getByTestId("forum-search-input").fill("flicker");
    await page.getByTestId("forum-search-submit").click();
    await expect(
      page.locator('[data-testid^="forum-search-result-"]'),
    ).toHaveCount(1);
  });

  test("does not break the chat demo", async ({ page }) => {
    await page.getByTestId("pg-demo-chat").click();
    await expect(page.getByTestId("pg-embedded")).toBeVisible();
    await expect(page.getByTestId("message").first()).toBeVisible();
  });
});
