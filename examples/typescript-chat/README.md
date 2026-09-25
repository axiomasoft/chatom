# TypeScript chat reference

Packed-install headless chat for `@chatom/client`. Tests under
`tests/Consumers/TypeScript/` own setup and assertions. This directory is the
readable consumer surface.

Until npm publication, install the candidate tarball from `npm pack`, not a
workspace, `file:` path into `clients/`, or `npm link`.

```sh
npm pack ./clients/client
npm install ./chatom-client-0.0.0.tgz
```

Documented root exports include `ChatomClient`, `ChatomChat`, `FakeTransport`,
and `createChatomClient`. CJS is advertised via `exports.require`.
