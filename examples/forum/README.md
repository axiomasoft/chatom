# Forum client reference

Packed-install headless forum add-on, the `@axiomasoft/chatom/forum` subpath of
`@axiomasoft/chatom`. Tests own setup and assertions. Install only the `pnpm pack`
tarball of `@axiomasoft/chatom`.

```sh
pnpm --filter @axiomasoft/chatom pack --pack-destination var/npm-pack
npm install ./var/npm-pack/axiomasoft-chatom-1.0.0-rc.1.tgz
```

`@axiomasoft/chatom/forum` exports `ForumClient` and `createForumClient`. The
`@axiomasoft/chatom/forum/vue` subpath is ESM-only and optional.
