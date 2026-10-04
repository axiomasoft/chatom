import type { MarkTopicReadInput } from "../types.js";

const validInputs: MarkTopicReadInput[] = [
  { post_number: 0 },
  { message_id: "m1" },
  { post_number: 1, message_id: "m1" },
];
// @ts-expect-error At least one read watermark is required by anyOf.
const emptyRead: MarkTopicReadInput = {};
// @ts-expect-error No watermark is present; arbitrary keys do not satisfy anyOf.
const unknownRead: MarkTopicReadInput = { unrecognized: "m1" };
// @ts-expect-error A valid watermark still cannot add an undeclared key.
const extraRead: MarkTopicReadInput = { post_number: 1, unrecognized: "m1" };

export { validInputs, emptyRead, unknownRead, extraRead };
