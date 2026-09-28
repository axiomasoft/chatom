<script setup lang="ts">
/**
 * Playground-only RENDER-ONLY extension renderer for `chatom.map` (Slice 7c demo).
 *
 * NOT a published renderer and NOT a core change — it lives in the playground to
 * demonstrate the cheap INLINE render-only tier: a custom node kind can be added
 * with a tiny dependency-free renderer registered via `provideExtensions`, no core
 * change and no backend round-trip (unlike the stateful poll/counter).
 *
 * Renders a `chatom.map` node `{ lat, lng, zoom?, label? }` as a coordinate card:
 * a 📍 label + the lat/lng, an "open in maps" link (protocol-guarded EXACTLY like
 * `LinkNode`/`LinkCardRenderer` — http/https only) and, when present, a STATIC map
 * tile `<img>` (also url-guarded, lazy). Dependency-free: no live-map JS library.
 * Text interpolation only — no `v-html`.
 */
import { computed } from "vue";
import type { ChatomExtensionNode } from "@axiomasoft/chatom";

const props = defineProps<{
  /** The extension node (carries `ext`, `instanceId`, `data` snapshot, `fallbackText`). */
  node: ChatomExtensionNode;
  /** The RESOLVED instance data the walker passes (resolved over snapshot); else snapshot. */
  state?: Record<string, unknown> | undefined;
}>();

/** Allowlisted protocols — EXACTLY `LinkNode`'s `SAFE_PROTOCOL`. */
const SAFE_PROTOCOL = /^(https?:|mailto:)/i;

/** The effective payload: resolved state when present, else the node snapshot. */
const payload = computed<Record<string, unknown>>(
  () => props.state ?? props.node.attrs?.data ?? {},
);

/** A protocol-allowlisted, trimmed url, or `null` when unsafe/absent. */
function safeUrl(value: unknown): string | null {
  const raw = typeof value === "string" ? value.trim() : "";
  return SAFE_PROTOCOL.test(raw) ? raw : null;
}

/** A finite numeric coordinate, or `null`. */
function coord(value: unknown): number | null {
  return typeof value === "number" && Number.isFinite(value) ? value : null;
}

const lat = computed<number | null>(() => coord(payload.value.lat));
const lng = computed<number | null>(() => coord(payload.value.lng));

const label = computed<string | null>(() => {
  const value = payload.value.label;
  return typeof value === "string" && value.length > 0 ? value : null;
});

/** The fallbackText, shown when the coordinates cannot be resolved. */
const fallbackText = computed<string | null>(() => {
  const text = props.node.attrs?.fallbackText;
  return typeof text === "string" && text.length > 0 ? text : null;
});

/** Whether both coordinates resolved (the card can render). */
const hasCoords = computed<boolean>(() => lat.value !== null && lng.value !== null);

/** A human-readable coordinate string, e.g. "48.8584, 2.2945". */
const coordsLabel = computed<string>(() =>
  hasCoords.value ? `${lat.value}, ${lng.value}` : "",
);

/**
 * The "open in maps" link — an OpenStreetMap url built from the coordinates,
 * protocol-guarded (it is always https here, but we re-guard in depth so a hostile
 * override could never inject a `javascript:` href).
 */
const mapUrl = computed<string | null>(() => {
  if (!hasCoords.value) {
    return null;
  }
  const zoom = coord(payload.value.zoom) ?? 14;
  return safeUrl(
    `https://www.openstreetmap.org/?mlat=${lat.value}&mlon=${lng.value}#map=${zoom}/${lat.value}/${lng.value}`,
  );
});

/** An optional STATIC tile image url from `data.tileUrl`, protocol-guarded + lazy. */
const tileUrl = computed<string | null>(() => safeUrl(payload.value.tileUrl));
</script>

<template>
  <div
    v-if="hasCoords"
    class="chatom-map"
    :data-ext="node.attrs?.ext"
  >
    <img
      v-if="tileUrl"
      class="chatom-map__tile"
      :src="tileUrl"
      :alt="label ?? coordsLabel"
      loading="lazy"
    />
    <div class="chatom-map__body">
      <span class="chatom-map__label">📍 {{ label ?? "Location" }}</span>
      <span class="chatom-map__coords">{{ coordsLabel }}</span>
      <a
        v-if="mapUrl"
        class="chatom-map__link"
        :href="mapUrl"
        target="_blank"
        rel="noopener noreferrer"
        >Open in maps</a
      >
    </div>
  </div>

  <!-- No resolvable coordinates → degrade to fallbackText / neutral marker. -->
  <span
    v-else
    class="chatom-map chatom-map--missing"
    :data-ext="node.attrs?.ext"
    >{{ fallbackText ?? "📍 Location" }}</span
  >
</template>

<style>
.chatom-map {
  display: inline-flex;
  flex-direction: column;
  gap: var(--chatom-spacing-2, 0.5rem);
  padding: var(--chatom-spacing-2, 0.5rem);
  border: 1px solid var(--chatom-color-border, #ccc);
  border-radius: var(--chatom-radius-md, 8px);
  background: var(--chatom-color-surface, #fff);
  color: var(--chatom-color-text, #111);
  max-inline-size: 18rem;
}

.chatom-map__tile {
  inline-size: 100%;
  block-size: auto;
  border-radius: var(--chatom-radius-sm, 4px);
  object-fit: cover;
}

.chatom-map__body {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
}

.chatom-map__label {
  font-weight: var(--chatom-font-weight-semibold, 600);
}

.chatom-map__coords {
  color: var(--chatom-color-text-muted, #666);
  font-size: var(--chatom-font-size-sm, 0.875rem);
  font-variant-numeric: tabular-nums;
}

.chatom-map__link {
  align-self: flex-start;
  color: var(--chatom-color-primary, #2563eb);
  font-size: var(--chatom-font-size-sm, 0.875rem);
}
</style>
