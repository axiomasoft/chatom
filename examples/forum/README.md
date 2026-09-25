# Forum client reference

Packed-install headless forum add-on for `@chatom/forum`. Tests own setup and
assertions. Install only the `npm pack` tarball together with `@chatom/client`.

```sh
npm pack ./clients/client
npm pack ./clients/forum
npm install ./chatom-client-0.0.0.tgz ./chatom-forum-0.0.0.tgz
```

Root exports include `ForumClient` and `createForumClient`. The `./vue` subpath
is ESM-only and optional.
