# pplx-14 — perplexity search, 2026-09-26

**Query:** Designing an npm plugin package that ships headless TypeScript core plus Vue and React adapters via subpath exports (e.g. @scope/voice, @scope/voice/vue, @scope/voice/react) with optional peer dependencies (peerDependenciesMeta optional); renderer/plugin registry pattern for extending a host UI kit; validating with publint and arethetypeswrong; and excluding JS sources from the Composer dist via .gitattributes export-ignore in a mixed PHP+JS package

**Answer (verbatim):**

You’re describing a solid headless-core + framework-adapter package design. Keep the core importable without Vue or React installed, make each adapter a separate subpath with its own optional peer, and validate the packed artifact—not just the source tree—before publishing.

## Package layout

```
src/ core/ index.ts registry.ts types.ts vue/ index.ts react/ index.ts dist/ core/ vue/ react/
```
Keep the core free of framework imports. Adapters can depend on the core and the corresponding framework peer. This way, consumers who use only @scope/voice do not need Vue or React.

## Exports and peers

One possible ESM-only manifest:
```
{ "name": "@scope/voice", "type": "module", "files": ["dist"], "exports": { ".": { "types": "./dist/core/index.d.ts", "import": "./dist/core/index.js" }, "./vue": { "types": "./dist/vue/index.d.ts", "import": "./dist/vue/index.js" }, "./react": { "types": "./dist/react/index.d.ts", "import": "./dist/react/index.js" } }, "peerDependencies": { "vue": "^3.4.0", "react": "^18.0.0 || ^19.0.0" }, "peerDependenciesMeta": { "vue": { "optional": true }, "react": { "optional": true } } }
```
exports defines the supported public entry points and prevents consumers from relying on undeclared package subpaths. TypeScript uses those export mappings under modern resolution modes such as bundler, node16, and nodenext; put the types condition first.
Optional peers mean package managers need not install the framework when it is absent; they do not make an adapter usable without that framework. Document the install requirement for each adapter, and ensure the adapter build does not bundle the peer framework.
If you need CommonJS support, add explicit require targets and declarations with matching module formats (for example .cjs and .d.cts). Don’t point both ESM and CommonJS consumers at declarations whose module interpretation is ambiguous; publint documents how declaration extensions and the nearest type field affect that interpretation.

## Extensible renderer registry

A small registry can let the host UI kit provide renderers without making the core aware of Vue or React:
```
export interface VoiceRendererContext { state: VoiceState; actions: VoiceActions; } export type VoiceRenderer = (context: VoiceRendererContext) => unknown; export class RendererRegistry { private renderers = new Map<string, VoiceRenderer>(); register(name: string, renderer: VoiceRenderer): void { if (this.renderers.has(name)) { throw new Error(`Renderer already registered: ${name}`); } this.renderers.set(name, renderer); } get(name: string): VoiceRenderer | undefined { return this.renderers.get(name); } }
```
For a public API, consider making the renderer result generic or defining framework-neutral descriptors in the core. Vue and React adapters can then translate descriptors or invoke their framework-specific renderer functions. Keep registration lifecycle, duplicate-name behavior, and replacement policy explicit; otherwise plugins can silently overwrite each other.

## Validate what ships

Run the build first, then lint the package and check its types from the packed output:
```
{ "scripts": { "build": "tsup", "check:publint": "publint", "check:types": "attw --pack .", "prepublishOnly": "npm run build && npm run check:publint && npm run check:types" } }
```
publint checks package configuration and published entry points, and its documentation says to build first when the package has a build step. attw --pack . checks the packed package for TypeScript resolution problems; checking a tarball is also supported.
Also inspect the actual npm payload before release:
```
npm pack --dry-run
```
Pay particular attention to whether every export target and declaration file appears in the tarball. exports paths must start with ./, and any path listed there needs to exist in the published package.

## Keep Composer dist PHP-only

At the repository root, use .gitattributes rules such as:
```
/package.json export-ignore /package-lock.json export-ignore /pnpm-lock.yaml export-ignore /tsconfig*.json export-ignore /src/ export-ignore /dist/ export-ignore /*.js export-ignore /*.ts export-ignore /*.mjs export-ignore /*.cjs export-ignore
```
Tune the patterns to your repository: root-level patterns like /*.js do not exclude nested JS files, so use directory rules for JS-only trees or add targeted patterns for nested build files. Composer documents export-ignore specifically for excluding unwanted files from distribution archives; the rules affect archives, not Git checkouts.
Finally, test both packaging paths independently: inspect npm pack --dry-run for the JS package, and build or inspect a Composer dist archive to confirm it still includes required PHP files while omitting JS artifacts.

Sources:
1. docs.npmjs.com/cli/v12/configuring-npm/package-json/
2. publint.dev/rules
