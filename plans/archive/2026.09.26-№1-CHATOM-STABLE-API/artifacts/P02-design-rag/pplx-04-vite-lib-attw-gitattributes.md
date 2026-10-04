# pplx-04 — perplexity search, 2026-09-26

**Query A:** Vite 5 library mode multiple entries build.lib.entry object with formats es, fileName per entry, shared chunks, CSS output file name style.css with Vue SFC, externals regex for peer packages

**Answer A (verbatim, abridged):**

Use build.lib.entry as an object for named entry points, fileName(format, entryName) to name each output, and cssFileName: 'style' for the extracted stylesheet. For Vite 5, configure Rollup through build.rollupOptions … `external: new RegExp('^(?:${peerPackages…})(?:/.*)?$')` … Match each peer package itself and its subpath imports … The regular expression is anchored and escapes package names, so it matches vue and vue/..., but not unrelated names such as vuex. formats: ['es'] is appropriate for ESM package entry points. With multiple entries, Vite’s default formats are es and cjs; specify formats explicitly if you only want ESM. … Check the generated dist output once: shared-chunk placement and stylesheet composition depend on the actual import graph.

**Source:** vite.dev/config/build-options

Note (designer): `cssFileName` exists only from Vite 6; the repo pins `vite ^5.4` (latest 5.x = 5.4.21, npm registry 2026-09-26). P02 keeps one Vite build per sub-entry (no multi-entry, no cssFileName) — see `research/P02-design-rag.md` E4.

**Query B:** @arethetypeswrong/cli attw --pack --profile esm-only for ESM-only package with subpath exports; publint checks; git archive respects export-ignore in nested .gitattributes in subdirectories

**Answer B (verbatim, abridged):**

```
npx publint .
npx @arethetypeswrong/cli --pack . --profile esm-only
```
attw --pack . сначала выполняет npm pack, а затем проверяет именно получившийся tarball. ATTW автоматически находит entry points из package.json#exports, включая subpath exports; esm-only игнорирует ошибки CommonJS-разрешения … publint … проверяет … наличие файлов, на которые ссылаются exports, формат файлов и порядок условий вроде types/default.
… packages/foo/.gitattributes может содержать `test/ export-ignore`. При архивировании Git применяет атрибут … Для конкретного пути Git учитывает .gitattributes в его каталоге и родительских каталогах; более близкий к файлу файл атрибутов имеет более высокий приоритет. Важный нюанс: шаблоны в .gitattributes не наследуют рекурсивное поведение шаблонов .gitignore. Чтобы явно охватить дерево, используй, например, test/** export-ignore … Проверить: `git archive --format=tar HEAD | tar -tf -`.

**Source:** npmjs.com/package/@arethetypeswrong/cli

Primary check: designer run in scratch repo — see `http-01-registry-and-pnpm.md` §git-archive.
