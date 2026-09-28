# Forum client reference

Packed-install headless forum add-on for `@axiomasoft/chatom-forum`. Tests own setup and
assertions. Install only the `pnpm pack` tarball together with `@axiomasoft/chatom`.

```sh
pnpm --filter @axiomasoft/chatom pack --pack-destination var/npm-pack
pnpm --filter @axiomasoft/chatom-forum pack --pack-destination var/npm-pack
npm install ./var/npm-pack/axiomasoft-chatom-1.0.0-rc.1.tgz ./var/npm-pack/axiomasoft-chatom-forum-1.0.0-rc.1.tgz
```

Root exports include `ForumClient` and `createForumClient`. The `./vue` subpath
is ESM-only and optional.
