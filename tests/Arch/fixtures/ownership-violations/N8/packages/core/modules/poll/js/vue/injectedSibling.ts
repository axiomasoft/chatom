// N8: a module UI reaches into a sibling module's sources.
import { createForumClient } from "../../../forum/js/core/index";

export const injected = createForumClient;
