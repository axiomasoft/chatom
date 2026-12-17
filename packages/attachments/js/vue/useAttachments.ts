/**
 * `useAttachments` — the composer's attachment staging
 * area for one channel.
 *
 * Files chosen in the composer are uploaded immediately (`POST
 * channels/{id}/attachments` via `createAttachmentsClient`) and STAGED here as
 * `MessageAttachmentInput`s; the composer then folds the staged list into the
 * next `send({ body, attachments })` and clears it. A local object-URL preview is
 * kept per staged item so the composer can show a thumbnail before send (and is
 * revoked when the item is removed / cleared).
 *
 * Upload errors surface on `error`; `uploading` flips while any upload is in
 * flight. The actual multipart call lives in `@axiomasoft/chatom-attachments`; this is the
 * reactive Vue surface over it.
 */

import {
  computed,
  inject,
  onScopeDispose,
  readonly,
  shallowRef,
  toValue,
  watch,
  type ComputedRef,
  type MaybeRefOrGetter,
  type Ref,
} from "vue";
import type {
  ChannelId,
  MessageAttachmentInput,
} from "@axiomasoft/chatom";
import { createAttachmentsClient } from "@axiomasoft/chatom-attachments";
import { useChatom } from "@axiomasoft/chatom/vue";

/** A staged attachment: the wire input plus a local preview url + display name. */
export interface StagedAttachment {
  /** The already-uploaded reference to fold into the send body. */
  input: MessageAttachmentInput;
  /** A local `blob:` url for an instant preview (revoked on remove/clear). */
  previewUrl: string;
  /** Display name (the original filename). */
  name: string;
}

/** What {@link useAttachments} returns. */
export interface UseAttachments {
  /** The staged, uploaded attachments waiting to be sent (reactive). */
  staged: Readonly<Ref<readonly StagedAttachment[]>>;
  /** True while one or more uploads are in flight. */
  uploading: Readonly<Ref<boolean>>;
  /** The last upload error, if any. */
  error: Readonly<Ref<unknown>>;
  /** True when there is at least one staged attachment. */
  hasStaged: Readonly<Ref<boolean>>;
  /** Upload a file and stage it. Resolves once it is staged (or rejects). */
  upload: (file: File) => Promise<void>;
  /** Remove one staged attachment (revoking its preview url). */
  remove: (index: number) => void;
  /** Drop all staged attachments (after a successful send), revoking previews. */
  clear: () => void;
}

interface UploadedFile {
  readonly input: MessageAttachmentInput;
  readonly source: Blob;
  readonly name: string;
}

const attachmentsKey = Symbol("chatom.composer.attachments");
// Shared with core through Vue context, including consumers on a core version without managed staging.
interface ComposerStagingScope {
  readonly signal: AbortSignal;
  readonly space: string | undefined;
  resource<T>(key: symbol, create: () => T): T;
  release(key: symbol, resource: unknown): void;
}

function createStaging(scope?: ComposerStagingScope) {
  const files = shallowRef<readonly UploadedFile[]>([]);
  const pending = shallowRef(0);
  const error = shallowRef<unknown>(null);
  const revoked = shallowRef(scope?.signal.aborted ?? false);
  let generation = 0;
  let mounts = 0;

  function clear(): void {
    generation += 1;
    pending.value = 0;
    error.value = null;
    files.value = [];
  }

  function collect(): void {
    if (mounts || pending.value || files.value.length) return;
    scope?.signal.removeEventListener("abort", revoke);
    scope?.release(attachmentsKey, staging);
  }

  function revoke(): void {
    revoked.value = true;
    clear();
    scope?.release(attachmentsKey, staging);
  }

  const staging = {
    files, pending, error, revoked, clear, collect,
    get generation() { return generation; },
    attach() {
      mounts += 1;
      scope?.signal.addEventListener("abort", revoke, { once: true });
    },
    detach: () => {
      mounts -= 1;
      if (!scope) clear();
      collect();
    },
  };
  return staging;
}

