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
  onScopeDispose,
  readonly,
  ref,
  toValue,
  watch,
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

/** Best-effort attachment type from a file's MIME type. */


export function useAttachments(
  channelId: MaybeRefOrGetter<ChannelId>,
): UseAttachments {
  const files = createAttachmentsClient(useChatom().client);

  const staged = ref<StagedAttachment[]>([]);
  const uploading = ref(false);
  const error = ref<unknown>(null);
  let generation = 0;
  let activeUploads = 0;
  let disposed = false;

  async function upload(file: File): Promise<void> {
    if (disposed) return;
    const current = generation;
    activeUploads += 1;
    uploading.value = true;
    error.value = null;
    const channel = toValue(channelId);
    const previewUrl = URL.createObjectURL(file);
    try {
      const attachment = await files.upload(
        channel,
        file,
        { filename: file.name },
      );
      if (generation !== current || toValue(channelId) !== channel) {
        URL.revokeObjectURL(previewUrl);
        return;
      }
      const input: MessageAttachmentInput = {
        type: attachment.type,
        url: attachment.url,
        size_bytes: attachment.size_bytes,
        name: attachment.name ?? file.name,
        ...(attachment.meta !== null
          ? { meta: attachment.meta }
          : {}),
      };
      staged.value = [
        ...staged.value,
        { input, previewUrl, name: file.name },
      ];
    } catch (err: unknown) {
      URL.revokeObjectURL(previewUrl);
      if (generation !== current) return;
      error.value = err;
      throw err;
    } finally {
      if (generation === current) {
        activeUploads -= 1;
        uploading.value = activeUploads > 0;
      }
    }
  }

  function remove(index: number): void {
    const item = staged.value[index];
    if (!item) {
      return;
    }
    URL.revokeObjectURL(item.previewUrl);
    staged.value = staged.value.filter((_, i) => i !== index);
  }

  function clear(): void {
    generation += 1;
    activeUploads = 0;
    uploading.value = false;
    error.value = null;
    for (const item of staged.value) {
      URL.revokeObjectURL(item.previewUrl);
    }
    staged.value = [];
  }

  watch(() => toValue(channelId), (next, previous) => {
    if (next !== previous) {
      clear();
    }
  }, { flush: "sync" });
  onScopeDispose(() => { disposed = true; clear(); });

  return {
    staged: readonly(staged) as Readonly<Ref<readonly StagedAttachment[]>>,
    uploading: readonly(uploading),
    error: readonly(error),
    hasStaged: computed(() => staged.value.length > 0),
    upload,
    remove,
    clear,
  };
}
