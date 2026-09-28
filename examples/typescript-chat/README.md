# TypeScript chat reference

Packed-install headless chat for `@axiomasoft/chatom`. Tests under
`tests/Consumers/TypeScript/` own setup and assertions. This directory is the
readable consumer surface.

Until npm publication, install the candidate tarball from `pnpm pack`, not a
workspace, `file:` path into `packages/*/js`, or `npm link`.

```sh
pnpm --filter @axiomasoft/chatom pack --pack-destination var/npm-pack
npm install ./var/npm-pack/axiomasoft-chatom-1.0.0-rc.1.tgz
```

Documented root exports include `ChatomClient`, `ChatomChat`, `FakeTransport`,
and `createChatomClient`. All JavaScript exports are ESM-only.