export function useAttachments(channelId: MaybeRefOrGetter<ChannelId>): UseAttachments {
  const { staged, uploading, error, hasStaged, upload, remove, clear } = useComposerAttachments(channelId);
  return { staged: readonly(staged) as UseAttachments["staged"], uploading, error, hasStaged, upload, remove, clear };
}

export function useComposerAttachments(channelId: MaybeRefOrGetter<ChannelId>) {
  const files = createAttachmentsClient(useChatom().client);
  const context = inject<ComputedRef<ComposerStagingScope | undefined> | undefined>(Symbol.for("chatom.composer.staging.v1"), undefined);
  const source = shallowRef(createStaging());
  const staged = shallowRef<readonly StagedAttachment[]>([]);
  let disposed = false;

  watch(() => [toValue(channelId), context?.value] as const, ([, scope], _, onCleanup) => {
    const staging = scope?.resource(attachmentsKey, () => createStaging(scope)) ?? createStaging();
    staging.attach();
    source.value = staging;
    onCleanup(staging.detach);
  }, { immediate: true, flush: "sync" });

  watch(() => source.value.files.value, (current) => {
    // Preview URLs belong to this mount. Keep URLs for items still displayed.
    const previous = new Map(staged.value.map((preview) => [preview.input, preview]));
    staged.value = current.map((item) => {
      const existing = previous.get(item.input);
      if (existing) {
        previous.delete(item.input);
        return existing;
      }
      return { input: item.input, previewUrl: URL.createObjectURL(item.source), name: item.name };
    });
    for (const preview of previous.values()) URL.revokeObjectURL(preview.previewUrl);
    // onScopeDispose below owns the URLs when the renderer unmounts.
  }, { immediate: true, flush: "sync" });

  onScopeDispose(() => {
    disposed = true;
    for (const preview of staged.value) URL.revokeObjectURL(preview.previewUrl);
    staged.value = [];
  });

  async function upload(file: File): Promise<void> {
    const scope = context?.value;
    if (disposed || scope?.signal.aborted) return;
    const staging = source.value;
    const generation = staging.generation;
    const channel = toValue(channelId);
    const active = () => staging.generation === generation && !scope?.signal.aborted;
    staging.pending.value += 1;
    staging.error.value = null;
    try {
      const attachment = await files.upload(channel, file, {
        filename: file.name,
        ...(scope ? { signal: scope.signal } : {}),
        ...(scope?.space !== undefined ? { space: scope.space } : {}),
      });
      if (!active()) return;
      const input: MessageAttachmentInput = {
        type: attachment.type,
        url: attachment.url,
        size_bytes: attachment.size_bytes,
        name: attachment.name ?? file.name,
        ...(attachment.meta !== null ? { meta: attachment.meta } : {}),
      };
      staging.files.value = [...staging.files.value, { input, source: file, name: file.name }];
    } catch (error: unknown) {
      if (!active()) return;
      staging.error.value = error;
      throw error;
    } finally {
      if (active()) {
        staging.pending.value -= 1;
        staging.collect();
      }
    }
  }

  async function uploadChosen(files: File[]): Promise<void> {
    if (context?.value) {
      await Promise.allSettled(files.map(upload));
      return;
    }
    for (const file of files) {
      try {
        await upload(file);
      } catch {
        // Keep processing the remaining files.
      }
    }
  }

  function clearCaptured(captured: readonly MessageAttachmentInput[]): void {
    const selected = new Set(captured);
    source.value.files.value = source.value.files.value.filter((file) => !selected.has(file.input));
  }

  return {
    staged: computed(() => staged.value),
    uploading: computed(() => source.value.pending.value > 0),
    revoked: computed(() => source.value.revoked.value),
    error: computed(() => source.value.error.value),
    hasStaged: computed(() => staged.value.length > 0),
    upload,
    remove: (index: number) => {
      source.value.files.value = source.value.files.value.filter((_, position) => position !== index);
    },
    clear: () => { source.value.clear(); },
    clearCaptured,
    uploadChosen,
  };
}
