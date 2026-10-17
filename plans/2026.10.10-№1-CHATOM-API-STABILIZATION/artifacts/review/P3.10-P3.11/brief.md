# Review brief — PLAN4 P3.10 + P3.11 (общее ревью, read-only, БЕЗ прогонов)

Репозиторий: /home/vostrikov/projects/packages/chatom. Дифф: `git diff d229ea84..1441b410` (коммиты 0d94822b = P3.10, 1441b410 = P3.11).

ЖЁСТКОЕ ОГРАНИЧЕНИЕ ВЛАДЕЛЬЦА: НЕ запускай тесты, сборки, линтеры, pnpm/npm/composer/pest/vitest/vite/eslint/knip/php и любые скрипты проекта. Только читай файлы и git (`git diff`, `git show`, `git log`, rg/cat). Выводы делай статическим анализом; для каждого finding укажи file:line, конкретный сценарий (вход → неверный результат) и пометь `PLAUSIBLE` (воспроизведение невозможно, т.к. прогоны запрещены). Не изменяй файлы.

## Что сделано
P3.10: единый npm-пакет `@axiomasoft/chatom` собирает subpaths poll/voice-message/forum из `packages/core/modules/<m>/js` (пакеты `@axiomasoft/chatom-{poll,voice-message,forum}` удалены). Сборку/типы/typecheck/тесты модулей ведёт `scripts/build-module-js.mjs`; тестовые алиасы — `packages/core/vite.aliases.ts`; новый гейт графа бандлов `checkBundleGraph` в `scripts/js-quality.mjs`; правки generate-wire-types, js-quality (ownerDirectory), js-public-types, knip, size-limit, check-js-pack, composer.json owners, фикстуры Identities/zones/glossary/client-surface snapshot, CHANGELOG, docs.
P3.11: attachments JS: `createAttachmentsClient(client)` в `@axiomasoft/chatom/attachments` (над новым `ChatomClient.context`); Vue core UI получает слоты через renderer-ключи `chatom.attachments.files` (props `files`) и `chatom.attachments.input` (оборачивает ряд композера, emit `change`, expose `clear`), заполняемые `attachments()`; `useAttachments`, `MessageAttachments` и их CSS перенесены в модуль; `<chatom-widget>` получил опцию `plugins`; React-часть core не менялась (там не было UI вложений).

## На что смотреть (приоритет)
1. Корректность пакетирования: `packages/core/package.json` exports ↔ реальные пути dist (vite outDir, tsconfig.build outDir/rootDir), `files`, sideEffects для CSS, peerDependencies; нет ли утечки Vue/React/Echo/module UI в headless `.`, `./forum`, `./attachments` и межмодульных импортов (graph gate: достаточно ли строг, нет ли обходов, регэкспы specifier).
2. Core ↔ module границы: core не импортирует модуль; слоты безопасны без регистрации модуля (MessageItem/MessageInput), нет регрессий порядка/раскладки композера, стейл-состояния staged при смене channelId, гонки upload/clear/send, утечки object URL.
3. `ChatomClient.context` и `createAttachmentsClient`: query `space`, unwrapping `{data}`, abort signal, кодирование channelId.
4. Widget `plugins`: чтение один раз при setup, `toRaw`, дублирование слагов, поведение при reconfigure.
5. Скрипты качества: ownerDirectory/coverage/fingerprint для модулей, generate-wire-types (owners из packages/core и modules/*), check-js-pack (проверка наличия exports в tarball), regress в knip/eslint/size-limit конфигах; переносимость (Windows-пути, порядок сборки типов: self-reference `@axiomasoft/chatom` резолвится в dist — нет ли зависимости от неочевидного порядка).
6. Фикстуры/снимки: client-surface snapshot, Identities npm — только ли ожидаемые строки; нет ли ослабленных проверок.
7. Документация/CHANGELOG: соответствие реальному поведению (upgrade-map#js).

## Формат ответа
Итоговый вердикт (PASS / PASS_WITH_FINDINGS / FAIL), затем список findings, самые серьёзные первыми: severity, file:line, суть, сценарий. Без пересказа диффа. Если findings нет — так и напиши.
