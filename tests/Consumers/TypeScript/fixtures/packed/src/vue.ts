// Packed consumer of one subpath set of @axiomasoft/chatom: type-checked and bundled against the npm tarball.
import { ChatomPlugin, createChatom } from '@axiomasoft/chatom/vue';
import '@axiomasoft/chatom/vue/style.css';
import '@axiomasoft/chatom/vue/theme.css';

export const used = [ChatomPlugin, createChatom];
