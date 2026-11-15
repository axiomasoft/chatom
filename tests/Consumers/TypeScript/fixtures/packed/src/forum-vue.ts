// Packed consumer of one subpath set of @axiomasoft/chatom: type-checked and bundled against the npm tarball.
import { ForumPlugin, useForumClient } from '@axiomasoft/chatom-forum/vue';
import '@axiomasoft/chatom-forum/vue/style.css';

export const used = [ForumPlugin, useForumClient];
