# Forum client reference

Packed-install headless forum add-on from `@axiomasoft/chatom-forum`, with
`@axiomasoft/chatom` as its peer. Tests own setup and assertions. Build the
packages and install both `pnpm pack` tarballs.

```sh
pnpm --filter @axiomasoft/chatom-forum... build
pnpm --filter @axiomasoft/chatom pack --pack-destination var/npm-pack
pnpm --filter @axiomasoft/chatom-forum pack --pack-destination var/npm-pack
npm install ./var/npm-pack/axiomasoft-chatom-1.0.0.tgz ./var/npm-pack/axiomasoft-chatom-forum-1.0.0.tgz
```

`@axiomasoft/chatom-forum` exports `ForumClient` and `createForumClient`. The
`@axiomasoft/chatom-forum/vue` entry is ESM-only and has an optional Vue peer.
Import `@axiomasoft/chatom-forum/vue/style.css` alongside the core Vue styles
when using the components.
