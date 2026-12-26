<script setup lang="ts">
/**
 * `ChatLauncher` — the floating bubble that opens/closes
 * the widget window (the VK/Intercom/Crisp pattern).
 *
 * A11y: it is a real `<button aria-haspopup="dialog" aria-expanded>` so screen
 * readers announce that it opens a dialog and whether it is open; Enter/Space
 * activate it natively. The summary unread badge carries an `aria-label` with a
 * spoken count and is otherwise `aria-hidden` to avoid double-announcing.
 *
 * Position is a prop (`corner`) defaulting to bottom-right; the host can anchor
 * it to any corner. The button exposes its element through `defineExpose` so the
 * widget can restore focus to it when the dialog closes.
 *
 * Styling is token-driven via `chatom-launcher*` classes in `theme/chatom.css`.
 */
import { computed, ref } from "vue";
import { useI18n } from "../keys.js";

type Corner = "bottom-right" | "bottom-left" | "top-right" | "top-left";

const props = withDefaults(
  defineProps<{
    /** Whether the window this launcher controls is open. */
    open?: boolean | undefined;
    /** Summary unread count shown in the badge (0 → no badge). */
    unread?: number | undefined;
    /** Which viewport corner the bubble docks to. */
    corner?: Corner | undefined;
    /** Accessible label (overridable for i18n). */
    label?: string | undefined;
    /** Id of the dialog this launcher controls (for `aria-controls`). */
    controls?: string | undefined;
  }>(),
  {
    open: false,
    unread: 0,
    corner: "bottom-right",
    label: undefined,
    controls: undefined,
  },
);

const emit = defineEmits</** Fired when the user activates the launcher (toggle intent). */
(event: "toggle") => void>();

const { t } = useI18n();
const buttonRef = ref<HTMLButtonElement | null>(null);

const hasUnread = computed(() => props.unread > 0);
// Cap the printed badge at 99+ so a runaway count never breaks the bubble.
const badgeText = computed(() =>
  props.unread > 99 ? "99+" : String(props.unread),
);
const resolvedLabel = computed(() => props.label ?? t("openChat", "Open chat"));
const ariaLabel = computed(() =>
  hasUnread.value
    ? `${resolvedLabel.value} (${String(props.unread)} ${t("unread", "unread")})`
    : resolvedLabel.value,
);

/** Expose the button element so the widget can return focus to it on close. */
defineExpose({ el: buttonRef });
</script>

<template>
  <button
    ref="buttonRef"
    type="button"
    part="launcher"
    class="chatom-launcher"
    data-testid="widget-launcher"
    :class="[`chatom-launcher--${corner}`, { 'chatom-launcher--open': open }]"
    :aria-label="ariaLabel"
    aria-haspopup="dialog"
    :aria-expanded="open"
    :aria-controls="controls"
    @click="emit('toggle')"
  >
    <span
      class="chatom-launcher__icon"
      aria-hidden="true"
    >
      <slot name="icon">
        <!-- Default chat glyph; consumers can replace via the `icon` slot. -->
        <svg
          v-if="!open"
          viewBox="0 0 24 24"
          width="26"
          height="26"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M21 11.5a8.38 8.38 0 0 1-8.5 8.5 8.5 8.5 0 0 1-3.6-.8L3 21l1.9-5.1A8.38 8.38 0 0 1 4 11.5 8.5 8.5 0 0 1 12.5 3 8.38 8.38 0 0 1 21 11.5Z" />
        </svg>
        <svg
          v-else
          viewBox="0 0 24 24"
          width="24"
          height="24"
          fill="none"
          stroke="currentColor"
          stroke-width="2.4"
          stroke-linecap="round"
          stroke-linejoin="round"
        >
          <path d="M6 6l12 12M18 6 6 18" />
        </svg>
      </slot>
    </span>

    <span
      v-if="hasUnread && !open"
      class="chatom-launcher__badge chatom-badge"
      data-testid="widget-launcher-badge"
      :aria-label="`${unread} ${t('unread', 'unread')}`"
    >
      {{ badgeText }}
    </span>
  </button>
</template>
