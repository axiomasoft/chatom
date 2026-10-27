# Forum client reference

PHP hosts can read without HTTP, Eloquent or internal types. The [ForumBoard](php/ForumBoard.php) example takes
`ForumTopicReader`, `ForumFeedReader` and `ForumSearch` from the container and returns immutable views in `Page`.
Pass the configured Forum `SpaceId` and the exact viewer `ActorRef`; unknown/inaccessible topics both return null.
The same contracts can be supplied by small host test doubles; the package contract test exercises both implementations.

Feed supports `Hot`, `Top`, `Latest`, `New`; search supports `Recent` and `Relevance`. Unknown category/tag slugs give
an empty page. Port limits are strictly 1..min(100, configured maximum), default 20; invalid criteria throw
`InvalidArgumentException`. Cursors bind viewer, storage, endpoint, filters and sort, so preserve all criteria when
continuing. Invalid cursors use the same validation failure as HTTP; insufficient legacy scopes report
`CURSOR_SCOPE_UPGRADE` with restart guidance. Signed payloads are readable, with integrity rather than encryption.

PostgreSQL relevance returns only the requested best N hits with `nextCursor=null`, even when more matches exist;
it rejects any continuation cursor (`invalid_cursor`). Increase the limit up to the configured maximum or switch
to `Recent` for full traversal. Other databases fall back to cursor-paginated recent ordering for `Relevance`.
Results reflect current reads; concurrent ranking or membership changes do not provide a frozen traversal snapshot.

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
