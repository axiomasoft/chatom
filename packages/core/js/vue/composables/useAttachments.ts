/**
 * `useAttachments` (U4b, plan §3.3 / §2) — the composer's attachment staging
 * area for one channel.
 *
 * Files chosen in the composer are uploaded immediately (`POST
 * channels/{id}/attachments` via `client.attachments.upload`) and STAGED here as
 * `MessageAttachmentInput`s; the composer then folds the staged list into the
 * next `send({ body, attachments })` and clears it. A local object-URL preview is
 * kept per staged item so the composer can show a thumbnail before send (and is
 * revoked when the item is removed / cleared).
 *
 * Upload errors surface on `error`; `uploading` flips while any upload is in
 * flight. The actual multipart call lives in `@axiomasoft/chatom`; this is the
 * reactive Vue surface over it.
 */

import {
  computed,
  readonly,
  ref,
  toValue,
  type MaybeRefOrGetter,
  type Ref,
} from "vue";
import type {
  AttachmentType,
  ChannelId,
  MessageAttachmentInput,
} from "@axiomasoft/chatom";
import { useChatom } from "./useChatom.js";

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
  upload(file: File): Promise<void>;
  /** Remove one staged attachment (revoking its preview url). */
  remove(index: number): void;
  /** Drop all staged attachments (after a successful send), revoking previews. */
  clear(): void;
}

/** Best-effort attachment type from a file's MIME type. */
function typeOf(file: File): AttachmentType {
  const mime = file.type;
  if (mime.startsWith("image/")) {
    return "image";
  }
  if (mime.startsWith("video/")) {
    return "video";
  }
  if (mime.startsWith("audio/")) {
    return "voice";
  }
  return "document";
}

export function useAttachments(
  channelId: MaybeRefOrGetter<ChannelId>,
): UseAttachments {
  const chat = useChatom();

  const staged = ref<StagedAttachment[]>([]);
  const uploading = ref(false);
  const error = ref<unknown>(null);

  async function upload(file: File): Promise<void> {
    uploading.value = true;
    error.value = null;
    const previewUrl = URL.createObjectURL(file);
    try {
      const attachment = await chat.client.attachments.upload(
        toValue(channelId),
        file,
        { filename: file.name },
      );
      const input: MessageAttachmentInput = {
        type: attachment.type ?? typeOf(file),
        url: attachment.url,
        size_bytes: attachment.size_bytes,
        name: attachment.name ?? file.name,
        ...(attachment.meta !== null && attachment.meta !== undefined
          ? { meta: attachment.meta }
          : {}),
      };
      staged.value = [
        ...staged.value,
        { input, previewUrl, name: file.name },
      ];
    } catch (err: unknown) {
      URL.revokeObjectURL(previewUrl);
      error.value = err;
      throw err;
    } finally {
      uploading.value = false;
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
    for (const item of staged.value) {
      URL.revokeObjectURL(item.previewUrl);
    }
    staged.value = [];
  }

  return {
    staged: readonly(staged) as Readonly<Ref<readonly StagedAttachment[]>>,
    uploading: readonly(uploading),
    error: readonly(error) as Readonly<Ref<unknown>>,
    hasStaged: computed(() => staged.value.length > 0),
    upload,
    remove,
    clear,
  };
}
