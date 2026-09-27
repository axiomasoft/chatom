# P02 design — retrieval captures (2026-09-26)

Сырые ответы внешних инструментов при дизайне P02. **Провенанс, не норматив и не
самопроверка.** Синтез — `research/P02-design-rag.md`.

| Файл | Инструмент | Запрос (кратко) | Использовано в |
|:--|:--|:--|:--|
| `pplx-01-composer-self-version.md` | perplexity search | `self.version`, path repo `options.versions`, split repos | E1 |
| `pplx-02-rector-rename-class.md` | perplexity search | RenameClassRector: декларации, файлы, строки | E2 |
| `pplx-03-pnpm-workspace.md` | perplexity search ×2 + context7 `/websites/pnpm_io` | `workspace:^` при publish, `-r` порядок, pnpm 11/12 изменения | E3 |
| `pplx-04-vite-lib-attw-gitattributes.md` | perplexity search ×2 | Vite lib multi-entry/externals; attw/publint; nested export-ignore | E4, E5, E6 |
| `http-01-registry-and-pnpm.md` | curl / WebFetch / эксперименты | npm dist-tags, pnpm release notes, Packagist rector, git archive, Composer self.version | E1–E7 |
| `http-02-rector-ClassRenamer.php.txt` | curl (raw GitHub) | `rector-src@main` `ClassRenamer.php` | E2 |
