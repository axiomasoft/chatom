/**
 * `@axiomasoft/chatom-attachments` — the headless upload client of the attachments module.
 *
 * It builds on the transport of a {@link ChatomClient}, so base URL, auth, headers, the injected
 * `fetch` and the default space are shared with the rest of the SDK.
 *
 * @example
 *   import { ChatomClient } from "@axiomasoft/chatom";
 *   import { createAttachmentsClient } from "@axiomasoft/chatom-attachments";
 *   const files = createAttachmentsClient(new ChatomClient({ baseUrl }));
 *   const attachment = await files.upload(channelId, file);
 */

import type { Attachment, ChannelId, ChatomClient } from "@axiomasoft/chatom";

/** Options for {@link AttachmentsClient.upload}. */
export interface UploadAttachmentOptions {
  space?: string;
  signal?: AbortSignal;
  /** Optional explicit filename for the multipart part. */
  filename?: string;
}

/** The attachments REST surface. */
export interface AttachmentsClient {
  /**
   * `POST channels/{id}/attachments` — multipart upload (`201`). Pass a `Blob`
   * (browser/Node 18+ `File`) and reference the returned shape in `attachments[]`
   * when sending a message.
   */
  upload(channelId: ChannelId, file: Blob, options?: UploadAttachmentOptions): Promise<Attachment>;
}

/** Build the attachments client over the transport of `client`. */
export function createAttachmentsClient(client: ChatomClient): AttachmentsClient {
  const { http, space } = client.context;
  return {
    async upload(channelId, file, options = {}) {
      const form = new FormData();
      if (options.filename !== undefined) {
        form.append("file", file, options.filename);
      } else {
        form.append("file", file);
      }

      const result: unknown = await http.request("POST", `/channels/${encodeURIComponent(channelId)}/attachments`, {
        form,
        query: { space: space(options.space) },
        ...(options.signal !== undefined ? { signal: options.signal } : {}),
      });
      // The API wraps a resource in `{ data }`.
      return (result !== null && typeof result === "object" && "data" in result ? result.data : result) as Attachment;
    },
  };
}
