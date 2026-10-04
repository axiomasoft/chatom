# P02 design — синтез внешнего ресерча (2026-09-26)

Captures: `artifacts/P02-design-rag/` (индекс — `README.md`). Ответ поисковика — провенанс;
каждый вывод, меняющий контракт, подтверждён первичным источником (`http-01`, `http-02`) или
экспериментом дизайнера в scratch. Версии перепроверяются исполнителем на дату исполнения
(команды — в досье `research/P02-design.md` §1).

| # | Вопрос | Вывод | Статус | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | `self.version` для межпакетных require в lockstep-монорепо | точное совпадение версии; работает с path-repo только при полной карте `options.versions`; **в изолированной установке пакета (пакет = root) нужен `COMPOSER_ROOT_VERSION`**, иначе root считается `1.0.0` и не совпадает | RAG:✅ pplx-01 + эксперимент `http-01` §Composer | P02.1: все внутренние require = `self.version`; карта versions = `1.0.0-rc.1` в корне и в каждом пакете; `scripts/test-packages.sh` экспортирует `COMPOSER_ROOT_VERSION` из `extra.chatom.release-version` корня |
| E2 | Rector `RenameClassRector` | переписывает **только ссылки** (use/new/типы/instanceof/phpdoc); объявление (`namespace`, имя класса), расположение файла и строки не трогает; `RenameNamespaceRector` удалён (≥0.17); Rector 2.6.7 | RAG:✅ pplx-02 + исходник `http-02` (`ClassRenamer::refactorClassLike`) | P02.2–P02.4: собственный `move-classes.php` (imports → rector → relocate → strings → verify); неверное утверждение каркаса фазы «namespace правит Rector» исправлено |
| E3 | pnpm workspace, `workspace:^`, версии pnpm | `workspace:` заменяется диапазоном при `pnpm pack/publish` (для всех типов зависимостей); `pnpm -r` — топологический порядок; pnpm 11+: `allowBuilds` вместо `onlyBuiltDependencies`, настройки только в `pnpm-workspace.yaml`, Node ≥ 22 (установка pnpm 12 через npm — Node ≥ 22.13); pnpm 12 падает на неизвестном ключе `pnpm-workspace.yaml` при совпадающем пине; latest pnpm 12.6.0 | RAG:✅ pplx-03 + ctx7 (`/websites/pnpm_io`) + release notes 11.0/12.0 (`http-01`) | P02.7: `packageManager: "pnpm@12.6.0"`, `pnpm-workspace.yaml` = `packages` + `allowBuilds: {esbuild: true}`; JS-команды — Node 24 (контейнер `node:24`, если на хосте Node < 22.13); peers `workspace:^` |
| E4 | Vite library mode: multi-entry, CSS, externals | multi-entry и `cssFileName` — фичи; `cssFileName` только Vite ≥ 6; репо на `vite ^5.4` (5.4.21); externals — якорный regex `^(pkg)(/.*)?$` | RAG:✅ pplx-04 + npm registry (`http-01`) | P02.7: **отдельная Vite-сборка на под-вход** (core/vue/react/widget) без смены мажоров тулчейна; межподпутевые импорты по имени `@axiomasoft/chatom[/vue]` и external в сборке → один экземпляр модуля у потребителя |
| E5 | publint / attw для ESM-only | `publint .`; `attw --pack . --profile esm-only` (проверяет упакованный tarball, все subpath exports) | RAG:✅ pplx-04 | P02.7 Validation: обе команды на каждый JS-пакет |
| E6 | `export-ignore` во вложенном `.gitattributes` | учитывается и в `git archive HEAD packages/<p>`, и в split-представлении (`HEAD:packages/<p>`); якорный шаблон каталога `/js` исключает весь каталог | RAG:✅ pplx-04 + эксперимент `http-01` §git archive | P02.7: `packages/<p>/.gitattributes` с `/js`, `/package.json`, `/tsconfig*.json`, `/tests`, `/node_modules`, `/dist` |
| E7 | Версии JS-тулчейна | latest: vite 8.3.1, vitest 5.0.2, typescript 7.0.2, vue-tsc 3.3.11, @vitejs/plugin-vue 6.0.9 | RAG:✅ npm registry (`http-01`) | P02 **не** повышает мажоры (Scope Excluded: без новых фич); апгрейд тулчейна — PLAN3.P12.5 |

Отклонено/уточнено:
- Каркас фазы (Design Guidance) утверждал «правка `namespace` в перенесённых файлах (Rector делает)» — опровергнуто E2.
- pplx-04 предложил `cssFileName` для Vite 5 — неверно для 5.x; не используется.


## Design remediation 2026-09-27

DA-01–05: новые внешние утверждения не добавлены. Проверка по локальному vendor, реальным design code и собственным Docker-контейнерам; provenance, версии, команды и границы — `artifacts/design-remediation-2026-09-27/README.md`. Исторические captures сохраняются.
