# Целевая раскладка монорепо chatom: пакеты, метапакет, composer-граф, split

> **Что это.** Физическая форма решения D11 (вариант C): окончательные имена пакетов на
> Packagist, роли, namespace'ы, composer-граф, метапакет «батарейки включены», режим
> локальной разработки, расположение тестовых сьют и split-механика. После первого тега
> эти решения необратимы иначе как major breaking — имя пакета меняет строку `require`
> у каждого консьюмера.
>
> **Границы документа.** Разделы 1–3 произведены item'ом **P3.1**, разделы 4–5 — item'ом
> **P3.2** (namespace-схема пакетов и вердикт по фактической раскладке; правило раскладки
> ВНУТРИ пакета живёт в ADR `root/adr/0001-package-structure-canon.md`), раздел 6 — item'ом
> **P3.3** (publishables, генераторы, install-команда), раздел 7 — item'ом **P3.4**
> (ServiceProvider-канон: register vs boot, порядок шагов, lifecycle-биндинги, feature-флаги).
> Разделы 8–9 — дифф «факт → цель» и порядок переезда (P3.5). Статус строки в `## 7. Contracts`
> плана — `partial: разделы 1–3`, и он читается как НИЖНЯЯ ГРАНИЦА («готово не менее чем 1–3»,
> D73): обязанность флипа несут пять поимённо названных items, P3.4 в их числе нет, поэтому
> строка не актуализируется. Флип в `frozen` принадлежит **P3.5** (D56).
>
> **Чего документ НЕ решает.** Состав ядра и feature-пакетов как решение (P1.4 по D11 —
> здесь только размещение по пакетам); публичные сигнатуры и контракты (P2 — заморожены);
> версионную ПОЛИТИКУ подпакетов (решение P2.7 §5 — здесь только её composer-форма);
> релизную ФОРМУ split-шага (триггер, пин по SHA, PAT, матрица, порядок тегов, поведение
> при частичном провале — P8.3 поверх выбранного здесь инструмента, D47); CI-матрицу и
> гейты качества (P5.3–P5.4); ИСПОЛНЕНИЕ переезда (P7 планирует, отдельный план исполняет).
>
> **Tree anchor.** Все числа и команды — на дереве `45e14d5`; неизменность `packages/**`
> и `.github/**` относительно рабочего дерева подтверждена пустым выводом
> `git diff --stat 45e14d5 HEAD -- .github packages`. Команды — раздел «Числа и как они
> получены»; переписывание чисел из `findings/*` запрещено (прецеденты D12/D16).
>
> `RAG:— (repo-grounded: root/core-boundary.md, root/layering-rules.md,
> root/contracts/semver-policy.md §5, root/baseline-surface.md SP-01…SP-04,
> research/01-core-boundary-options.md §5–§6, research/05-p1-premortem.md кластер B,
> findings/current-code-surface.md §1, composer.json + packages/*/composer.json,
> .github/workflows/ — на 45e14d5)` ·
> `RAG:✅ 2026-07-26 — findings/P0-P3-rag-sweep-2026-07-26.md F6/F6b/F7;
> https://getcomposer.org/doc/05-repositories.md · https://getcomposer.org/doc/04-schema.md` ·
> `RAG:✅ 2026-07-26 — findings/P8-rag-release-docs-2026-07-26.md F2 (D41);
> https://github.com/danharrin/monorepo-split-github-action` ·
> `RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md пп. 1, 2, 13, 14` ·
> `RAG:✅ 2026-07-26 — findings/ref-laravel-pkg-and-highload.md A7 (читан вместе с
> поправкой D41)`

---

## 1. Состав пакетов монорепо

### 1.1. Каркас

Монорепо остаётся одним git-репозиторием `github.com/axiomasoft/chatom`. Его корневой
`composer.json` — `"type": "project"`, имя `axioma-studio/chatom-monorepo`, **на Packagist
не публикуется никогда**: он существует ради локальной разработки (path repositories,
корневые composer scripts, общий `require-dev`). Публикуются только пакеты из
`packages/*`, и каждый — через собственный read-only split-репозиторий (раздел 2,
`STRUCT-2`). Это дословно каркас обоих эталонов экосистемы: корень `type: project` +
`packages/*` (`type: library`), publish через monorepo-split на тег.
`RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md «Сводные конвенции» п. 1`

**Правило именования — две проверки на каждое имя.**

1. **Роль читается из имени.** Голый движок — `chatom-core`; сборка «батарейки включены» —
   `chatom` без суффикса; каждый слой — `chatom-<домен>`. Имя `chatom` без суффикса
   означает «то, что ставят по умолчанию», и потому принадлежит метапакету, а не ядру
   (`STRUCT-1`).
2. **Вендор един для всех пакетов монорепо** — `axioma-studio/`. Исключений нет; сегодняшнее
   расхождение (`3` пакета под вендором `chatom/`) снимается переименованием (`STRUCT-1`).

### 1.2. Таблица пакетов

| ID | Пакет (Packagist) | Роль | Namespace | Состав (модули по core-boundary) | Требует | Split-репо | Публикуется |
|---|---|---|---|---|---|---|---|
| PKG-01 | `axioma-studio/chatom` | метапакет | — (кода не несёт, `type: metapackage`) | — (модулей не содержит; сборка «батарейки включены» из PKG-02…PKG-05) | `php`, `axioma-studio/chatom-core`, `axioma-studio/chatom-delivery`, `axioma-studio/chatom-attachments`, `axioma-studio/chatom-presence` — все через `self.version` | `chatom` | да |
| PKG-02 | `axioma-studio/chatom-core` | ядро | `Chatom\` | M-01 разговор · M-02 read-state · M-03 реакции · M-04 упоминания · M-05 пины · M-12 панели · M-13 типы каналов · M-14 pipeline · M-15 extensions-фреймворк · M-16 контент-документ · M-17 ID-стратегии · M-18 viewer-проекция + `5` объявленных осей драйвера (broadcast, storage, push, search, presence) с реализациями без внешней инфраструктуры | `php`, `illuminate/*` — и ничего сверх (`КРИТ-1`) | `chatom-core` | да |
| PKG-03 | `axioma-studio/chatom-delivery` | feature | `Chatom\Delivery\` | M-09 outbox + webhooks · M-10 broadcast (рабочее имя P1.4 — `chatom-webhooks`, финализировано здесь) | `php`, `illuminate/*`, `axioma-studio/chatom-core: self.version` | `chatom-delivery` | да |
| PKG-04 | `axioma-studio/chatom-attachments` | feature | `Chatom\Attachments\` | M-06 вложения (домен, драйвер хранилища, роут `RTE-16`, таблица `chatom_attachments`) | `php`, `illuminate/*`, `axioma-studio/chatom-core: self.version` | `chatom-attachments` | да |
| PKG-05 | `axioma-studio/chatom-presence` | feature | `Chatom\Presence\` | M-07 presence / typing (сервисы, cache- и redis-store, роуты `RTE-01`, `RTE-26…28`, три события) | `php`, `illuminate/*`, `axioma-studio/chatom-core: self.version` | `chatom-presence` | да |
| PKG-06 | `axioma-studio/chatom-search` | feature | `Chatom\Search\` | M-08 поиск (сервис, database-драйвер, роут `RTE-15`) | `php`, `illuminate/*`, `axioma-studio/chatom-core: self.version` | `chatom-search` | да |
| PKG-07 | `axioma-studio/chatom-push` | feature | `Chatom\Push\` | M-11 push (пайп `NotifyOfflineMembers`, `PushNotificationData`; реальных драйверов в монорепо `0` — точка расширения для сторонних FCM/APNs) | `php`, `illuminate/*`, `axioma-studio/chatom-core: self.version` | `chatom-push` | да |
| PKG-08 | `axioma-studio/chatom-forum` | feature | `Chatom\Forum\` | Форум поверх панелей ядра (сегодня `chatom/forum`; единственный доказательный потребитель расширяемости, D1) | `php`, `illuminate/*`, `axioma-studio/chatom-core: self.version` | `chatom-forum` | да |
| PKG-09 | `axioma-studio/chatom-poll` | extension | `Chatom\Poll\` | Опросы как узел документа поверх extensions-фреймворка ядра (сегодня `chatom/poll`) | `php`, `illuminate/*`, `axioma-studio/chatom-core: self.version` | `chatom-poll` | да |
| PKG-10 | `axioma-studio/chatom-voice` | extension | `Chatom\Voice\` | Голосовые сообщения как узел документа (сегодня `chatom/voice`); зонд длительности `AttachmentProbe` биндится на вложения | `php`, `illuminate/*`, `symfony/process`, `axioma-studio/chatom-core: self.version`, `axioma-studio/chatom-attachments: self.version` | `chatom-voice` | да |

**Покрытие.** Каждый пакет, объявленный в `root/core-boundary.md`, имеет строку: пять новых
(`chatom-attachments`, `chatom-presence`, `chatom-search`, `chatom-webhooks` → `chatom-delivery`,
`chatom-push`), три существующих (`chatom-forum`, `chatom-poll`, `chatom-voice`), ядро и
метапакет — `10` строк. Ни одна строка не несёт рабочего имени: пометка рабочего имени,
которую P1.4 поставил на пять новых пакетов, снята здесь.

### 1.3. Соответствие «рабочее имя P1.4 → окончательное имя»

| Рабочее имя (`root/core-boundary.md` §3) | Окончательное имя | Что изменилось |
|---|---|---|
| `chatom-attachments` | `axioma-studio/chatom-attachments` | добавлен вендор |
| `chatom-presence` | `axioma-studio/chatom-presence` | добавлен вендор |
| `chatom-search` | `axioma-studio/chatom-search` | добавлен вендор |
| `chatom-webhooks` | `axioma-studio/chatom-delivery` | вендор + **имя** (возражение P1.4 §3: `chatom-webhooks` описывает половину содержимого; вердикт — ниже) |
| `chatom-push` | `axioma-studio/chatom-push` | добавлен вендор |
| `chatom/forum` (в коде) | `axioma-studio/chatom-forum` | смена вендора |
| `chatom/poll` (в коде) | `axioma-studio/chatom-poll` | смена вендора |
| `chatom/voice` (в коде) | `axioma-studio/chatom-voice` | смена вендора |
| `axioma-studio/chatom` (в коде — ядро) | `axioma-studio/chatom-core` | **переименование ядра**; освободившееся имя уходит метапакету |

---

## 2. Вердикты по структурным фактам

Три факта заведены адресатами в этот item записью D21 и обязаны получить вердикт с
записанной ценой альтернативы. Ниже — они и четыре развилки того же класса, которые
item обязан закрыть тем же блоком.

### STRUCT-1 — имя `axioma-studio/chatom` и единство вендора

**Факт на `45e14d5`.** Имя `axioma-studio/chatom` занято САМИМ ЯДРОМ
(`python3 -c "import json;print(json.load(open('packages/core/composer.json'))['name'])"` →
`axioma-studio/chatom`), при том что обязательное условие `research/01-core-boundary-options.md`
§5 требует отдать это имя МЕТАПАКЕТУ. Пакетов с вендором не `axioma-studio/` — `3`
(`chatom/forum`, `chatom/poll`, `chatom/voice`), то есть вендоров два вместо одного.

**Варианты:** (а) переименовать ядро в `axioma-studio/chatom-core`, отдать голое имя
`axioma-studio/chatom` метапакету и унифицировать вендор всех пакетов на `axioma-studio/`;
(б) оставить имя `axioma-studio/chatom` за ядром, а метапакету дать другое имя
(`axioma-studio/chatom-suite` / `-full` / `-batteries`); (в) оставить как есть — два вендора,
метапакета нет.

**Выбор:** **(а)**.

**Обоснование:** имя без суффикса — это то, что человек набирает первым и что попадает в
чужие install-инструкции, поэтому оно обязано вести туда, где DX лучше: `composer require
axioma-studio/chatom` должен давать рабочий чат, а не движок без realtime. Ровно эта
DX-регрессия зафиксирована пре-мортемом как риск R12 («6 пакетов, „поставил chatom — нет
realtime“»), и его единственный mitigation — метапакет под голым именем
(`research/05-p1-premortem.md` кластер B). Обязательное условие `УСЛ-1` формулирует то же
самое прямым текстом. Цена переименования сегодня равна нулю: релизных тегов `0`,
консьюмеров вне монорепо нет, `require` правится в четырёх файлах монорепо. Единый вендор
нужен по той же причине, по которой нужно читаемое имя: `axioma-studio/chatom-forum` и
`chatom/forum` в одном `composer.json` консьюмера выглядят как пакеты разных авторов, и
вендор `chatom/` вдобавок не защищён от захвата чужим пакетом на Packagist. Обоснование
«имя уже записано в composer.json» здесь не применяется и применяться не может — код есть
черновик (правило владельца, §2 Execution Rules).

**Цена альтернативы:** вариант (б) экономит переименование ядра (одна строка в
`packages/core/composer.json` плюс `require` в трёх пакетах и корне), но платит навсегда:
голое имя ведёт на голый движок, и каждая внешняя install-инструкция обязана объяснять,
почему «поставил chatom — нет realtime»; mitigation R12 при этом формально исполнен, а
фактически обезврежен. Вариант (в) вдобавок оставляет два вендора: консьюмер видит
`chatom/*` и `axioma-studio/*` как две линии поддержки, а имя `chatom/*` на Packagist
остаётся доступным постороннему. Цена ВЫБРАННОГО варианта названа честно: переезд ядра на
новое имя обязан пройти ДО первого тега (после — это major breaking с потерей истории
версий), а строка `require: axioma-studio/chatom` в `packages/{forum,poll,voice}` и в
корневом `composer.json` меняет смысл — сегодня она указывает на ядро, после переезда будет
указывать на метапакет; переезд обязан переписать её на `chatom-core`, иначе три пакета
молча начнут тянуть всю сборку. Это отдельная строка риска для P3.5/P7.2.

### STRUCT-2 — split-механики нет; инструмент и гейт включения

**Факт на `45e14d5`.** `ls .github/workflows | wc -l` → `1` (только `ci.yml`): split-workflow
отсутствует вовсе, тогда как вариант C требует публикации `10` пакетов.

**Варианты (инструмент):** (а) GitHub Action `danharrin/monorepo-split-github-action` —
актуальная сопровождаемая линия (v2.4.x), на ней стоит Filament; (б) `splitsh/lite`
(Go-бинарь) + собственные `bin/split.sh` / `bin/release.sh` на выделенном сервере — так
делает Laravel framework.

**Выбор:** **(а) `danharrin/monorepo-split-github-action`**.

**Обоснование:** вариант (б) требует выделенного splitter-сервера и собственных скриптов —
инфраструктуры, которой у проекта нет и которая обслуживается вручную; вариант (а)
исполняется на GitHub-раннере, не требует машины и уже проверен на монорепо сопоставимого
размера (Filament). Владелец инструмента назван явно и с проверкой актуальности: цепочка
сопровождения `symplify/monorepo-split-github-action` → форк `danharrin/...`, причём README
исходного экшена сам отправляет на форк (все примеры используют `danharrin/...`, docker-образ
переехал на `ghcr.io/danharrin/monorepo-split`). Историческая ссылка: PHP-инструмент `symplify/monorepo-builder` (мёрдж composer.json, bump версий) — **заброшен**, поддержки под PHP 8.2+ нет, для новых проектов непригоден; в `findings/ref-laravel-pkg-and-highload.md` A7 он назван ПЕРВЫМ, и это дефект унаследованного факта, снятый D41. Рекомендовать заброшенный `symplify/monorepo-builder` этому плану запрещено (D41).

**Цена альтернативы:** (б) даёт полный контроль над процессом и не зависит от чужого экшена
(который может быть заброшен так же, как его предшественник) — платой служит выделенный
сервер, собственные скрипты и то, что релиз перестаёт быть воспроизводимым из чистого
GitHub-окружения. Цена ВЫБРАННОГО варианта: мы зависим от стороннего экшена и от PAT с
правом записи в `10` зеркал; риск заброшенности снимается только пином по полному commit
SHA и строкой «проверить перед первым тегом» — обе меры принадлежат P8.3 (D47).

**Гейт включения split.** Split включается repo-переменной `SPLIT_ENABLED` (конвенция
azguard) и НЕ раньше, чем выполнены три условия: (1) переименование пакетов `STRUCT-1`
доведено до конца — иначе зеркала создадутся под именами, которые придётся менять
переименованием репозиториев; (2) у каждого подпакета есть собственная сьюта (`STRUCT-3`) —
иначе в read-only зеркало уезжает пакет без единого теста; (3) момент первого тега объявлен
P8.3. Релизная ФОРМА шага (триггер `on: push: tags`, пин по полному commit SHA, PAT-секрет,
матрица `10` пакетов, порядок «тег монорепо → split → теги зеркал», поведение при частичном
провале) здесь НЕ проектируется — её достраивает **P8.3** поверх выбранного инструмента
(D47); переоткрывать выбор инструмента в P8.3 запрещено.

**Что действует до появления split.** Подпакеты на Packagist не видны: единственный
поддерживаемый способ установки — сам монорепо (path/VCS-репозиторий в `composer.json`
консьюмера). Значит до включения split обещание «поставил один пакет — получил рабочий чат»
недоступно ВНЕШНЕМУ консьюмеру, и ни один install-пример из документации не воспроизводится.
Адресат возврата — P8.3 (момент первого тега); формально split обязан быть включён и
проверен ДО первого тега, а не после.

### STRUCT-3 — расположение тестовых сьют

**Факт на `45e14d5`.** `find packages -maxdepth 2 -type d -name tests | wc -l` → `0`: вся
сьюта (≈1357 тест-кейсов) живёт в корневом `tests/`, подпакеты тестов не содержат.

**Варианты:** (а) корневая единая сьюта, подпакеты без тестов (конвенция azguard:
`autoload-dev` корня `AzGuard\Tests\ => tests/`); (б) собственная сьюта в каждом пакете
`packages/*/tests`, корневой `tests/Pest.php` — только маппинг тесткейсов (конвенция
vaulter).

**Выбор:** **(б)**, и выбор делается ОТ split'а.

**Обоснование:** split уносит в read-only зеркало содержимое `packages/<pkg>` и ничего
сверх. При варианте (а) каждый из `10` опубликованных пакетов приезжает к консьюмеру и в
Packagist без единого теста: сторонний контрибьютор, открывший зеркало `chatom-delivery`,
не может ни запустить сьюту, ни доказать, что его правка ничего не сломала, — а именно
зеркало является для него репозиторием пакета. Тот же аргумент действует внутрь: приёмочный
критерий `КРИТ-2` («прогон сьюта ЯДРА при нуле установленных feature-пакетов зелёный»)
предполагает сьюту, принадлежащую ядру, а не общую сьюту монорепо, в которой провайдеры
всех пакетов зарегистрированы одним `TestCase`. Форма варианта (б) взята у vaulter целиком:
`packages/*/tests` со своим `TestCase`, вариантные бутстрапы — отдельными top-level папками
(Pest запрещает два тесткейса на один путь), корневой `tests/Pest.php` только маппит.
Бутстрап «ядро в одиночестве» (`УСЛ-3`) становится такой отдельной папкой внутри
`packages/core/tests` — его проектирует **P5.1**.

**Цена альтернативы:** (а) дешевле сегодня — ничего не переносится, `require-dev` живёт в
одном месте, прогон один. Платой служит ровно то, ради чего затевается split: пакет в
зеркале недоказуем. Цена ВЫБРАННОГО варианта названа честно и она немаленькая: ≈1357
тест-кейсов переезжают в `packages/*/tests` (объём и порядок — P7.2), `require-dev`
(testbench/pest/phpstan) дублируется в каждом пакете, локальный прогон «всё сразу» требует
корневого агрегатора, а CI получает job на пакет вместо одного (состав матрицы — P5.3–P5.4).
Промежуточная форма — «сьюта ядра переезжает первой, остальные следом» — допустима как
ПОРЯДОК переезда (P7.2), но не как конечное состояние: гейт `SPLIT_ENABLED` держит split
выключенным, пока условие не выполнено для всех пакетов.

### Имя пакета доставки: `chatom-webhooks` → `chatom-delivery`

**Факт.** `root/core-boundary.md` §3 фиксирует возражение прямым текстом: «Имя
`chatom-webhooks` описывает половину содержимого — возражение адресовано P3.1 вместе с
финализацией имени». Пакет несёт ДВА независимых механизма доставки с разными гарантиями:
at-least-once через outbox для вебхуков и fire-and-forget после коммита для вещания
(`root/core-boundary.md` §8).

**Варианты:** (а) `chatom-delivery`; (б) сохранить `chatom-webhooks`; (в) разделить на
`chatom-webhooks` + `chatom-realtime`.

**Выбор:** **(а) `axioma-studio/chatom-delivery`**.

**Обоснование:** правило именования требует, чтобы роль читалась из имени; `webhooks`
называет один из двух механизмов и вводит в заблуждение ровно того, кто ищет realtime.
`delivery` покрывает оба и совпадает с тем, как пакет назван по существу в D11 п. 3
(«ОДИН пакет доставки»).

**Цена альтернативы:** (б) экономит одно переименование и точнее описывает то, что сегодня
физически написано в коде, — платой служит консьюмер, который не находит realtime, потому
что ищет его не в пакете `webhooks`. (в) — разделение — прямо отвергнуто решением владельца
D11 п. 3 и здесь НЕ переоткрывается: смена имени состав пакета не меняет. Цена ВЫБРАННОГО
варианта: имя `chatom-delivery` не содержит слова `webhooks`, поэтому страница документации
и `suggest`-текст ядра ОБЯЗАНЫ называть оба механизма явно (адресат — P8.1), иначе поиск по
слову «webhook» не приводит никуда.

### Судьба `chatom-push`: пакет или пайп в составе доставки

**Факт на `45e14d5`.** Реальных драйверов push в монорепо `0` — `DRV-04 NullPushDriver`
единственная реализация; пакет содержит один пайп (`NotifyOfflineMembers`) и один DTO.
`root/core-boundary.md` §8 прямо передаёт вопрос сюда: «если к моменту P3.1 реальных
драйверов по-прежнему `0`, вопрос „пакет или пайп в составе доставки“ имеет право быть
пересмотренным записью в P3.1».

**Варианты:** (а) оставить отдельным пакетом `axioma-studio/chatom-push`; (б) слить пайп и
DTO в `chatom-delivery`.

**Выбор:** **(а)**.

**Обоснование, с поправкой к записанному в P1.4.** Записанное основание раздельности —
«пайп читает `PresenceStore`, то есть зависит от M-07, а пакет доставки от presence не
зависит» — кодом подтверждается лишь наполовину: контракт `CON-20 PresenceStore` вместе с
`ArrayPresenceStore` ОСТАЁТСЯ В ЯДРЕ как объявленная ось драйвера `chatom.drivers.presence`
(`root/core-boundary.md` §2), поэтому пайп зависит от ЯДРА, а не от пакета
`chatom-presence`; слияние не затащило бы в доставку зависимость от M-07. Раздельность
сохраняется по другой, проверяемой причине: `chatom-push` есть объявленная точка
расширения для сторонних драйверов (FCM, APNs), и сторонний пакет `chatom-push-fcm`
обязан иметь, на что встать, — иначе он вынужден требовать пакет доставки целиком ради
одного контракта. Плюс opt-in-гранулярность: push и вебхуки включают разные люди в разное
время, а лишний пайп в конвейере стоит дороже лишней строки в `composer.json`. Эта поправка
исход решения P1.4 не меняет и потому новой D-записи со `supersedes` не требует — меняется
записанная причина, а не адрес модуля (тот же приём, которым `root/core-boundary.md` §8
поправил основание слияния realtime с webhooks).

**Цена альтернативы:** (б) снимает обвязку пакета, которая сегодня дороже его содержимого:
composer.json, ServiceProvider, сьюта, документация, split-зеркало и тег на каждый релиз —
ради одного пайпа и одного DTO. Цена ВЫБРАННОГО варианта именно эта и есть, и она названа:
десятый пакет монорепо оплачивается полной обвязкой при почти нулевом содержимом. Условие
пересмотра записано: если к моменту P8.3 (первый тег) реальных драйверов по-прежнему `0` и
ни одного стороннего `chatom-push-*` не появилось, вопрос возвращается — до первого тега
слияние стоит один коммит, после — major breaking.

### Тип метапакета

**Варианты:** (а) `"type": "metapackage"` — пакет без файлов, только `require` подпакетов;
(б) `"type": "library"` с `replace` подпакетов (канон umbrella-пакета `symfony/symfony`);
(в) `"type": "library"` без кода, но с `require`.

**Выбор:** **(а) `"type": "metapackage"` + `require` подпакетов через `self.version`;
`replace` не применяется.**

**Обоснование:** `replace` объявляет, что пакет ОТДАЁТ КОД подпакетов («packages that
contain sub-packages, for example the main `symfony/symfony` package contains all the
Symfony Components»), и потому запрещает установить подпакет отдельно рядом с umbrella.
Наш метапакет кода не содержит вовсе — он сборка требований; объявить `replace` значило бы
солгать composer'у и сломать штатный сценарий «поставил метапакет, потом добавил
`chatom-search`». Форма `self.version` при этом сохраняется полностью — она переносится с
`replace` на `require`, и именно её предписывают три источника плана: `УСЛ-1`
(«Файл метапакета требует ядро и три пакета через `self.version`»),
`root/contracts/semver-policy.md` §5 п. 3 («Он требует подпакеты через `self.version` и
версионируется тем же тегом») и `root/layering-rules.md` §6. Отступление от `self.version`
не допускается ни в одной строке. **`provide` не подменяет `replace` и в метапакете не применяется** — это не provide-случай: он объявляет реализацию виртуального интерфейса (`psr/log-implementation`), а не подмену подпакета.

**Цена альтернативы:** (б) дал бы одну строку `require` вместо четырёх у консьюмера, который
хочет ВСЁ и никогда не будет ставить подпакеты отдельно, — платой служит невозможность
частичной сборки и класс диагностически трудных конфликтов «пакет заменён umbrella'ой».
(в) отличается от (а) только тем, что composer считает пакет библиотекой и ждёт `autoload` —
пустая библиотека без кода вводит в заблуждение читателя `composer.json`. Цена ВЫБРАННОГО
варианта: `metapackage` не может нести НИЧЕГО — ни конфигурации, ни ServiceProvider, ни
install-команды; всё, что «батарейки» должны настроить из коробки, обязано быть дефолтом
подпакетов, а не кодом метапакета. Это требование адресовано P3.3 (состав install-команды)
и P3.4 (дефолты провайдеров).

### Режим локальной разработки: path repositories

**Варианты:** (а) `repositories: path packages/*` с пином версий в `options.versions`
(конвенция azguard — так сегодня и записан корневой `composer.json`); (б)
`repositories: path packages/*` с `options.symlink: true` и требованием подпакетов как
`@dev` (конвенция vaulter).

**Выбор:** **(б) `symlink: true` + `@dev`.**

**Обоснование:** документация composer фиксирует поведение дословно — «The local package
will be symlinked if possible», а `"symlink": false` форсирует зеркалирование, полезное
«when deploying or generating package from a monolithic repository». Для монорепо, в
котором `10` пакетов правятся одной волной переезда (P7), нужен именно симлинк: правка в
`packages/core` обязана быть видна `packages/forum` немедленно, без промежуточного шага.

**Цена альтернативы:** (а) даёт воспроизводимый `composer.lock` и точное соответствие тому,
что увидит консьюмер после публикации, — но платит оговоркой, зафиксированной дословно:
«Composer will not update the package unless you change the `version` field». То есть при
пине версий локальная разработка НЕ подхватывает изменения соседнего пакета без ручного
бампа версии — на монорепо в разгар переезда это означает молча устаревшую сборку и
«починил, а не работает». Цена ВЫБРАННОГО варианта: `@dev`-констрейнты требуют
`minimum-stability: dev` + `prefer-stable: true` в корне (уже так) и делают корневой
`composer.lock` непригодным как доказательство того, что опубликованная комбинация версий
собирается; такое доказательство обязан давать отдельный CI-job «установка метапакета из
Packagist» — адресат **P5.4** (коридор поддерживаемых версий и матрица), для формы обоих
путей установки см. раздел 3.2.

---

## 3. Метапакет, composer-граф и локальная разработка

### 3.1. Метапакет «батарейки включены»

**Артефакт.** `packages/meta/composer.json` — единственный файл пакета
(`"type": "metapackage"`, кода и autoload'а нет).

```json
{
    "name": "axioma-studio/chatom",
    "description": "chatom — batteries-included chat for Laravel: engine + delivery (realtime & webhooks) + attachments + presence.",
    "type": "metapackage",
    "license": "MIT",
    "require": {
        "php": "^8.2",
        "axioma-studio/chatom-core": "self.version",
        "axioma-studio/chatom-delivery": "self.version",
        "axioma-studio/chatom-attachments": "self.version",
        "axioma-studio/chatom-presence": "self.version"
    }
}
```

**Состав и почему именно он.** Метапакет даёт ядро плюс три слоя, названные обязательным
условием `УСЛ-1`: доставку (realtime + webhooks), вложения и presence. `chatom-search` и
`chatom-push` в него НЕ входят: поиск по умолчанию закрыт `NullSearchDriver` в ядре и
промышленный режим требует внешнего движка (то есть решения консьюмера, а не «батарейки»),
а у push реальных драйверов `0` — включать в сборку по умолчанию пакет, который ничего не
доставляет, значит обещать работающие уведомления, которых нет. Оба остаются `suggest`-ами
ядра (раздел 3.3). Состав `УСЛ-1` здесь ИСПОЛНЯЕТСЯ, а не пересматривается: расширение
состава метапакета есть решение уровня P1.4 и потребовало бы D-записи.

### 3.2. Два пути установки — проверяемой формой

Формулировка «метапакет обеспечивает батарейки» без команды и наблюдаемого результата не
принимается (она и есть R12). Оба пути описаны командой:

**Путь «батарейки включены»**

```
composer require axioma-studio/chatom
```

*Наблюдаемый результат:* установлены `chatom-core`, `chatom-delivery`, `chatom-attachments`,
`chatom-presence` одной версии; после `php artisan chatom:install` и настройки
broadcast-соединения отправка сообщения порождает broadcast-событие и доставку вебхука,
загрузка файла проходит через `StorageDriver`, `presence`/`typing`-роуты отвечают.
*Чем доказывается:* интеграционный бутстрап «метапакет установлен» — Testbench-сьюта,
регистрирующая провайдеры всех четырёх пакетов и проходящая сценарий «канал → сообщение →
broadcast → вебхук → вложение → typing» end-to-end. Проектирует **P5.1**, включает в CI
**P7**.

**Путь «голый движок»**

```
composer require axioma-studio/chatom-core
```

*Наблюдаемый результат:* установлено только ядро; `composer show --tree` не содержит ни
одного пакета `chatom-*` сверх ядра, а `chatom.drivers.*` резолвится целиком на
реализациях без внешней инфраструктуры (`NullBroadcastDriver`, `NullStorageDriver`,
`NullPushDriver`, `NullSearchDriver`, `ArrayPresenceStore`); сценарий «комментарии к
сущности» (создание канала, отправка, лента, реакция, упоминание) проходит end-to-end при
нуле очередей, файловых дисков, Redis и внешних поисковых движков.
*Чем доказывается:* бутстрап «ядро в одиночестве» (`УСЛ-3`) — отдельная папка в
`packages/core/tests` со своим `TestCase`, отдельный CI-job; провал job блокирует релиз
(`КРИТ-2`). Проектирует **P5.1**, включает в CI **P7**.

### 3.3. Composer-граф

**Направление — только вниз.** Метапакет → ядро и слои; слой → ядро; extension-пакет →
ядро (и, где домен требует, — соседний слой); ядро → никуда. Обратной записи (ядро требует
свой feature-пакет) не существует и существовать не может — это инвариант `L2`
`root/layering-rules.md`, проверяемый командой (раздел «Числа», C2).

```
axioma-studio/chatom  (метапакет)
├── axioma-studio/chatom-core        ← php + illuminate/* и ничего сверх (КРИТ-1)
├── axioma-studio/chatom-delivery    → chatom-core
├── axioma-studio/chatom-attachments → chatom-core
└── axioma-studio/chatom-presence    → chatom-core

вне метапакета, ставятся отдельно:
    axioma-studio/chatom-search      → chatom-core
    axioma-studio/chatom-push        → chatom-core
    axioma-studio/chatom-forum       → chatom-core
    axioma-studio/chatom-poll        → chatom-core
    axioma-studio/chatom-voice       → chatom-core + chatom-attachments
```

**Форма констрейнта — потребляется из P2.7, заново не выбирается.** Решение
`root/contracts/semver-policy.md` §5 дословно: «**Решение: lockstep.** Все пакеты монорепо
(ядро, пять новых feature-пакетов границы D11 и существующие `forum`, `poll`, `voice`)
версионируются ОДНИМ номером; констрейнт подпакета на ядро и на соседа — `self.version`;
публикация идёт split-workflow на общий тег». Composer-форма этого решения:

| Что | Форма | Где |
|---|---|---|
| Констрейнт подпакета на ядро | `"axioma-studio/chatom-core": "self.version"` | `require` каждого PKG-03…PKG-10 |
| Констрейнт подпакета на соседа | `"axioma-studio/chatom-attachments": "self.version"` | `require` PKG-10 (единственное ребро) |
| Констрейнт метапакета | `self.version` на все четыре | `require` PKG-01 |
| Ветка разработки | `"extra": {"branch-alias": {"dev-main": "0.1.x-dev"}}` — одинаково во ВСЕХ пакетах | каждый `composer.json` |
| Синхронность тегов | один тег монорепо → split → одноимённые теги во всех зеркалах | workflow, форма — P8.3 |

Разъезд версий невозможен по построению: `self.version` не даёт собрать `chatom-forum`
версии `X` с ядром версии `Y`. Цена lockstep (пакет без изменений всё равно получает тег)
названа в P2.7 и здесь не пересматривается.

**Инвариант ядра `КРИТ-1`.** `require` ядра содержит только `php` и `illuminate/*`.
Сегодняшнее значение — `0` зависимостей сверх (команда — раздел «Числа»), и переезд обязан
это СОХРАНИТЬ. Отдельная строка: `illuminate/queue` в `require` ядра сегодня имеет
единственного потребителя — `packages/core/src/Jobs/DeliverWebhook.php`, который уезжает в
`chatom-delivery` вместе с M-09; после переезда `illuminate/queue` обязан быть удалён из
`require` ядра, а не оставлен «на всякий случай». Проверка гейтом CI — фаза P7; форма
проверки — раздел «Числа», C2/C6.

**`suggest` ядра — с содержательным текстом на каждый слой.** Ядро знает о слоях только
через `suggest` и контракты-швы; текст обязан говорить, ЧТО именно даёт пакет, а не
называть его:

```json
"suggest": {
    "axioma-studio/chatom-delivery": "Realtime broadcasting (Echo/Reverb/Pusher/Redis) and outgoing webhooks with a transactional outbox — without it chatom.drivers.broadcast stays on the null driver.",
    "axioma-studio/chatom-attachments": "File attachments: upload endpoint, attachment table and a Flysystem-backed storage driver for chatom.drivers.storage.",
    "axioma-studio/chatom-presence": "Online presence and typing indicators backed by cache or Redis, plus the presence/typing endpoints.",
    "axioma-studio/chatom-search": "Message search: a database-backed search driver for chatom.drivers.search and the search endpoint.",
    "axioma-studio/chatom-push": "Offline push notifications pipe for chatom.drivers.push (bring your own FCM/APNs driver).",
    "axioma-studio/chatom-forum": "Forum on top of chatom panels: topics, voting, moderation and ranking.",
    "axioma-studio/chatom-poll": "Polls as an interactive document extension.",
    "axioma-studio/chatom-voice": "Voice messages as a document extension (requires chatom-attachments)."
}
```

**Три кросс-пакетных ребра из P1.4 — в composer-форме.** `root/core-boundary.md` §8
называет три ребра между опциональными пакетами и требует на каждое «объявленного `require`
либо `suggest`». Форма выбрана по факту того, где живёт контракт:

| Ребро (P1.4 §8) | Composer-форма | Почему такая |
|---|---|---|
| `chatom-voice` → `chatom-attachments` | **`require`** `self.version` | `VoiceServiceProvider` биндит `AttachmentProbe` → `FfprobeAttachmentProbe`; сам контракт `CON-06 AttachmentProbe` уезжает во вложения, поэтому без пакета voice не собирается |
| `chatom-push` → presence | **`suggest`** (не `require`) | пайп читает `PresenceStore` — контракт `CON-20`, остающийся В ЯДРЕ как ось `chatom.drivers.presence`; зависимости от пакета `chatom-presence` у push нет, есть зависимость от ядра. Без `chatom-presence` ось резолвится на `ArrayPresenceStore`, и пайп работает |
| `chatom-presence` → broadcast | **`suggest`** (не `require`) | `TypingService` публикует через `BroadcastDriver` — контракт `CON-09`, остающийся В ЯДРЕ; реальный драйвер даёт `chatom-delivery`, без него ось резолвится на `NullBroadcastDriver` и typing не вещается, но пакет собирается |

Поправка к §8 записана явно: два из трёх рёбер — не зависимости между пакетами, а
зависимости от объявленной оси ЯДРА. Исход P1.4 (адрес модулей) от этого не меняется,
поэтому D-записи со `supersedes` не требуется.

### 3.4. Локальная разработка и корневой `composer.json`

Целевая форма корня (изменения относительно `45e14d5` — по выбору «режим path-repositories»
раздела 2):

```json
{
    "name": "axioma-studio/chatom-monorepo",
    "type": "project",
    "require": {
        "php": "^8.2",
        "axioma-studio/chatom": "@dev",
        "axioma-studio/chatom-search": "@dev",
        "axioma-studio/chatom-push": "@dev",
        "axioma-studio/chatom-forum": "@dev",
        "axioma-studio/chatom-poll": "@dev",
        "axioma-studio/chatom-voice": "@dev"
    },
    "repositories": [
        { "type": "path", "url": "packages/*", "options": { "symlink": true } }
    ],
    "minimum-stability": "dev",
    "prefer-stable": true
}
```

Корень требует метапакет (он подтягивает ядро, доставку, вложения и presence) плюс те
пакеты, которых в метапакете нет. Блок `options.versions` из сегодняшнего корня удаляется —
именно он несёт оговорку «Composer will not update the package unless you change the
`version` field». Корневой `require-dev`, composer scripts и агрегатор `check` остаются
формой корня; их состав (гейты, пороги) — предмет **P5.3–P5.4**, здесь не решается.

### 3.5. Обязательные условия и критерии, относящиеся к структуре, — в проверяемой форме

| Тег | Что обязано быть верно | Команда проверки | Ожидаемое | Держит |
|---|---|---|---|---|
| `УСЛ-1` | Метапакет существует, имя `axioma-studio/chatom` принадлежит ему, состав — ядро + три слоя, констрейнт `self.version` | `python3 -c "import json;d=json.load(open('packages/meta/composer.json'));print(d['name'],d['type'],sorted(k for k in d['require'] if k!='php'),set(v for k,v in d['require'].items() if k!='php'))"` | `axioma-studio/chatom metapackage [chatom-attachments, chatom-core, chatom-delivery, chatom-presence] {'self.version'}` | P7 (переезд), гейт CI — P5.4 |
| `УСЛ-1` (вендор) | Вендор всех пакетов монорепо един | `python3 -c "import json,glob;print(len([1 for f in glob.glob('packages/*/composer.json') if not json.load(open(f))['name'].startswith('axioma-studio/')]))"` | `0` (сегодня `3`) | P7 (переезд) |
| `УСЛ-5` | Ядро не имеет ни одного `use` из пространств имён feature-пакетов | `grep -rn 'Chatom\\(Forum|Poll|Voice|Delivery|Attachments|Presence|Search|Push)' packages/core/src \| wc -l` | `0` | arch-тест — P5.2 |
| `L2` | `require` ядра не содержит собственных пакетов монорепо | `python3 -c "import json;print(len([k for k in json.load(open('packages/core/composer.json'))['require'] if k.startswith('axioma-studio/')]))"` | `0` | arch/CI-гейт — P5.2 |
| `КРИТ-1` | Ядро требует только `php` и `illuminate/*` | `python3 -c "import json;d=json.load(open('packages/core/composer.json'));print(len([k for k in d['require'] if k!='php' and not k.startswith('illuminate/')]))"` | `0` (сегодня `0` — инвариант обязан пережить переезд) | гейт CI — P7 |
| `КРИТ-1` (очередь) | После переезда M-09 ядро не требует `illuminate/queue` | `python3 -c "import json;print('illuminate/queue' in json.load(open('packages/core/composer.json'))['require'])"` | `False` (сегодня `True`) | P7 (переезд), гейт — P5.2 |
| `STRUCT-2` | Split-workflow существует и включён гейтом | `find .github/workflows -maxdepth 1 -name 'split*.yml' \| wc -l` | `1` (сегодня `0`) | форма шага — P8.3 |
| `STRUCT-3` | У каждого пакета есть собственная сьюта | `find packages -maxdepth 2 -type d -name tests \| wc -l` | `10` (сегодня `0`) | P7.2 (переезд), P5.1 (бутстрапы) |

`УСЛ-2` (открытый pipeline с объявленными позициями), `УСЛ-3` (тест «ядро в одиночестве») и
`УСЛ-4` (реакции/упоминания/пины в ядре) структурой не держатся — их адресаты P2.6, P5.1 и
P5.2 соответственно; здесь они названы только для полноты обхода `УСЛ-1…5`.

---

## 4. Namespace-схема пакетов

> Раздел произведён item'ом **P3.2** вместе с ADR `root/adr/0001-package-structure-canon.md`.
> Правило раскладки ВНУТРИ пакета решает ADR (правила `К-1`…`К-10`); здесь — адреса:
> какой root-namespace какому каталогу принадлежит и по какому правилу именуется вложенный.

### 4.1. Root-namespace каждого пакета и PSR-4

Правило `К-6` ADR: root-namespace объявляется PSR-4 и указывает ровно на `src/`; вложенный
namespace ТОЖДЕСТВЕН пути от `src/`. Каталог пакета в монорепо совпадает с суффиксом его
Packagist-имени (`axioma-studio/chatom-delivery` → `packages/delivery`), кроме метапакета:
его каталог `packages/meta`, потому что суффикса в имени `axioma-studio/chatom` нет.

Строка `NS-NN` соответствует строке `PKG-NN` таблицы 1.2 один в один; собственный
префикс введён, чтобы автоматические проверки таблицы пакетов (Validation P3.1, клаузы 2–3)
считали только её строки и не ловили эту.

| ID | Пакет (Packagist) | Root-namespace | Каталог кода | PSR-4-запись `autoload` | Namespace сьюты (`autoload-dev`) |
|---|---|---|---|---|---|
| NS-01 | `axioma-studio/chatom` | нет — `type: metapackage`, кода не несёт | `packages/meta` | отсутствует: в каталоге только `composer.json` | отсутствует |
| NS-02 | `axioma-studio/chatom-core` | `Chatom\` | `packages/core/src` | `"Chatom\\": "src/"` | `Chatom\Tests\` → `packages/core/tests/` |
| NS-03 | `axioma-studio/chatom-delivery` | `Chatom\Delivery\` | `packages/delivery/src` | `"Chatom\\Delivery\\": "src/"` | `Chatom\Delivery\Tests\` → `packages/delivery/tests/` |
| NS-04 | `axioma-studio/chatom-attachments` | `Chatom\Attachments\` | `packages/attachments/src` | `"Chatom\\Attachments\\": "src/"` | `Chatom\Attachments\Tests\` → `packages/attachments/tests/` |
| NS-05 | `axioma-studio/chatom-presence` | `Chatom\Presence\` | `packages/presence/src` | `"Chatom\\Presence\\": "src/"` | `Chatom\Presence\Tests\` → `packages/presence/tests/` |
| NS-06 | `axioma-studio/chatom-search` | `Chatom\Search\` | `packages/search/src` | `"Chatom\\Search\\": "src/"` | `Chatom\Search\Tests\` → `packages/search/tests/` |
| NS-07 | `axioma-studio/chatom-push` | `Chatom\Push\` | `packages/push/src` | `"Chatom\\Push\\": "src/"` | `Chatom\Push\Tests\` → `packages/push/tests/` |
| NS-08 | `axioma-studio/chatom-forum` | `Chatom\Forum\` | `packages/forum/src` | `"Chatom\\Forum\\": "src/"` | `Chatom\Forum\Tests\` → `packages/forum/tests/` |
| NS-09 | `axioma-studio/chatom-poll` | `Chatom\Poll\` | `packages/poll/src` | `"Chatom\\Poll\\": "src/"` | `Chatom\Poll\Tests\` → `packages/poll/tests/` |
| NS-10 | `axioma-studio/chatom-voice` | `Chatom\Voice\` | `packages/voice/src` | `"Chatom\\Voice\\": "src/"` | `Chatom\Voice\Tests\` → `packages/voice/tests/` |

**Что меняется относительно `45e14d5`.** Root-namespace'ы четырёх существующих пакетов
(`Chatom\`, `Chatom\Forum\`, `Chatom\Poll\`, `Chatom\Voice\`) НЕ меняются — переименование
пакета `axioma-studio/chatom` → `axioma-studio/chatom-core` (`STRUCT-1`) трогает
composer-имя, а не PHP-namespace, и это разные строки `SEM-22`. Меняется только
`autoload-dev`: сегодня сьюта одна и живёт в корне монорепо
(`"Chatom\\Tests\\": "tests/"`, `find packages -maxdepth 2 -type d -name tests | wc -l` →
`0` на `45e14d5`), целевое состояние — сьюта в каждом пакете (`STRUCT-3`), поэтому запись
`Chatom\Tests\` переезжает с `tests/` на `packages/core/tests/`, а девять пакетов получают
собственную. Запись `Chatom\Database\Factories\` → `packages/core/database/factories/`
остаётся у ядра; фабрики уезжающих моделей едут вместе со своими моделями — состав фабрик
решает P4, адрес их namespace выводится этим правилом.

### 4.2. Правило именования вложенного namespace

1. **Технический сегмент первого уровня** — только из закрытого перечня `DIR-*` ADR
   (`Models`, `Services`, `Contracts`, `Http`, `Drivers`, `Handlers`, `Testing`, …).
   Синоним разрешённого имени запрещён правилом `К-7` (нет `Commands\` вместо
   `Console\Commands\`, нет `Helpers\` вместо `Support\`).
2. **Доменный сегмент второго уровня** — термин `root/glossary.md` раздела 1 в PascalCase и
   множественном числе: `Chatom\Models\Channels\`, `Chatom\Services\Messages\`,
   `Chatom\Contracts\Reactions\`.
3. **Термин, запрещённый словарём** (`root/glossary.md` раздел 3 — `Room`, `Conversation`,
   `Participant`, `Plugin`, `Addon`, `Topic` в ядре), сегментом namespace не появляется.
   Feature-пакет вправе называть СВОЮ проекцию своим словарём (`Chatom\Forum\Models\Topics\`
   легален — форум владеет термином `topic`), но переопределять имя ядра не вправе.
4. **Кросс-слойная доменная подсистема** даёт сегмент первого уровня по правилу `К-4`:
   `Chatom\Content\`, целевые `Chatom\ChannelTypes\`, `Chatom\Extensions\`.
5. **Namespace тестов** зеркалит namespace кода с вставкой `Tests` сразу после
   root-namespace: `Chatom\Tests\Feature\Channels\`, `Chatom\Forum\Tests\Unit\Votes\`.

### 4.3. Целевые namespace'ы того, что пересекает границу пакета

Строка появляется только там, где D11 переносит класс между пакетами и потому МЕНЯЕТСЯ
FQCN. Состав переносимого — `root/core-boundary.md` §3 (здесь не переоткрывается), адрес
внутри пакета-получателя — правило `К-1`/`К-2` ADR.

| Что уезжает (модуль) | Пакет-получатель | Namespace-корень получателя | Пример: сегодня → цель |
|---|---|---|---|
| M-06 вложения | `chatom-attachments` | `Chatom\Attachments\` | `Chatom\Models\Attachments\Attachment` → `Chatom\Attachments\Models\Attachment`; `Chatom\Drivers\Storage\FlysystemStorageDriver` → `Chatom\Attachments\Drivers\Storage\FlysystemStorageDriver` |
| M-07 presence и typing | `chatom-presence` | `Chatom\Presence\` | `Chatom\Services\Presence\TypingService` → `Chatom\Presence\Services\TypingService`; `Chatom\Presence\RedisPresenceStore` → `Chatom\Presence\Drivers\RedisPresenceStore` |
| M-08 поиск | `chatom-search` | `Chatom\Search\` | `Chatom\Services\Messages\SearchService` → `Chatom\Search\Services\SearchService`; `Chatom\Drivers\Search\DatabaseSearchDriver` → `Chatom\Search\Drivers\DatabaseSearchDriver` |
| M-09 outbox и вебхуки, M-10 broadcast | `chatom-delivery` | `Chatom\Delivery\` | `Chatom\Models\Webhooks\OutboxMessage` → `Chatom\Delivery\Models\Outbox\OutboxMessage` (утечка `TERM-06`, строка 5.2); `Chatom\Jobs\DeliverWebhook` → `Chatom\Delivery\Jobs\DeliverWebhook`; `Chatom\Broadcasting\BroadcastDomainEvents` → `Chatom\Delivery\Listeners\BroadcastDomainEvents` |
| M-11 push | `chatom-push` | `Chatom\Push\` | `Chatom\Pipeline\Pipes\NotifyOfflineMembers` → `Chatom\Push\Pipeline\Pipes\NotifyOfflineMembers`; `Chatom\Data\Messages\PushNotificationData` ОСТАЁТСЯ в ядре по `REV-05` |

**Оговорка `REV-05`, потребляемая, а не переоткрываемая:** тип, входящий в сигнатуру
контракта, который остался в ядре объявленной осью, остаётся в ядре вместе с ним —
`PushNotificationData` в ядре, хотя `root/core-boundary.md` §3 числит его в составе
`chatom-push`. Правило принадлежит P2.1; здесь оно только применено к адресу файла.

---

## 5. Вердикт по фактической раскладке и доменные утечки

### 5.1. Вердикт на каждую директорию верхнего уровня

Вердикт — ровно одно из `keep` / `rename` / `move` / `drop`. Строк — `42`, ровно столько,
сколько директорий верхнего уровня во всех пакетах на `45e14d5`
(`ls -d packages/*/src/*/ | wc -l` → `42`, из них `21` в ядре). `keep` не означает «так уже
разложено»: у каждой строки записано, какому правилу ADR каталог соответствует и что с ним
происходит при выносе модулей по D11.

| Директория на 45e14d5 | Пакет | Вердикт | Целевой адрес | Обоснование |
|---|---|---|---|---|
| Broadcasting | core | move | `packages/delivery/src/Listeners/` (`Chatom\Delivery\Listeners\`) | Каталог несёт один класс — подписчик событий `BroadcastDomainEvents` (packages/core/src/Broadcasting/BroadcastDomainEvents.php:54), уезжающий с M-10 целиком. В пакете-получателе он становится слоем `Listeners/` (DIR-14), а не собственным именем: заводить директорию под один класс — прямое расширение закрытого перечня (`К-2`) |
| Console | core | keep | без изменений, `Console/Commands/` | Слой DIR-15. Каталог переживает вынос: из `6` команд ядро сохраняет `4`, уезжают `chatom:relay` и `chatom:prune` с M-09 (`root/core-boundary.md` §2) — наполнение привязано к домену, имя слоя нет. Вердикты по самим командам и канон их именования — P3.3 |
| Content | core | keep | без изменений | Экземпляр DIR-24: три условия `К-4` выполнены одновременно — три роли классов (VO `ChatomDocument` packages/core/src/Content/ChatomDocument.php:22, валидатор packages/core/src/Content/DocumentValidator.php:43, рендерер packages/core/src/Content/PlainTextRenderer.php:24), модуль M-16 остаётся в ядре целиком (D11 п. 2), публичный вход объявлен (`SEM-04`) |
| Contracts | core | keep | без изменений | DIR-02 — единственный адрес поверхности `SEM-01`; из `21` контракта границу пересекают `2` (`CON-06`, `CON-07`), остальные `19` остаются, поэтому слой не пустеет и не переезжает |
| Data | core | keep | без изменений | DIR-04. `Data/Attachments/` уезжает с M-06, `Data/Messages/PushNotificationData` ОСТАЁТСЯ вопреки `root/core-boundary.md` §3 — по `REV-05` (значимый тип объявленной оси) |
| Drivers | core | keep | без изменений; принимает `Presence/` | DIR-20 — адрес реализаций объявленных осей. В ядре остаются `4` Null-реализации плюс приходящий из `Presence/` `ArrayPresenceStore`; реальные драйверы уезжают в свои пакеты. Каталог и есть материализация правила «ось остаётся в ядре объявлением» (`root/core-boundary.md` §1) |
| Enums | core | keep | без изменений | DIR-05. `Enums/Attachments/` и `Enums/Webhooks/` уезжают со своими доменами; форумные кейсы в `ChannelAction` — не адрес каталога, а состав enum (`Ф-4`, адресат P1.5, разрешение `NEW-03`) |
| Events | core | keep | без изменений | DIR-06. `16` событий из `19` остаются, три presence-события уезжают с M-07; `SEM-05` замораживает FQCN событий, поэтому переименование слоя было бы ломающим без выигрыша |
| Exceptions | core | keep | без изменений | DIR-07. `SEM-18` замораживает FQCN и иерархию исключений — слой обязан сохранить адрес; уезжают `Exceptions/Attachments/*` и `Exceptions/Drivers/StorageDriverUnavailableException` вместе с M-06 |
| Facades | core | keep | без изменений | DIR-16. Фасад — объявленная точка входа консьюмера (`root/contracts/public-surface.md` §6), с правилом паритета докблока (§8); один фасад на менеджер, каталог остаётся одноклассовым сознательно |
| Http | core | keep | без изменений; allowlist `К-5` | DIR-08 и единственное вложенное зеркало слоёв в ядре (`Controllers/ Requests/ Resources/ Middleware/ UserResolution/`). Зеркалит слои ТРАНСПОРТА, собственных контрактов не заводит, поэтому оформляется поимённым элементом allowlist'а arch-теста, а не отключением проверки |
| Jobs | core | move | `packages/delivery/src/Jobs/` (`Chatom\Delivery\Jobs\`) | Единственный класс каталога `DeliverWebhook` (packages/core/src/Jobs/DeliverWebhook.php:42) — единственный потребитель `illuminate/queue` в ядре; после переезда M-09 наличие каталога в ядре означало бы нарушенный `КРИТ-1` («ядро требует только `php` и `illuminate/*`» в части очереди — `C6`) |
| Models | core | keep | без изменений | DIR-03. Из `10` моделей остаются `6` (по составу таблиц ядра), четыре уезжают; `Models/Concerns/` — правило `К-3.4` (трейт живёт в слое, классы которого его применяют) |
| Panels | core | keep | без изменений | DIR-18. Механизм расширения M-12 (контр-тест границы), вложенного зеркала не требует: `6` файлов, собственных публичных контрактов нет — условие `К-5` не срабатывает |
| Pipeline | core | keep | без изменений | DIR-19. `9` ядровых пайпов остаются, `5` уезжают в пакеты на объявленные позиции (`УСЛ-2`, `root/core-boundary.md` §4); открытость конвейера — структурное следствие варианта C, и слой обязан пережить вынос своих пайпов |
| Policies | core | keep | без изменений | DIR-12. Политики ядра суть база наследования для панельного override (`EXT-11`), поэтому их адрес входит в поверхность; резолвер стоит рядом с политиками, а не в `Support/` |
| Presence | core | move | `Drivers/Presence/` в ядре (`ArrayPresenceStore`) и `packages/presence/src/Drivers/` (`Chatom\Presence\Drivers\`) для cache- и redis-реализаций | Правило `К-3.5`: реализации объявленной оси живут в `Drivers/<Шов>/`. Presence — пятая ось `chatom.drivers.presence`, и её реализации единственные стоят вне `Drivers/`; асимметрия ничем не объявлена и делает правило непроверяемым. Цена переезда — строка 5.3 |
| Repositories | core | keep | без изменений | DIR-09. Шов подмены хранения `EXT-12` (шесть контрактов биндятся `bind()`, не `singleton`); `Repositories/Attachments/` уезжает с M-06 |
| Schema | core | keep | без изменений | DIR-17. Построитель формы панельных таблиц и реализации `IdStrategy` — механизм M-17, остающийся в ядре по контр-тесту; миграций каталог не несёт (они в `database/migrations/`), что и есть его граница |
| Services | core | keep | без изменений | DIR-10. Уезжают `Services/Attachments/`, `Services/Presence/`, `Services/Webhooks/` и `Services/Messages/SearchService`; остальные домены остаются, слой сохраняет доменную группировку |
| Support | core | keep | остаётся ОДИН класс — `Config` | DIR-23 в целевом составе. Сегодня каталог смешивает инфраструктурное с доменным (`8` файлов, из них `1` инфраструктурный) — заготовка запрещённой формы `Ф-1`; `Support\Config` остаётся здесь, потому что его FQCN поимённо заморожен `SEM-04`, а `7` доменных классов уезжают строками 5.2 |
| Actions | forum | keep | без изменений | DIR-11 — слой мутаций «одна мутация, один класс» (`CreateTopicAction` packages/forum/src/Actions/Topics/CreateTopicAction.php:43). Форум единственный носитель слоя, и это правильно: ядро мутирует через сервисы, форум — через команды с DTO |
| Console | forum | keep | без изменений | DIR-15. Одна команда `chatom:forum:rerank`; целевое ИМЯ команды решает канон именования P3.3, адрес каталога — здесь |
| Data | forum | keep | без изменений | DIR-04 — командные DTO на каждый Action плюс проекции ранжирования и голосов; слой и доменная подпапка соответствуют `К-1` |
| Enums | forum | keep | без изменений | DIR-05. Собственные enum'ы форума — законный случай `К-6` п. 3: пакет владеет своим словарём, пока не переопределяет термин ядра |
| Exceptions | forum | keep | без изменений | DIR-07, один класс; каталог обязан существовать даже при одном классе, иначе исключение уедет в чужой слой |
| Http | forum | keep | без изменений | DIR-08 с тем же вложенным зеркалом транспорта; `Http/Concerns/` — правило `К-3.4`. Дефект НАСЛЕДОВАНИЯ от `Chatom\Http\Controllers\Controller` (форма `F4` `root/layering-rules.md` §4) адресом каталога не лечится — адресат P7 |
| Listeners | forum | keep | без изменений | DIR-14 — подписчики событий ядра; форум единственный носитель слоя, и он же образец для `chatom-delivery`, куда переезжает `BroadcastDomainEvents` |
| Models | forum | keep | подпапка `Models/Panel/` — строка 5.2 | DIR-03. Слой верен, группировка второго уровня нарушает `Ф-3` (техническое имя вместо доменного) — вердикт по подпапке в разделе утечек, а не по слою |
| Panels | forum | keep | без изменений | DIR-18. `ForumPanelProvider` (packages/forum/src/Panels/ForumPanelProvider.php:41) — доказательный потребитель `EXT-02` и единственное доказательство расширяемости (D1) |
| Pipeline | forum | keep | без изменений | DIR-19. Пайп форума встраивается в объявленную позицию конвейера ядра; `Pipeline/Concerns/` — `К-3.4` |
| Repositories | forum | keep | без изменений | DIR-09, `23` read/store-репозитория с доменной группировкой — самый крупный слой монорепо и потому главный аргумент за доменную подпапку (`A-2` ADR) |
| Schema | forum | keep | без изменений | DIR-17. Шесть построителей таблиц форума, использующих `IdStrategyResolver` ядра (`EXT-06`) — законная точка расширения, а не обращение во внутренности |
| Services | forum | keep | без изменений | DIR-10 с доменной группировкой на `9` доменов; эвалюаторы (`ForumTopicAuthorization`) отделены от мутаций (`Actions/`) — ровно различение `К-3.3` |
| Data | poll | keep | без изменений | DIR-04. Пакет из `8` файлов несёт `4` директории — соответствие `К-2` (перечень есть множество разрешённых имён, а не обязательный скелет) |
| Handlers | poll | keep | без изменений | DIR-21 — реализация обработчика объявленного реестра `EXT-04` (`PollHandler` packages/poll/src/Handlers/PollHandler.php:46); отличается от `Drivers/` тем, что обрабатывает УЗЕЛ документа, а не реализует инфраструктурный шов (`К-3.6`) |
| Models | poll | keep | без изменений | DIR-03 — модели child-таблицы расширения, построенной публичным `PanelTablesBuilder::createExtensionTable` (`EXT-15`) |
| Schema | poll | keep | без изменений | DIR-17 — построитель собственной child-таблицы; пакет не трогает таблицы ядра (инвариант `L4` соблюдается) |
| Data | voice | keep | без изменений | DIR-04 — payload узла документа render-only расширения |
| Exceptions | voice | keep | без изменений | DIR-07 — доменное исключение недоступности внешнего бинаря; наследование от базового исключения пакета обязательно по `К-2` |
| Probes | voice | rename | `packages/voice/src/Drivers/` (`Chatom\Voice\Drivers\FfprobeAttachmentProbe`) | `FfprobeAttachmentProbe` (packages/voice/src/Probes/FfprobeAttachmentProbe.php:39) — реализация объявленного контракт-bind-шва ядра `EXT-08`, то есть ровно случай DIR-20. Имя `Probes/` есть имя ОДНОЙ подсистемы одного пакета: принять его в перечень значит открыть перечень на имя каждого шва каждого пакета — кластер C пре-мортема. Цена: смена FQCN одного класса в feature-пакете до `1.0.0`; консьюмер его не называет — бинд делает `VoiceServiceProvider` |
| Testing | voice | keep | без изменений | DIR-22 — единственный `Testing/`-фейк монорепо (`FakeAttachmentProbe` packages/voice/src/Testing/FakeAttachmentProbe.php:22), объявленный гарантией шва `EXT-08`. Именно он делает сьюту герметичной без `ffprobe`, поэтому каталог не только законен, но и обязателен |

### 5.2. Доменные утечки: класс стоит не в своём слое либо не в своём пакете

Строка фиксирует расхождение и АДРЕСАТА работ. Ни одна строка не исполняется этим item'ом:
целевое состояние здесь, пофайловый дифф и порядок — P3.5, правка кода — P7.

| Класс | Где сейчас | Почему утечка | Целевой адрес | Адресат работ |
|---|---|---|---|---|
| `ChannelTypeRegistry` | packages/core/src/Support/ChannelTypeRegistry.php:14 | Реестр типов каналов есть домен M-13 и объявленная ось `EXT-03`, а `Support/` по DIR-23 несёт только классы без домена | `ChannelTypes/ChannelTypeRegistry` (`Chatom\ChannelTypes\`) — экземпляр DIR-24 | P3.5 (дифф и порядок) → P7.2 (переезд) |
| `ChannelTypePresets` | packages/core/src/Support/ChannelTypePresets.php:26 | Пресеты грантов — правило домена типов каналов, а не утилита пакета | `ChannelTypes/ChannelTypePresets` | P3.5 → P7.2 |
| `ChannelTypeDefinition` | packages/core/src/Support/ChannelTypeDefinition.php:19 | VO с ПОВЕДЕНИЕМ (`allows(role, action)`) — по `К-3.2` живёт в доменной папке подсистемы, а не в `Support/` и не в `Data/` | `ChannelTypes/ChannelTypeDefinition` | P3.5 → P7.2 |
| `ExtensionRegistry` | packages/core/src/Support/ExtensionRegistry.php:27 | Реестр типов расширений есть домен M-15 и ось `EXT-04`, он же allowlist записи документа — центральный механизм, а не утилита | `Extensions/ExtensionRegistry` (`Chatom\Extensions\`) — экземпляр DIR-24 | P3.5 → P7.2 |
| `ExtensionPresets` | packages/core/src/Support/ExtensionPresets.php:23 | Встроенные пресеты узлов документа — состав домена расширений | `Extensions/ExtensionPresets` | P3.5 → P7.2 |
| `ExtensionTypeDefinition` | packages/core/src/Support/ExtensionTypeDefinition.php:24 | VO определения типа расширения (`storage`, `handler`, `payload`) — то же различение `К-3.2` | `Extensions/ExtensionTypeDefinition` | P3.5 → P7.2 |
| `NullAttachmentProbe` | packages/core/src/Support/Attachments/NullAttachmentProbe.php:18 | Реализация контракт-bind-шва `EXT-08` стоит в `Support/`, тогда как её контракт `CON-06` уезжает в `chatom-attachments` (вердикт P2.1) и сам класс назван в составе уезжающего пакета | `packages/attachments/src/Drivers/NullAttachmentProbe` (`Chatom\Attachments\Drivers\`) | P3.5 → P7.2; синхронизация `SEM-23` — ниже |
| `OutboxMessage` | packages/core/src/Models/Webhooks/OutboxMessage.php:29 | `TERM-06` глоссария, адресованный ИМЕННО сюда: журнал исходящих по D11 п. 3 есть ОБЩИЙ журнал доставки для вещания и вебхуков, а доменная подпапка `Webhooks/` уже сузила смысл механизма до одной из двух его веток | `packages/delivery/src/Models/Outbox/OutboxMessage` (`Chatom\Delivery\Models\Outbox\`); имя таблицы `chatom_outbox` НЕ меняется — она уже названа общо | P3.5 → P7.2; вердикт по `TERM-06` закрыт здесь |
| `ForumChannel`, `ForumMember`, `ForumMessage`, `ForumReaction`, `ForumMention`, `ForumAttachment` | packages/forum/src/Models/Panel/ForumChannel.php:19 и пять соседних файлов | Форма `Ф-3`: доменная подпапка названа МЕХАНИЗМОМ (`Panel/`), а не доменом, поэтому по дереву не видно, какой домен проецирует каждая модель | `Models/Channels/`, `Models/Members/`, `Models/Messages/`, `Models/Reactions/`, `Models/Mentions/`, `Models/Attachments/` соответственно | P3.5 → P7.2; ревью-правило (`К-10`, строка `Ф-3`), цена — `6` FQCN внутри feature-пакета до `1.0.0` |
| `ChannelAction` (кейсы `CreateTopic`, `AcceptAnswer`, `ManageTags`) | packages/core/src/Enums/ChannelTypes/ChannelAction.php:12 | Форма `Ф-4`: домен форума протёк в замораживаемый enum ядра (`TERM-01`, `GAP-01`) | Кейсы уходят в собственный enum форума через шов `NEW-03 GrantableAction`; адрес самого enum'а ядра не меняется | Уже адресовано: P1.5 (классификация) и P2.6 (форма шва) — новой работы канон не заводит |

**Две строки НЕ заведены сознательно, и это записано, а не умолчано.**

1. `Http/UserResolution/` (packages/core/src/Http/UserResolution/AuthUserResolver.php:20)
   несёт в имени термин `user` в значении «актор» — то самое сужение, которое словарь
   запрещает (`root/glossary.md` раздел 3, строка `actor`). Переименовать каталог, не
   переименовав контракт `UserResolver` (`CON-05`, вердикт P2.1) и ключ конфигурации
   `chatom.user.resolver` (`CFG-02.1`, заморожен P2.4), значит завести ТРЕТЬЕ имя одного
   понятия — хуже исходного расхождения. Вердикт: адрес каталога сохраняется, расхождение
   названо; пересмотр возможен только вместе с контрактом и ключом, адресат — **P8.3**
   (последняя точка перед `1.0.0`).
2. Трейт `ResolvesForumPanel` (packages/forum/src/Http/Concerns/ResolvesForumPanel.php:24)
   стоит в СВОЁМ слое по `К-3.4` и утечкой раскладки не является; дефект здесь — механизм
   связи (наследование от `Chatom\Http\Controllers\Controller` с переопределением
   `protected panel()`, форма `F4` `root/layering-rules.md` §4), и он уже адресован **P7**.
   Дубля канон не заводит.

**Синхронизация с замороженным `SEM-23`.** Строка `SEM-23` (`root/contracts/semver-policy.md`)
называет ломающим «перенос Null-реализации в feature-пакет», а `SEM-04` — «перенос класса в
другой namespace». Обе классификации описывают жизнь ПОСЛЕ объявления `1.0.0`: golden-снапшот
`P2.8` генерируется на ЦЕЛЕВОМ дереве, а не на `45e14d5`
(`root/contracts/api-snapshot.md` — артефакт проектирует механизм, а не снимает golden).
Поэтому переезды строк выше — бесплатные сегодня и ломающие после первого тега; окно
закрывается **P8.3**. Обязанность, которую это создаёт: снапшот обязан быть снят ПОСЛЕ
переезда — адресат **P5.2** (реализация теста) и **P7.2** (порядок работ). `Support\Config`
и остальные шесть классов `SEM-04` адреса не меняют — именно поэтому `Support/` получил
вердикт `keep`, а не `drop`.

### 5.3. Вердикт по отсутствию `Testing/` в ядре

**Факт.** Каталога `packages/core/src/Testing` не существует:
`find packages/core/src -maxdepth 1 -name Testing | wc -l` → `0` (на `45e14d5`), при том что
конвенция 11(г) эталона требует `Testing/`-фейков как гарантии шва
(`RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md «Сводные конвенции» п. 11г`).

**Вердикт: `Testing/` в ядре не вводится — решение ПОТРЕБЛЯЕТСЯ, а не принимается заново.**
Его владелец — P2.2 (`DX-02`, `root/contracts/public-surface.md` §7, «не вводим сейчас»):
гарантия шва у chatom уже материализована `5` инфраструктурно-нейтральными реализациями
осей плюс `ArrayPresenceStore`, объявленными тестовой поверхностью (`SEM-23`, `EXT-01`,
`EXT-09`), и второй набор классов удвоил бы поверхность. Переоткрывать вердикт замороженного
контракта этот item не вправе.

**Что канон добавляет сверх P2.2 — и это его собственная работа:**

1. Имя `Testing/` ОСТАЁТСЯ в закрытом перечне разрешённых директорий (`DIR-22`), потому что
   экземпляр уже существует (`packages/voice/src/Testing`, `EXT-08`) и потому что ввод фейка
   позже аддитивен (`SEM-23` относит «новый `Testing/`-фейк в feature-пакете» к
   расширяющим изменениям). Закрытый перечень не запрещает каталог — он запрещает ИМЯ вне
   перечня.
2. Ввод `Testing/` в ЯДРО потребует не новой строки `DIR-*`, а пересмотра `DX-02` — то есть
   D-записи против замороженного контракта. Адресат пересмотра назван P2.2 — **P8.3**.
3. Цена, которую канон принимает вместе с решением: у консьюмера нет идиомы
   `Chatom::fake()`, ассерты пишутся на события; роль `Null*`-реализаций как тестовой
   поверхности обязана быть ЗАПИСАНА — состав документирует **P5.1**, страницу — **P8.1**.

### 5.4. Чем охраняется раскладка

Полная таблица правил и их проверок — `К-10` ADR (`root/adr/0001-package-structure-canon.md`);
реализация всех arch-тестов — **P5.2**, пороги и место в пайплайне — P5.3. На структуре,
зафиксированной этим разделом, проверяется следующее:

| Что проверяется | Форма проверки | Адресат |
|---|---|---|
| Ни одна директория верхнего уровня `packages/*/src` не выходит за перечень `DIR-*` | Arch-тест: множество имён есть подмножество перечня; красный тест печатает лишнее имя. На `45e14d5` дал бы `3` нарушения (`Broadcasting/`, `Presence/`, `Probes/`) — все три получили вердикт в 5.1 | P5.2 |
| Namespace тождествен пути от `src/` во всех десяти пакетах | Arch-тест PSR-4-паритета (правило `К-6`) | P5.2 |
| Вложенное зеркало слоёв допущено ровно для `Http/` | Arch-тест с поимённым allowlist'ом; любой второй случай — красный (правило `К-5`) | P5.2 |
| Реализации объявленных швов лежат в `Drivers/<Шов>/` | Arch-тест по классам, реализующим контракты `Contracts/Drivers/**` и `EXT-08` (правило `К-3.5`); закрывает вердикты `Presence` и `Probes` из 5.1 | P5.2 |
| Сегмент namespace не совпадает с термином, запрещённым словарём | Arch-тест против `root/glossary.md` раздела 3 (правило `К-6` п. 4); исключение `Http/UserResolution/` — поимённый элемент allowlist'а вместе с обоснованием 5.2 | P5.2 |
| Различение DTO/VO, сервис/подсистема, адрес `Concerns/` | **Ревью-правило** — записано явно, машинного гейта не будет (`К-10`) | ревью P7.1 |

---

## 6. Publishables, генераторы и install-команда

> Раздел произведён item'ом **P3.3**. Здесь — СОСТАВ публикуемого, имена publish-тегов и
> artisan-команд, судьба стабов и генераторов, состав install-команды. МЕСТО вызова
> `publishes()`/`commands()` в провайдере и гард `runningInConsole()` — канон **P3.4**;
> содержимое стабов и шаблонов кода — **P7** и отдельный план по коду; содержимое миграций,
> panel-таблицы и follow-up-колонки как СХЕМА — **P4.7**; config-ключи и их дефолты —
> замороженный `root/contracts/config-schema.md` (P2.4). Все числа — на дереве `45e14d5`;
> неизменность `packages/**` подтверждена пустым выводом
> `git diff --stat 45e14d5 HEAD -- .github packages`.

### 6.1. Факт на якоре

| Что | Значение | Команда |
|---|---|---|
| Publish-тегов в монорепо | `2`, оба у ядра | `grep -c "publishes(" packages/core/src/ChatomServiceProvider.php` → `2`; `grep -rc "publishes(" packages/forum/src/ForumServiceProvider.php packages/poll/src/PollServiceProvider.php packages/voice/src/VoiceServiceProvider.php` → `0` в каждом |
| Artisan-команд | `7` (`6` core плюс `1` forum) | `grep -rn "signature = " packages/*/src --include=*.php \| wc -l` → `7` |
| Стабов генераторов | `8` (`5` extension плюс `3` panel) | `find packages/*/stubs -type f \| wc -l` → `8` |
| Поставляемых config-файлов | `3` (`chatom.php`, `forum.php`, `voice.php`) | `find packages/*/config -type f \| wc -l` → `3` |
| Каталогов `resources/` и `lang/` в пакетах | `0` — публиковать нечего | `find packages -maxdepth 2 -type d \( -name resources -o -name lang \) \| wc -l` → `0` |
| Тестов, выполняющих публикацию тега | `0` — оба тега сегодня машинно не охраняются | `grep -rl "vendor:publish" tests/ \| wc -l` → `0` |
| Миграций ядра, загружаемых `loadMigrationsFrom` | `11` | `find packages/core/database/migrations -name '*.php' \| wc -l` → `11` |

Два факта из этой таблицы несут решения раздела: ядро одновременно и грузит свои миграции
(`loadMigrationsFrom` в `boot()`), и публикует их тегом `chatom-migrations` — развилка 6.4;
`ForumServiceProvider` и `VoiceServiceProvider` мёрджат конфиг, но не публикуют его —
находка, адресованная сюда замороженным `root/contracts/config-schema.md` разделом 3
(«имена publish-тегов и их состав — предмет P3.3»).

### 6.2. Канон имён publish-тегов

**`PUB-RULE-1`. Тег выводится из ПАКЕТА, команда — из ПРОДУКТА.** Имя тега —
`<имя пакета без вендора>-<ресурс>`, где ресурс из закрытого перечня `config`, `migrations`,
`views`, `translations`, `assets`; kebab-case, вендор в имени не повторяется. Имя artisan-команды
(6.6) выводится, наоборот, из продукта `chatom:`. Асимметрия не оговорка, а следствие устройства
двух пространств: `vendor:publish --tag=` есть ПЛОСКОЕ ГЛОБАЛЬНОЕ пространство имён всех
установленных пакетов (столкновение с чужим `forum-config` ничем не разрешается), тогда как
пространство artisan-команд иерархично и читается человеком группой — `php artisan list chatom`
обязан показать все команды монорепо одним списком.
`RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md п. 12 (`<package>-config` / `-migrations` / `-views` / `-translations`, kebab, префикс имени пакета)`

**`PUB-RULE-2`. `-config`-тег заводится ТОЛЬКО у пакета, владеющего собственным КОРНЕВЫМ
config-ключом и файлом.** Пакет, доливающий поддерево в чужой корневой ключ
(`chatom.presence`, `chatom.attachments`, `chatom.webhooks` — их читатели уезжают в свои
пакеты по `root/contracts/config-schema.md` разделу 3), публикуемого файла не получает:
`mergeConfigFrom` умеет мёрджить в точечный ключ, но опубликованный фрагмент Laravel загрузил
бы как СВОЙ корневой ключ (`config/presence.php` → `presence.*`), и путь ключа, замороженный
`SEM-08`, перестал бы совпадать с читателем. Переопределение таких ключей консьюмер делает в
СВОЁМ опубликованном `config/chatom.php` (он в слиянии побеждает), а дефолт обязан дублироваться
inline у читателя — это уже требование `CFG-RULE-1`, а не новое.

**`PUB-RULE-3`. Тег обязан быть НЕОБЯЗАТЕЛЬНЫМ для работы пакета.** Пакет, который без
`vendor:publish` не стартует, ломает путь «поставил и работает» (раздел 3.2) и превращает
публикацию в скрытый шаг установки. Проверяемое следствие: сьюта каждого пакета запускается без
единой публикации — гейт `КРИТ-2`, реализация **P5.1**.

**Развилка префикса ядра.** **Варианты:** (а) тег выводится из имени пакета —
`chatom-core-config`, `chatom-core-migrations`; (б) ядро сохраняет голый продуктовый префикс
`chatom-config`, остальные пакеты выводят тег из имени пакета; (в) все теги выводятся из
продукта — `chatom-config`, `chatom-forum-config` (совпадает с (а) везде, кроме ядра).
**Выбор:** **(а)**. **Обоснование:** после `STRUCT-1` голое имя `chatom` принадлежит МЕТАПАКЕТУ,
который по своему типу не несёт ни файлов, ни провайдера (раздел 2, «Тип метапакета»), — тег
`chatom-config` называл бы префиксом пакет, который физически не может его объявить, и это
ловушка чтения, а не короткое имя. Правило без исключений выводится из таблицы `PKG-*` в одну
сторону: увидев пакет, читатель знает тег, и наоборот. **Цена альтернативы:** (б) экономит
консьюмеру семь символов в самой частой команде установки и сохраняет совпадение тега с именем
публикуемого файла (`chatom-config` → `config/chatom.php`), но платит исключением в правиле
ровно для того пакета, который ставят чаще всех, и оставляет за метапакетом имя, которое ему не
принадлежит. Цена ВЫБРАННОГО варианта названа честно: тег `chatom-core-config` публикует файл
`config/chatom.php` — имя тега и имя файла расходятся, потому что путь config-ключа `chatom.*`
заморожен `SEM-08` и переименованию здесь не подлежит; расхождение обязано быть объяснено на
странице установки (адресат **P8.1**) одной строкой, иначе консьюмер ищет `config/chatom-core.php`.

### 6.3. Таблица publish-тегов `PUB-*`

Вердикт — ровно одно из `keep` / `rename` / `move` / `redesign` / `drop`. Строки, которой на
`45e14d5` не существует, вердикт `redesign` означает «поверхность публикации пакета
перепроектирована этим решением»: enum закрыт ТЗ item'а, шестого значения `new` в нём нет, и
заводить его молча — расширение чужого правила.

| ID | Тег | Что публикуется | Обязателен | Что ломается при переименовании | Вердикт |
|---|---|---|---|---|---|
| PUB-01 | `chatom-core-config` (сегодня `chatom-config`) | `packages/core/config/chatom.php` → `config_path('chatom.php')` | нет — пакет работает на дефолтах пакетного файла, публикация нужна только для правки | ломается `php artisan vendor:publish --tag=chatom-config` в install-инструкции консьюмера и та же строка внутри `chatom:install`, которая зовёт тег литералом (`packages/core/src/Console/Commands/InstallCommand.php:35`) | rename |
| PUB-02 | `chatom-core-migrations` (сегодня `chatom-migrations`) | `packages/core/database/migrations` → `database_path('migrations')` — `11` файлов | нет — миграции грузятся `loadMigrationsFrom`, публикация дублирует их | ломается `php artisan vendor:publish --tag=chatom-migrations` в деплой-скрипте, но тег снимается целиком решением 6.4, поэтому ломается сам вызов, а не его имя | drop |
| PUB-03 | `chatom-forum-config` | `packages/forum/config/forum.php` → `config_path('forum.php')` | нет — `mergeConfigFrom` уже даёт рабочие дефолты | ломается `php artisan vendor:publish --tag=chatom-forum-config` в install-инструкции пакета форума; сегодня ломать нечего — тега не существует, и консьюмер пишет `config/forum.php` руками, теряя докблоки | redesign |
| PUB-04 | `chatom-voice-config` | `packages/voice/config/voice.php` → `config_path('voice.php')` | нет — то же основание, что у `PUB-03` | ломается `php artisan vendor:publish --tag=chatom-voice-config` в install-инструкции пакета голосовых; сегодня тега нет | redesign |

**Покрытие по пакетам целевого состава — каждый из `10` назван.** Тег есть у `chatom-core`
(`PUB-01`, `PUB-02`), `chatom-forum` (`PUB-03`), `chatom-voice` (`PUB-04`). Тега НЕ получают:
`chatom` (метапакет — `type: metapackage`, файлов не несёт по построению, раздел 2);
`chatom-delivery`, `chatom-attachments`, `chatom-presence`, `chatom-search`, `chatom-push`
(доливают поддерево в `chatom.*` — `PUB-RULE-2`); `chatom-poll` (ни config-файла, ни
публикуемого ресурса: `find packages/poll -maxdepth 2 -type d -name config | wc -l` → `0` на
`45e14d5`). Тегов `-views`, `-translations`, `-assets` не заводит ни один пакет: каталогов
`resources/` и `lang/` в монорепо `0` (6.1). Когда такой каталог появится, имя тега выводится
`PUB-RULE-1` без нового решения.

**Стабы отдельным тегом НЕ публикуются.** **Варианты:** (а) тега нет, стабы правятся только
форком генератора; (б) тег `chatom-core-stubs` по образцу `php artisan stub:publish` ядра
Laravel. **Выбор:** **(а)**. **Обоснование:** правило живой поверхности (D17) запрещает заводить
элемент поверхности под гипотетическую нужду — потребителя, которому нужен свой шаблон панели,
сегодня не существует, а `SEM-13` уже делает СОДЕРЖИМОЕ стаба контрактом и без публикации.
**Цена альтернативы:** (б) дал бы консьюмеру штатный способ подменить сгенерированный скелет под
свои конвенции, не форкая пакет, — платой служит `9`-й элемент публичной поверхности
(`8` файлов плюс сам тег), который обязан пережить каждое изменение генератора: опубликованный
стаб не обновляется вместе с пакетом, и первая же смена сигнатуры сгенерированного класса
ломает его молча. Цена ВЫБРАННОГО варианта: единственный путь кастомизации скелета — собственная
make-команда консьюмера; это записано и адресовано странице расширения (**P8.1**).

### 6.4. Развилка «загружать или публиковать миграции»

**Факт.** Ядро делает ОБА действия одновременно: `loadMigrationsFrom` в `boot()` и тег
`chatom-migrations` (`packages/core/src/ChatomServiceProvider.php:159`…`167`). Публикация идёт
обычным `publishes()` (не `publishesMigrations()`), то есть имена файлов у консьюмера
СОВПАДАЮТ с пакетными, и мигратор видит две записи с одним именем миграции.

**Варианты:** (а) только `loadMigrationsFrom` — пакет остаётся источником истины схемы, тег
снимается; (б) только `publishesMigrations()` — консьюмер владеет копией, пакет свои миграции не
грузит; (в) оба, как сегодня, с записанным правилом «публикация — только для чтения и форка».

**Выбор:** **(а) `loadMigrationsFrom` — единственный источник истины; тег `chatom-migrations`
получает `drop`.**

**Обоснование:** владелец схемы определяется не стилем, а тем, кто отвечает за АПГРЕЙД.
chatom обязан уметь доставить корректирующую миграцию (индекс под keyset-ленту — P4.2,
upgrade-path партиционируемости без ломающих миграций — обязательство `SCHEMA-1`/`SCHEMA-2`
P4.6); такая миграция предполагает известное базовое состояние. При варианте (б) базовое
состояние — копия, которую консьюмер имел право отредактировать, и пакет теряет право
ссылаться на неё. При варианте (в) хуже: у консьюмера, выполнившего публикацию, один и тот же
файл миграции существует дважды под ОДНИМ именем, и какой из двух путей выиграет — деталь
реализации мигратора, а не объявленное поведение. Все три штатные нужды консьюмера при
варианте (а) закрыты и закрыты не публикацией: имена таблиц меняются картой
`chatom.table_names`, модели — картой `chatom.models`, СОБСТВЕННЫЕ таблицы панели генерирует
`chatom:make:panel-migration` прямо в `database/migrations` приложения (файл после генерации
принадлежит консьюмеру), а кастомные колонки добавляются **follow-up-миграцией в приложении**
поверх поставленной схемы — отдельным `Schema::table(...)`, а не правкой чужого файла: так
апгрейд пакета не конфликтует с локальными правками.
`RAG:✅ 2026-07-26 — findings/ref-laravel-pkg-and-highload.md A4 (https://laravel.com/docs/12.x/packages#migrations — `loadMigrationsFrom` когда пакет остаётся source of truth, `publishesMigrations` когда консьюмер должен видеть и править; кастомные колонки — follow-up-миграциями в приложении)`
`RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md п. 12 («собственные миграции ядра — `loadMigrationsFrom`/`discoversMigrations`, публикация опциональна»)`

**Связь с P4.7 — обязательная и односторонняя.** Решение выше касается ТОЛЬКО миграций,
поставляемых пакетом. Panel-миграции живут по другому правилу: их производит генератор в дерево
консьюмера, и с момента генерации владелец файла — консьюмер. Контракт panel-миграций (имя
таблицы в БД консьюмера, форма follow-up-колонок, набор `MIG-*`) проектирует **P4.7**; этот
раздел его не предвосхищает и обязан быть с ним сверен при закрытии P4.7: если P4.7 объявит
panel-таблицы предметом ПУБЛИКАЦИИ, а не генерации, вердикт `drop` строки `PUB-02` придётся
пересматривать D-записью.

**Цена альтернативы:** (б) даёт консьюмеру в регулируемом контуре возможность прочесть и
согласовать каждую миграцию до прогона, а также форкнуть схему — платой служит потеря права
пакета доставлять корректирующие миграции и ручной мёрдж при каждом апгрейде; (в) сохраняет
обе возможности ценой неопределённости, какой из двух одноимённых файлов исполняется. Цена
ВЫБРАННОГО варианта названа честно: консьюмер, которому нужно увидеть миграции ДО прогона,
читает их в `vendor/` и запускает `php artisan migrate --pretend`; консьюмер, которому нужна
другая ФОРМА таблицы (не имя и не дополнительная колонка, а иной тип ключа или иной набор
индексов), остаётся без штатного пути и вынужден форкать пакет — это признанный предел, его
адресат **P4.7** (набор осей, настраиваемых без форка) и **P8.1** (страница «кастомизация
схемы»). Снятие тега `chatom-migrations` классифицировано `SEM-14` как ломающее и стоит сегодня
ноль: релизных тегов `0` (`git tag | wc -l` → `0` на `45e14d5`); после первого тега это была бы
MAJOR-операция. Работа по снятию — **P7.2**, синхронизация секции `publish_tags` золотого
снапшота — **P2.8**-механизм на целевом дереве (снапшот снимается ПОСЛЕ переезда, `SEM-23`-
оговорка раздела 5.2).

### 6.5. Таблица стабов `STB-*`

**Правило `ГЕН-1` — сегмент не удваивается.** Доменную принадлежность несёт ПАПКА, имя файла
несёт только сущность: `stubs/<домен>/<сущность>.stub`. Форма `stubs/panel/panel-migration.stub`
повторяет сегмент дважды и читается как имя из другого дерева. То же правило вторым применением
закрывает вердикт по «удвоенному префиксу» генератора расширений (6.8) — это ОДНО правило, а не
два совпадения.

| ID | Стаб | Пакет-владелец | Что генерирует | Вердикт |
|---|---|---|---|---|
| STB-01 | `packages/core/stubs/extension/extension-payload.stub` → цель `stubs/extension/payload.stub` | `chatom-core` (M-15 extensions-фреймворк остаётся в ядре, `root/core-boundary.md` §2) | payload-DTO узла документа; потребитель — `packages/core/src/Console/Commands/MakeExtensionCommand.php:148` | rename |
| STB-02 | `packages/core/stubs/extension/extension-model.stub` → цель `stubs/extension/model.stub` | `chatom-core` | модель child-таблицы stateful-расширения; потребитель — `MakeExtensionCommand.php:162` | rename |
| STB-03 | `packages/core/stubs/extension/extension-handler.stub` → цель `stubs/extension/handler.stub` | `chatom-core` | обработчик серверного действия (`EXT-04`); потребитель — `MakeExtensionCommand.php:176` | rename |
| STB-04 | `packages/core/stubs/extension/extension-migration.stub` → цель `stubs/extension/migration.stub` | `chatom-core` | миграция child-таблицы расширения; потребитель — `MakeExtensionCommand.php:211` | rename |
| STB-05 | `packages/core/stubs/extension/extension-renderer-vue.stub` → цель `stubs/extension/renderer-vue.stub` | `chatom-core` | Vue-рендерер узла документа; потребитель — `MakeExtensionCommand.php:228` | rename |
| STB-06 | `packages/core/stubs/panel/chat-panel-provider.stub` → цель `stubs/panel/provider.stub` | `chatom-core` (M-12 панели — ядро) | класс-провайдер панели (`EXT-02`); потребитель — `packages/core/src/Console/Commands/MakePanelCommand.php:240` | rename |
| STB-07 | `packages/core/stubs/panel/panel-model.stub` → цель `stubs/panel/model.stub` | `chatom-core` | per-panel модели проекции; потребитель — `MakePanelCommand.php:143` | rename |
| STB-08 | `packages/core/stubs/panel/panel-migration.stub` → цель `stubs/panel/migration.stub` | `chatom-core` | миграция panel-таблиц; потребитель — `packages/core/src/Panels/PanelMigrationGenerator.php:122` | rename |

**Покрытие полное и проверяемое:** строк `8`, столько же файлов на якоре
(`find packages/*/stubs -type f | wc -l` → `8` на `45e14d5`). Каждая строка несёт точку
использования файлом и строкой — правило живой поверхности (D17) на стабах срабатывает
положительно: мёртвых стабов нет, `drop` не выносится ни одному. Тесты генерации существуют на
оба генератора (`tests/Feature/MakeExtensionCommandTest.php`,
`tests/Feature/MakePanelCommandTest.php`), поэтому ни один стаб не уходит в `defer`.

**Почему `rename`, а не `keep`.** Обоснование «уже так называется» запрещено (D2), а канонного
аргумента ЗА удвоение нет: домен уже назван папкой. Цена — `8` переименований файлов, каждое
классифицировано `SEM-13` как ломающее и стоящее сегодня ноль (стаб не называется консьюмером:
путь собирается генератором, `MakeExtensionCommand.php:447` и `MakePanelCommand.php:295`), плюс
пересъёмка секции `stubs` золотого снапшота, ключом которой служит относительный путь. Работа —
**P7.2**. Владелец всех восьми после выноса пакетов не меняется: и панели (M-12), и
extensions-фреймворк (M-15) остаются в ядре, поэтому строки «стаб уезжает в feature-пакет» в
таблице нет ни одной.

### 6.6. Канон именования artisan-команд

**Правила.**

1. **`Р-1`. Корневой сегмент — продукт, а не пакет:** все команды монорепо живут под `chatom:`.
   `php artisan list chatom` обязан показать полный набор независимо от того, сколько пакетов
   установлено. Сегмента `chatom-core:` не существует — иначе базовые команды получили бы
   префикс, которого нет ни у одной другой.
2. **`Р-2`. Команда feature-пакета несёт сегмент пакета вторым:** `chatom:<пакет>:<действие>`.
   Ядро своего сегмента не несёт (`Р-1`). Правило отвечает на вопрос «чей крон сломается, если
   пакет снять» прямо из имени.
3. **`Р-3`. Генераторы живут группой `chatom:make:<что>`.** Двоеточие отделяет ГРУППУ команд,
   дефис соединяет многословное имя ОДНОЙ сущности (`chatom:make:panel-migration`). Форма
   `chatom:make-panel` смешивает два разделителя в одной позиции и потому запрещена.
4. **`Р-4`. Действие — единственное число, kebab-case, без вендора и без повтора сегмента**
   (`chatom:chatom-install` запрещено). Имя описывает результат одного запуска: команда,
   порождающая ОДИН файл, называется в единственном числе.
5. **`Р-5`. Правило разрешает ровно одну форму на команду.** Сохранить обе фактические формы
   (`make-panel` и `panel:migrations`) легально только вместе с правилом, объясняющим, КОГДА
   какая; такого правила не найдено — обе формы описывают одно и то же действие (генерацию
   файла), поэтому разнобой снимается приведением, а не легализуется.

**Как правило отвечает на три фактические формы:**

| Фактическая форма | Что в ней не так | Приведение по правилу |
|---|---|---|
| `chatom:make-panel` | дефис в позиции разделителя группы (`Р-3`) | `chatom:make:panel` |
| `chatom:panel:migrations` | сегмент `panel` прочитан как ДОМЕН, хотя команда — генератор (`Р-3`); множественное число при одном порождаемом файле (`Р-4`) | `chatom:make:panel-migration` |
| `chatom:forum:rerank` | ничего — форма уже каноническая (`Р-2` плюс `Р-4`) | `chatom:forum:rerank` без изменений |

**Полный список приведений «было → стало»:** `chatom:install` → `chatom:install`;
`chatom:make-panel` → `chatom:make:panel`; `chatom:make-extension` → `chatom:make:extension`;
`chatom:panel:migrations` → `chatom:make:panel-migration`; `chatom:relay` →
`chatom:delivery:relay`; `chatom:prune` → `chatom:delivery:prune`; `chatom:forum:rerank` →
`chatom:forum:rerank`.

### 6.7. Таблица команд `CMD-*`

ID здесь СОБСТВЕННЫЕ. Соответствие реестру `root/baseline-surface.md`: `CMD-01`…`CMD-06`
один в один, `CMD-F-01` того реестра — строка `CMD-07` здесь; строка `CMD-07` реестра
(агрегированные стабы) здесь развёрнута в таблицу `STB-*` выше. Число stub-файлов в
`root/baseline-surface.md` (`10`) ошибочно, фактических `8`; исправление уже внесено
`root/contracts/api-snapshot.md` разделом 1.2, здесь оно потребляется, а не повторяется.

| ID | Команда (факт) | Целевое имя | Пакет | Вердикт | Что ломается при переименовании |
|---|---|---|---|---|---|
| CMD-01 | `chatom:install {--force}` | `chatom:install` | `chatom-core` | keep | ломается первая строка раздела «Установка» README и всех install-инструкций, а также шаг CI `php artisan chatom:install --no-interaction` |
| CMD-02 | `chatom:make-panel {name} {--host=} {--prefix=} {--no-participants} {--id=} {--force}` | `chatom:make:panel` | `chatom-core` | rename | ломается строка `php artisan chatom:make-panel` в туториале «встроить чат в сущность» и в выводе `chatom:install` (`InstallCommand.php:114`), который печатает её как следующий шаг |
| CMD-03 | `chatom:make-extension {slug} {--interactive} {--render-only} {--source=} {--force}` | `chatom:make:extension` | `chatom-core` | rename | ломается строка `php artisan chatom:make-extension` в руководстве по расширениям документа и в README пакетов `chatom-poll`/`chatom-voice`, где она приведена как способ начать своё расширение |
| CMD-04 | `chatom:panel:migrations {name} {--force}` | `chatom:make:panel-migration` | `chatom-core` | rename | ломается строка `php artisan chatom:panel:migrations <name>` во втором шаге вывода `chatom:install` (`InstallCommand.php:115`) и в инструкции «добавить панель» |
| CMD-05 | `chatom:relay {--limit=}` | `chatom:delivery:relay` | `chatom-delivery` (уезжает с M-09) | move | ломается запись расписания `$schedule->command('chatom:relay')` и строка супервизора в деплое консьюмера — то есть доставка вебхуков молча останавливается, а не падает |
| CMD-06 | `chatom:prune {--days=}` | `chatom:delivery:prune` | `chatom-delivery` (уезжает с M-09) | move | ломается ежедневная запись расписания `$schedule->command('chatom:prune')`; отказ наблюдается ростом таблиц `chatom_outbox` и доставок, а не ошибкой |
| CMD-07 | `chatom:forum:rerank {--chunk=200}` | `chatom:forum:rerank` | `chatom-forum` | keep | ломается запись расписания `$schedule->command('chatom:forum:rerank')`, после чего ранжирование форума застывает на последнем пересчёте без единой ошибки в логе |

**Покрытие полное и проверяемое:** строк `7`, столько же команд на якоре
(`grep -rn "signature = " packages/*/src --include=*.php | wc -l` → `7` на `45e14d5`). Вердикт
`keep` у `CMD-01` и `CMD-07` обоснован каноном, а не фактом: `chatom:install` — форма
`Р-1` плюс `Р-4` без исключений, `chatom:forum:rerank` — форма `Р-2` плюс `Р-4`. Вердикт
`move` у `CMD-05`/`CMD-06` поглощает и переименование: смена пакета по D11 автоматически
включает сегмент `delivery` правилом `Р-2`, и разделять это на два вердикта означало бы
записать одну работу дважды.

**Новых команд не заводится, и это решение, а не пропуск.** Рассмотрены и отклонены три
кандидата: (1) `chatom:delivery:install` и другие пер-пакетные инсталляторы — отклонено, установку
всех пакетов ведёт единственная `chatom:install` ядра (6.9); (2) `chatom:make:channel-type`
(генератор типа канала) — отклонено правилом живой поверхности (D17): потребителя нет, тип
канала объявляется классом и записью в `chatom.channel_types` без скелета; (3)
`chatom:attachments:prune` (уборка осиротевших вложений) — отклонено как спекулятивное: домен
вложений уезжает в свой пакет, и нужда в уборке обязана быть сначала доказана точкой чтения,
иначе `SEM-15` замораживает команду, которой никто не вызывает. Каждый отклонённый кандидат
аддитивен по `SEM-15` («новая команда») и может быть заведён позже без ломающего релиза — это
и есть причина не заводить его сейчас.

**Точка использования и тест — на каждую команду.** Все `7` вызываются тестами:
`chatom:install` (`tests/Feature/`, `1` файл), `chatom:make-panel` (`6`),
`chatom:make-extension` (`1`), `chatom:panel:migrations` (`3`), `chatom:relay` (`1`),
`chatom:prune` (`1`), `chatom:forum:rerank` (`1`) — воспроизводится
`for c in chatom:install chatom:make-panel chatom:make-extension chatom:panel:migrations chatom:relay chatom:prune chatom:forum:rerank; do printf '%s %s\n' "$c" "$(grep -rl "$c" tests | wc -l)"; done`
(на `45e14d5`). Ни одна команда не уходит в `defer` по D17. Обратное верно для publish-тегов:
тестов, выполняющих публикацию, `0` (6.1), поэтому оба тега сегодня охраняются только фактом
регистрации в `boot()`; тест `vendor:publish` по каждому тегу уже назначен `SEM-14` адресату
**P5.1**, и до его появления снапшот `publish_tags` фиксирует состав, но не поведение.

### 6.8. Вердикт по «схлопыванию удвоенного префикса»

**Факт.** `MakeExtensionCommand` принимает слаг `vendor.kind` и строит имя child-таблицы
`chatom_<vendor>_<kind>_extensions`; когда `vendor` совпадает с вендором фреймворка
(`private const FRAMEWORK_VENDOR = 'chatom'`, `packages/core/src/Console/Commands/MakeExtensionCommand.php:54`),
удвоенный сегмент СХЛОПЫВАЕТСЯ: `chatom.poll` даёт `chatom_poll_extensions`, а не
`chatom_chatom_poll_extensions`; сторонний вендор свой сегмент сохраняет
(`acme.foo` → `chatom_acme_foo_extensions`). Сегодня поведение объявлено только докблоком
(`MakeExtensionCommand.php:49` и `:362`).

**Варианты:** (а) закрепить схлопывание правилом канона с примером и тестом; (б) `redesign` —
убрать схлопывание, всегда `chatom_<vendor>_<kind>_extensions`; (в) `redesign` — сменить схему
имени на `<vendor>_<kind>_extensions` без общего префикса.

**Выбор:** **(а) — схлопывание становится записанным правилом `ГЕН-1` (6.5), а не комментарием
в коде.**

**Обоснование:** правило одно и то же в двух применениях — сегмент, уже названный контекстом, не
повторяется: папкой у стаба, вендором фреймворка у таблицы. Вариант (б) переименовал бы таблицу
встроенного расширения `chatom_poll_extensions`, написанную руками в пакете `chatom-poll`, в
`chatom_chatom_poll_extensions` — то есть развёл бы сгенерированное и каноническое имя ради
единообразия формулы; вариант (в) отнял бы у всех таблиц chatom общий префикс, на котором стоят
карта `chatom.table_names` и префиксы панелей. Документирующий комментарий решением не является
(правило item'а): поведение обязано существовать как ПРАВИЛО с примером, тестом и страницей.

**Что правило обязывает сверх сегодняшнего кода.** (1) Формулировка `ГЕН-1` и обе её
применения записаны здесь и обязаны быть перенесены на страницу расширений — адресат **P8.1**;
(2) поведение уже покрыто тестом
(`tests/Feature/MakeExtensionCommandTest.php:178` — «collapses the framework vendor:
chatom.poll -> chatom_poll_extensions (not doubled)»), и этот тест обязан пережить переезд —
адресат **P5.1**; (3) сам КОНТРАКТ имени child-таблицы (что именно попадает в БД консьюмера и
что считается его переименованием) принадлежит **P4.7** вместе с остальными `MIG-*`; этот
раздел фиксирует поведение ГЕНЕРАТОРА, а не форму схемы.

**Цена альтернативы:** (б) даёт формулу без единого исключения — читатель выводит имя таблицы
из слага механически, не зная про вендора фреймворка; платой служит переименование таблицы
встроенного расширения `poll` (ломающая миграция у каждого, кто его поставил) и расхождение
между рукописными пакетами и генератором. (в) короче всех и снимает вопрос вовсе — платой
служит потеря общего префикса `chatom_`, по которому сегодня опознаются все таблицы пакета в
чужой БД. Цена ВЫБРАННОГО варианта: в формуле остаётся одно исключение, и оно обязано быть
названо в документации явно, иначе автор стороннего расширения не поймёт, почему у него сегмент
не схлопнулся.

### 6.9. Install-команда: состав, идемпотентность, `--force`

**Владелец — ядро, и это следствие раздела 2.** Метапакет `type: metapackage` не может нести ни
кода, ни провайдера, ни команды, поэтому единственной install-командой обоих путей установки
(раздел 3.2) остаётся `chatom:install` пакета `chatom-core`: он установлен и в сборке
«батарейки включены», и в пути «голый движок».

**Состав одного запуска — закрытый список из пяти шагов:**

1. **Публикация конфигурации ядра** — тег `chatom-core-config`.
2. **Публикация конфигурации КАЖДОГО установленного пакета chatom**, объявившего свой
   `-config`-тег (`PUB-03`, `PUB-04` и всё, что появится по `PUB-RULE-1`). Установленность
   определяется наличием зарегистрированного провайдера пакета; МЕХАНИЗМ перечисления (реестр
   провайдеров либо тег контейнера) принадлежит канону провайдера — **P3.4**; здесь
   зафиксирован СОСТАВ: install публикует ровно объявленные пакетами теги и ничего сверх.
3. **Вопрос об ID-стратегии** — `uuid7` либо `ulid` либо `bigint`, дефолт берётся из
   `chatom.ids.default`; ответ пишется в `.env` строкой `CHATOM_ID_STRATEGY=<выбор>`
   идемпотентно (существующая строка заменяется на месте, отсутствующая дописывается, при
   отсутствии `.env` печатается инструкция и шаг пропускается).
4. **Вопрос о прогоне миграций** и вызов `migrate` при согласии.
5. **Печать следующих шагов** — генерация панели и её миграции именами по канону 6.6.

Публикация миграций из состава ИСКЛЮЧЕНА решением 6.4: тег снят, схему приносит
`loadMigrationsFrom`, шаг 4 остаётся единственным местом, где схема попадает в БД.

**Идемпотентность — объявленное свойство, а не следствие реализации.** Повторный запуск без
`--force` не перезаписывает ни одного опубликованного файла, не дублирует строку в `.env` и не
создаёт второй копии ничего. Шаг публикации, наткнувшийся на уже существующий файл, обязан
сообщить об этом ОТДЕЛЬНОЙ строкой («уже опубликован, `--force` перезапишет»), а не печатать
«опубликовано»: сегодняшняя реализация печатает `Published [tag]` в обоих случаях
(`InstallCommand.php:59`), и консьюмер не отличает публикацию от пропуска. Правка — **P7.2**,
тест на два прогона подряд — **P5.1**.

**`--force` покрывает ТОЛЬКО публикацию.** Флаг перезаписывает опубликованные файлы и не влияет
ни на запись в `.env` (она идемпотентна по построению), ни на прогон миграций. Причина
записана: `--force` в Laravel читается ещё и как «выполняй в production без подтверждения», и
команда, которая по одному флагу и перезаписывает конфиг, и гонит миграции, превращает опечатку
в потерю настроек.

**Неинтерактивный режим — правило безопасности.** При `--no-interaction` команда публикует
конфигурацию, берёт ID-стратегию из дефолта конфигурации, НЕ спрашивает и НЕ запускает
миграции, а печатает `php artisan migrate` как следующий шаг. Основание: install в CI и в
docker-entrypoint запускается неинтерактивно, и молчаливое согласие на «Run migrations now?»
означало бы миграцию по умолчанию там, где её никто не подтверждал. Реализация — **P7.2**,
тест — **P5.1**.

### 6.10. Поведение при отсутствующем feature-пакете

**Правило: install — no-op с подсказкой, генератор — fail-loud с именем пакета.**

| Ситуация | Поведение | Почему так |
|---|---|---|
| `chatom:install` при нуле установленных feature-пакетов | публикует конфигурацию ядра, о ненайденных пакетах не говорит ничего, кроме одной строки «доступные слои: …» со списком из `suggest` ядра (раздел 3.3) | путь «голый движок» — ЛЕГАЛЬНАЯ установка (раздел 3.2), а не недоделанная: отсутствие пакета не является ошибкой и не может печататься как предупреждение |
| Генератор, которому нужен неустановленный пакет (например расширение с вложением при отсутствии `chatom-attachments`) | останавливается ДО записи первого файла, называет недостающий пакет и печатает точную команду `composer require axioma-studio/<пакет>` | сгенерированный код без пакета не работает, и обнаружится это не при генерации, а на первом запросе консьюмера; тихая генерация битого скелета — ровно тот класс отказа, который правило `fail-loud` запрещает у драйверов (`EXT-*`) |
| Команда feature-пакета при снятом пакете | не существует вовсе — она регистрируется провайдером своего пакета | следствие `Р-2`: имя команды называет пакет, отсутствие которого объясняет отсутствие команды |

Правило прямо связано с решением о метапакете: «батарейки» обязаны быть дефолтом ПОДПАКЕТОВ, а
не кодом метапакета (раздел 2), поэтому install не пытается доустанавливать пакеты и не
подменяет собой composer.

### 6.11. Паритет флагов генераторов

Обязательный набор — что обязано быть у КАЖДОЙ команды группы `chatom:make:`:

| Правило | Требование | Состояние на `45e14d5` |
|---|---|---|
| `П-1` | `--force` — перезапись существующих файлов; без него команда обязана отказаться от записи и назвать конфликтующий файл | выполнено у всех трёх генераторов |
| `П-2` | `--id=<uuid7\|ulid\|bigint>` — у каждой команды, порождающей МИГРАЦИЮ: ключевая стратегия таблицы обязана выбираться в момент генерации, а не наследоваться молча из глобального дефолта | выполнено только у `chatom:make-panel`; `chatom:panel:migrations` и `chatom:make-extension` флага не несут — работа P7.2, изменение аддитивно по `SEM-15` |
| `П-3` | Печать СЛЕДУЮЩЕГО ШАГА в конце успешного запуска (что зарегистрировать, что запустить) | выполнено у `chatom:make-panel` и `chatom:install`; распространяется на все make-команды |
| `П-4` | В `--no-interaction` отсутствующий обязательный аргумент — отказ с явным сообщением, а не подстановка умолчания | требование канона; проверяется тестом, адресат **P5.1** |

Паритет — правило поверхности, а не рефакторинг: каждый недостающий флаг добавляется
аддитивно (`SEM-15`: «новая НЕобязательная опция»), поэтому приведение к паритету не создаёт
ломающего изменения и может идти отдельным срезом P7.2.

### 6.12. Что раздел НЕ решает

| Вопрос | Адресат |
|---|---|
| Место вызова `publishes()` и `commands()` в провайдере, гард `runningInConsole()`, порядок boot | P3.4 |
| Содержимое стабов и шаблонов сгенерированного кода | P7 и отдельный план по коду |
| Контракт panel-миграций, имена таблиц в БД консьюмера, форма follow-up-колонок (`MIG-*`) | P4.7 |
| Config-ключи, их дефолты и пути | P2.4 — заморожен |
| Тесты публикации тегов, генерации из стаба, двойного прогона install и `--no-interaction` | P5.1 |
| Пересъёмка секций `publish_tags`, `commands`, `stubs` золотого снапшота на целевом дереве | P2.8-механизм, порядок — P7.2 |
| Страницы установки, расширения и кастомизации схемы, объяснение расхождения имени тега и имени файла | P8.1 |
| Момент, в который переименования тегов и команд перестают быть бесплатными (первый тег) | P8.3 |
| Общность имени файла `config/forum.php` в каталоге консьюмера (риск столкновения с чужим пакетом) | P8.3 — последняя точка перед `1.0.0`; смена пути ключа `forum.*` ломает `SEM-08` и требует D-записи |

---

## 7. ServiceProvider-канон: register vs boot, порядок, feature-флаги

> Раздел произведён item'ом **P3.4**. Место вызова `publishes()`/`commands()` и гард
> `runningInConsole()` — здесь; СОСТАВ публикуемого и имена команд — раздел 6 (P3.3), не
> повторяется. Config-ключи, их дефолты и типы — замороженный `root/contracts/config-schema.md`
> (P2.4); реестр точек расширения и позиции пайпов как КОНТРАКТ — `root/contracts/extension-points.md`
> (P2.6) — здесь только их РЕГИСТРАЦИЯ в провайдере. Тесты не проектируются — адресат P5. Все
> числа — на дереве `45e14d5`; неизменность `packages/**` подтверждена пустым выводом
> `git diff --stat 45e14d5 HEAD -- .github packages`.
>
> `RAG:✅ 2026-07-26 — findings/ref-laravel-pkg-and-highload.md A2 (laravel.com/docs/12.x/providers),
> A3 (container container.html), A5 (config-модель подмены)` ·
> `RAG:✅ 2026-07-26 — findings/azguard-vaulter-conventions.md пп. 4, 5, 6` ·
> `RAG:— (repo-grounded: vendor/laravel/framework/src/Illuminate/Foundation/Application.php:863,
> 1120-1138, 1146-1153 и vendor/.../Bootstrap/RegisterProviders.php:37 — laravel/framework
> v12.62.0, installed dependency этого монорепо: registerConfiguredProviders() отрабатывает
> ВСЕ providers'ы до единого вызова Application::boot(), который сам итерирует
> $this->serviceProviders один раз)` ·
> `RAG:— (repo-grounded: vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php:163-172
> — mergeConfigFrom: no-op при configurationIsCached(), иначе array_merge(пакетный дефолт,
> уже установленный конфиг) с приоритетом уже установленного)` ·
> `RAG:— (repo-grounded: packages/core/src/ChatomServiceProvider.php,
> packages/forum/src/ForumServiceProvider.php, packages/poll/src/PollServiceProvider.php,
> packages/voice/src/VoiceServiceProvider.php, packages/core/src/Panels/PanelRegistry.php — на
> 45e14d5)`

### 7.1. Факт на якоре

| Что | Значение | Команда |
|---|---|---|
| Провайдеров с содержательным `boot()` | `3` из `4` (core, forum, poll; voice — только `register()`) | `grep -L "function boot" packages/*/src/*ServiceProvider.php` → `packages/voice/src/VoiceServiceProvider.php` |
| Fail-fast валидации конфига в существующих провайдерах | `0` | `grep -rc "assertValid\|validate()" packages/*/src/*ServiceProvider.php \| grep -vc ':0'` → `0` |
| Принудительного резолва `PanelRegistry`/`ChannelTypeRegistry`/`ExtensionRegistry` в `boot()` | `0` — все три остаются ленивыми singleton'ами | `grep -rn "app->make(PanelRegistry::class)\|app->make(ChannelTypeRegistry::class)\|app->make(ExtensionRegistry::class)" packages/*/src/*ServiceProvider.php \| wc -l` → `0` |
| `scoped()`-биндингов в монорепо | `0` | `grep -rn "app->scoped(\|->scoped(" packages/*/src --include=*.php \| wc -l` → `0` |
| `singleton()` / `bind()`-вызовов | `6` / `10` | `grep -rn "app->singleton(\|->singleton(" packages/*/src --include=*.php \| wc -l` → `6`; `grep -rn "app->bind(\|->bind(" packages/*/src --include=*.php \| wc -l` → `10` |
| `PanelRegistry::register()` на дублирующемся id | тихий перезапись, не `throw` | `packages/core/src/Panels/PanelRegistry.php:22-24` — `$this->panels[$panel->getId()] = $panel` без проверки существования ключа |

### 7.2. Выбор базы провайдера

**Варианты:** (а) plain `Illuminate\Support\ServiceProvider` для всех пакетов (канон azguard);
(б) `spatie/laravel-package-tools` `PackageServiceProvider` для всех пакетов (канон vaulter);
(в) смешанно — ядро на plain SP, feature/extension-пакеты на spatie-tools.

**Выбор:** **(а) — plain `Illuminate\Support\ServiceProvider` для ВСЕХ десяти пакетов целевого
состава** (метапакет — без провайдера вовсе, раздел 2 «Тип метапакета»).

**Обоснование:** ядро несёт замороженный приёмочный критерий `КРИТ-1` (`root/core-boundary.md`):
«Composer-граф: ядро требует только `illuminate/*` и `php`». `spatie/laravel-package-tools` не
входит в `illuminate/*` — привязка ядра к нему НАРУШАЕТ уже утверждённый критерий, а не выбор
вкуса. Это снимает вариант (б) для ядра прямо; вариант (в) остаётся формально возможным для
ОСТАЛЬНЫХ девяти пакетов, но Implementation Rules этого item'а требуют канон «на каждый пакет
целевого состава», и разный базис провайдера между core и feature-пакетами удваивает DX-модель
без компенсирующей выгоды: install-команда ядра уже полностью бесповодная (раздел 6.9, пять
собственных шагов с идемпотентностью и `--no-interaction`-веткой) и НЕ ложится на generic
`hasInstallCommand()` мастер spatie-tools (`publishConfigFile → publishMigrations →
askToRunMigrations → askToStarRepoOnGitHub`) без полной подмены его шагов — то есть DSL не
экономит код там, где экономия была бы самой заметной. Оставшаяся ценность spatie-tools
(`configurePackage()` — декларативный `hasConfigFile()`/`hasRoute()`/`hasCommand()`) сводится к
синтаксическому сахару над тем же `mergeConfigFrom`/`loadRoutesFrom`/`commands()`, которым уже
пишет каждый провайдер монорепо; принятие варианта (а) для всех пакетов делает канон единым,
проверяемым одним набором правил (`BOOT-*`) и читаемым без знания второй библиотеки.

**Цена альтернативы:** (б) дала бы feature-пакетам меньше boilerplate на типовые операции
(`hasConfigFile()` вместо явного `mergeConfigFrom` + отдельного `publishes()`) и готовый
`hasInstallCommand()`-мастер для пакетов, которым не нужна кастомная install-логика (сегодня
это НИ ОДИН — только ядро несёт install-команду, раздел 6.9); платой служит вторая библиотека в
дереве зависимостей ДЕВЯТИ пакетов ради экономии, которую ядро (самый частый кандидат на
экономию) не может забрать вовсе (`КРИТ-1`). Вариант (в) экономит те же строки ТОЛЬКО у
feature/extension-пакетов, но платит расхождением канона: разработчик, добавляющий новый
extension-пакет, обязан помнить, какой из двух базисов принят для НЕ-ядровых пакетов, и почему
у ядра — другой. Цена ВЫБРАННОГО варианта (а) названа честно: `runningInConsole()`-гард,
`publishes()`/`commands()` и `mergeConfigFrom` пишутся вручную в каждом провайдере — ровно так,
как их пишет `ChatomServiceProvider` сегодня; экономии на будущих feature-пакетах, которую дал бы
(б)/(в), монорепо не получает.

### 7.3. Инвентарь `register()`

**Допустимо — и ничего сверх:**

1. `mergeConfigFrom(<путь>, <ключ>)` — дефолты конфигурации пакета (A2, RAG выше).
2. Биндинги контейнера трёх классов (`singleton`/`scoped`/`bind` — таблица 7.6) и алиасы
   (`$this->app->alias(...)`), включая `$this->app->tag([...], <TAG-константа>)`.
3. **Push в общий config-массив ядра** (`chatom.panels`, `chatom.channel_types`,
   `chatom.extensions`) — существующий паттерн `ForumServiceProvider::registerChannelType()`/
   `registerPanel()`, `PollServiceProvider::registerDefinition()`,
   `VoiceServiceProvider::registerDefinition()`: читает текущий массив через
   `config()->get(<ключ>, [])`, добавляет СВОЙ элемент по идемпотентному guard'у
   (`array_key_exists`/`in_array`), пишет обратно `config()->set(...)`. Значения — только
   скаляры/FQCN-строки (CFG-RULE-3 контракта P2.4) — верно сегодня во всех трёх провайдерах.
   Вердикт по паттерну целиком — раздел 7.9.

**Запрещено (side-effects, откладываются в `boot()`):** `loadRoutesFrom`/`loadViewsFrom`/
`loadMigrationsFrom`/`loadTranslationsFrom`; `Route::bind`/`Route::model`; `Gate::policy`/
`Gate::define`; `Event::listen`/`Event::subscribe`; `publishes()`/`commands()`; любой I/O —
обращение к БД, HTTP, файловой системе за пределами `require` PHP-массива конфигурации;
замыкания либо объекты в значениях конфига (не сериализуются `var_export`'ом под
`config:cache`, A2). Docblock-мотивация «конфиг пушится в `register()`, потому что регистрируется
ДО построения ленивого singleton'а» (см. `ForumServiceProvider.php:25-33`,
`PollServiceProvider.php:18-27`, `VoiceServiceProvider.php:18-27`) остаётся ЕДИНСТВЕННОЙ
легальной формой side-effect-подобного кода в `register()` — она не читает и не пишет ничего,
кроме конфигурации, и потому не платит цену настоящего I/O.

### 7.4. Канон `boot()`: таблица `BOOT-*`

Порядок — ФИКСИРОВАННЫЙ для ядра (единственный пакет, несущий полный набор шагов); feature- и
extension-пакеты инстанцируют ПОДМНОЖЕСТВО тех же пронумерованных шагов (раздел 7.5), а не
собственную нумерацию — так перестановка остаётся видна по номеру независимо от пакета.

| ID | Шаг | Зачем | Почему в этой позиции | Что сломается при перестановке |
|---|---|---|---|---|
| BOOT-01 | Fail-fast валидация конфига пакета (`chatom.default_panel` — FQCN, реализующий `ChatPanelProvider`; `chatom.ids.default` — известная стратегия из `chatom.ids.strategies`; `chatom.user.resolver` — FQCN, реализующий `UserResolver`) | Ошибка конфигурации обязана падать явным сообщением на `boot()`, а не всплывать невнятным исключением внутри резолва панели/пайпа на первом запросе консьюмера (`RAG:✅ azguard п. 6 — «fail-fast config-валидация» первым шагом`) | Первый шаг: весь последующий `boot()` и рантайм полагаются на корректность базовых ключей | Отложенный на любую другую позицию — сломанный конфиг проявляется как случайное `TypeError`/`UnknownPanelException` внутри регистра или пайпа, а не как явная ошибка провайдера; диагностика растёт с секунд до часов |
| BOOT-02 | Принудительный резолв реестров (`app->make(PanelRegistry::class)`, `app->make(ChannelTypeRegistry::class)`, `app->make(ExtensionRegistry::class)`), чтобы `fromConfig()` отработал СЕЙЧАС, а не при первом обращении | Реестры — ленивые singleton'ы (7.1); без форс-резолва невалидная панель/тип канала/расширение обнаруживается не на `boot()`, а на первом реальном запросе в проде — тот же приём, которым `PanelRegistry` эталона резолвится в `packageBooted()` (`RAG:✅ azguard-vaulter-conventions.md п. 4-5`) | Сразу после BOOT-01: реестры читают уже провалидированную форму конфига, а не сырой ввод; ДО HTTP/Gate-шагов, которые полагаются на валидный `default()`-панель | Пропуск шага возвращает СЕГОДНЯШНЕЕ поведение (`0` в 7.1) — тихий lazy-резолв, при котором `UnknownPanelException`/`InvalidChannelTypeException` всплывают в середине обработки первого запроса, а не при деплое |
| BOOT-03 | `loadMigrationsFrom(__DIR__.'/../database/migrations')` — единственный источник истины схемы (раздел 6.4) | Обязан быть зарегистрирован независимо от консольного контекста, чтобы `artisan migrate` видел миграции пакета всегда | После валидации/реестров (guard-clauses раньше side-effect'ов), но до HTTP-проводки — миграции не читают роуты и не зависят от них | Перестановка после HTTP-шага не меняет наблюдаемого поведения `migrate` (миграции не читают роуты), но рвёт канон «данные раньше HTTP», единый для всех пакетов — новый читатель кода теряет предсказуемость порядка |
| BOOT-04 | Route bindings (`Route::model`/`Route::bind` на config-swappable модели) + `aliasMiddleware('chatom.user', ResolveChatomUser::class)` + `loadRoutesFrom(routes/api.php)` | Смонтировать REST-контракт (P2.5) до Gate/Event-шагов, которые на него ссылаются через middleware/policy | После миграций (роуты не должны предполагать резолв моделей раньше, чем таблицы гарантированно объявлены пакетом), до Gate/policy-шага, назначаемого на модели, уже доступные через роут | Перестановка ПОСЛЕ Gate/Event нарушает предположение «alias middleware существует раньше, чем на него можно сослаться» — будущий шаг, читающий алиас, получит неопределённое имя |
| BOOT-05 | `Gate::policy(Channel::class, ChannelPolicy::class)`, `Gate::policy(Message::class, MessagePolicy::class)` | Дженерик Gate-fallback для консьюмера, чей actor — `Authenticatable` (docblock `registerPolicies()`, `ChatomServiceProvider.php:194-205`) | После роутов (факт кода сегодня), до Event-подписки — единое правило «авторизация раньше побочных эффектов» | Перестановка после `Event::subscribe` не даёт наблюдаемого дефекта СЕГОДНЯ (ни один listener не проверяет Gate), но ломает читаемый инвариант и рискует будущим listener'ом, которому Gate понадобится раньше своего объявления |
| BOOT-06 | `Event::subscribe(BroadcastDomainEvents::class)` (ядро) / доменные `Event::listen(...)` feature-пакетов (forum: `MarkTopicNeedsRerank`, `ProjectSearchDocument`) | Мост пост-коммитных доменных фактов к транспорту вещания и доменным проекциям пакетов не должен молчать | После HTTP/Gate-проводки: подписчик читает события, порождённые send-пайплайном, который сам не поднимается раньше роутов/policy | Регистрация ДО `loadRoutesFrom` не ломает наблюдаемого поведения (`Event::subscribe` не читает роуты), но нарушает канон «инфраструктура → бизнес-эффекты» и путает порядок чтения |
| BOOT-07 | Регистрация exception-rendering (`afterResolving(ExceptionHandler::class, ...)` → JSON error map, `ChatomServiceProvider.php:212-230`) | REST-контракт кодов ошибок (`root/contracts/rest-wire.md`) обязан применяться к любому запросу независимо от порядка резолва хендлера | Последний содержательный шаг: `afterResolving` — отложенный колбэк, порядок регистрации относительно других шагов на корректность не влияет; канон держит его после доменных эффектов, потому что рендеринг ошибок — периферийная забота, не бизнес-логика | Единственный шаг канона, чья перестановка НЕ несёт материального риска сегодня (колбэк откладывается до реального резолва `ExceptionHandler`) — факт назван явно, а не замолчан; позиция фиксируется ради единообразия чтения между пакетами, а не по необходимости |
| BOOT-08 | `runningInConsole()` → `publishes([...], '<tag>')` + `commands([...])` (состав — раздел 6, P3.3) | Публикация и регистрация artisan-команд обязаны происходить строго в консольном контексте — `publishes()`/`commands()` не имеют эффекта в HTTP-воркере, но платят циклами сборки массива на каждый запрос | Последний шаг: гард `runningInConsole()` — стандартная Laravel-дисциплина (A2); после него `boot()` ничего не регистрирует | Вынос за пределы гарда заставляет КАЖДЫЙ HTTP-запрос каждого консьюмера собирать массивы `publishes`/`commands`, которые ему не нужны — лишняя работа без наблюдаемой пользы, адресат arch-теста «no console-only calls outside runningInConsole» (**P5**) |

`grep -c '^| BOOT-' root/structure.md` → `8` на этом дереве (совпадает с `≥ 8` Validation).

### 7.5. Как пакеты целевого состава инстанцируют канон

Правило (`Implementation Rules`): канон — на КАЖДЫЙ пакет, расхождения объясняются. Метапакет
(`axioma-studio/chatom`, PKG-01) — без строки: `type: metapackage` не несёт кода, автозагрузки и
провайдера (раздел 2 «Тип метапакета»); привязывать к нему шаги `BOOT-*` было бы описанием кода,
которого не существует по построению.

| Пакет | Провайдер | `register()` | `boot()` — какие `BOOT-*` | Расхождение и почему |
|---|---|---|---|---|
| `axioma-studio/chatom-core` (PKG-02) | `ChatomServiceProvider` | `mergeConfigFrom` + 6 репо-биндов + 5 singleton-реестров + push-точка сама НЕ используется (ядро — источник дефолтов, не потребитель push) | BOOT-01…BOOT-08 — полный набор | Эталон канона: единственный пакет, владеющий Gate/exception-rendering/реестрами |
| `axioma-studio/chatom-delivery` (PKG-03, рабочее имя `chatom-webhooks`) | ЦЕЛЕВОЙ, сегодня не существует как отдельный пакет (M-09/M-10 ещё в ядре) | push нет (домен не регистрирует ни панель, ни тип канала); `bind` доставочных контрактов | BOOT-03 (свои миграции outbox), BOOT-08 (команды `chatom:delivery:relay`/`chatom:delivery:prune`, раздел 6.7) | BOOT-04/05/06 отсутствуют: доставка не несёт собственных роутов/policy/событий-источников — она ПОДПИСЧИК на события ядра через пайп `BroadcastMessage`/`TriggerWebhooks` (registration — extension-points.md раздел 3), не через `Event::listen` |
| `axioma-studio/chatom-attachments` (PKG-04) | ЦЕЛЕВОЙ | `bind(AttachmentProbe::class, NullAttachmentProbe::class)` перенесённый из ядра | BOOT-03 (своя миграция вложений), BOOT-04 (свой роут `RTE-16`) | BOOT-05/06/07 у ядра остаются — вложения не несут отдельной policy/exception-карты |
| `axioma-studio/chatom-presence` (PKG-05) | ЦЕЛЕВОЙ | push отсутствует; `bind(PresenceStore::class, ...)` через ChatManager (перенос из ядра) | BOOT-04 (роуты `RTE-01`, `RTE-26…28`) | Без миграций (presence — cache/redis-стор, не таблица) — BOOT-03 не инстанцируется |
| `axioma-studio/chatom-search` (PKG-06) | ЦЕЛЕВОЙ | `bind` search-драйвера (перенос из ядра) | BOOT-04 (роут `RTE-15`) | Без миграций и без событий — тот же класс, что presence |
| `axioma-studio/chatom-push` (PKG-07) | ЦЕЛЕВОЙ | push отсутствует; реальных драйверов `0` (точка расширения) | BOOT-08 (если появится команда) — сегодня нечего регистрировать | Пакет-заготовка: до первого реального драйвера канон применяется формально |
| `axioma-studio/chatom-forum` (PKG-08) | `ForumServiceProvider` (факт кода) | `mergeConfigFrom('forum')` + push `chatom.channel_types['forum_topic']` + push `chatom.panels[]=ForumPanelProvider::class` | BOOT-03 (свои миграции), BOOT-04 (свои роуты), BOOT-06 (`MarkTopicNeedsRerank`, `ProjectSearchDocument`), BOOT-08 (`chatom:forum:rerank`) | BOOT-01/02/05/07 остаются за ядром: forum не валидирует чужой конфиг, не резолвит реестры повторно, не объявляет policy/exception-карту |
| `axioma-studio/chatom-poll` (PKG-09) | `PollServiceProvider` (факт кода) | push `chatom.extensions['chatom.poll']` — **без** `mergeConfigFrom` (нет своего config-файла, раздел 6.3) | BOOT-03 (свои миграции) | Единственный пакет БЕЗ `mergeConfigFrom` в `register()` — легально: правило требует `mergeConfigFrom` только когда пакет владеет собственным конфиг-файлом (`PUB-RULE-2`), а `chatom.poll` доливает поддерево в `chatom.extensions` |
| `axioma-studio/chatom-voice` (PKG-10) | `VoiceServiceProvider` (факт кода) | `mergeConfigFrom('voice')` + push `chatom.extensions['chatom.voice']` + `bind(AttachmentProbe::class, FfprobeAttachmentProbe::class)` | **Нет `boot()` вовсе** (факт кода, 7.1) | Легально: пакет не несёт ни миграций (render-only extension, раздел 6.3), ни роутов, ни событий — нечего инстанцировать; НЕ дефект, воспроизводится докблоком `VoiceServiceProvider.php:29-33` |

### 7.6. Дисциплина lifecycle-биндингов

| Класс биндинга | Когда применяется | Пример | Почему не другой |
|---|---|---|---|
| singleton | Состояние читается один раз из конфигурации и остаётся неизменным (read-only) на весь запрос/процесс; пересоздание платит цену `fromConfig()` без выгоды | `PanelRegistry`, `ChannelTypeRegistry`, `ExtensionRegistry`, `ChatManager`, `IdStrategyResolver`, `Chatom` (+ alias `'chatom'`) — все шесть singleton-вызовов раздела 7.1 | `bind` пересобирал бы реестр на каждый resolve (лишний `fromConfig()` каждый раз, а под нагрузкой — на каждый пайп send-конвейера); `scoped` сбрасывал бы его каждый request/job без причины — реестр не несёт per-request состояния |
| scoped | Per-request/per-job состояние, НЕБЕЗОПАСНОЕ для расшаривания между запросами под Octane/queue-воркером (процесс переживает много запросов) | Сегодня `0` occupant'ов в монорепо (`RAG:✅` факт 7.1) — первый честный кандидат: memo резолва «текущий действующий Chatable» внутри одного запроса (`ResolveChatomUser::handle()` резолвит его заново на КАЖДЫЙ вызов middleware, `ResolveChatomUser.php:35-49`; если появится второй читатель того же resolve в рамках ОДНОГО запроса, дешёвое кеширование обязано быть `scoped`, а не `singleton`) | `singleton` под Octane утёк бы актором ПЕРВОГО запроса во ВСЕ последующие в том же процессе — класс дефекта «чужой пользователь в чужом ответе»; `bind` платит полный `resolveFromRequest()` при каждом внутреннем резолве в рамках одного запроса без пользы кеша |
| bind | Config-swappable контракт, который консьюмер обязан мочь перебить в СВОЁМ провайдере, зарегистрированном ПОЗЖЕ (host всегда сильнее пакета, докблок `ChatomServiceProvider.php:121-124`, `VoiceServiceProvider.php:68-71`) | 6 репо-контрактов → Eloquent (`MessageRepository`, `ChannelRepository`, `ReactionRepository`, `PinRepository`, `MentionRepository`, `AttachmentStoreRepository`), `AttachmentProbe` → `NullAttachmentProbe`/`FfprobeAttachmentProbe`, `PresenceStore`/`PushDriver` → резолв через `ChatManager` | `singleton` кэшировал бы ПЕРВЫЙ резолв — если ядро (либо форс-резолв BOOT-02) успело материализовать инстанс до того, как `VoiceServiceProvider::registerProbe()` перебил бинд, уже заинжектированные потребители держат СТАРУЮ реализацию; `bind` гарантирует, что «последний зарегистрированный бинд побеждает» для каждого НОВОГО резолва независимо от порядка `register()` (раздел 7.10) |

**Требование комментария-обоснования.** Каждый нетривиальный биндинг (не тривиальный — это
любой НЕ-класс-сам-на-себя биндинг с реальной альтернативой) несёт комментарий «почему этот
lifecycle» — сегодня это выполнено во всех шести `singleton`-вызовах `ChatomServiceProvider`
(inline-комментарии `ChatomServiceProvider.php:81-82, 88-89, 97-100, 108-109, 140-142`) и в
докблоках трёх `bind`-биндингов feature-пакетов; правило применяется одинаково к БУДУЩИМ
биндингам вынесенных пакетов (7.5) — комментарий пишется в момент биндинга, не постфактум.

### 7.7. Канон `runningInConsole()`-блока

Гард — ПОСЛЕДНИЙ шаг `boot()` (BOOT-08). Внутри — РОВНО два вызова: `publishes([<источник> =>
<целевой путь>], '<тег>')` по одному на каждую строку `PUB-*` пакета (раздел 6.3; пакет без
собственного тега — `publishes()` не вызывается вовсе, а не вызывается с пустым массивом) и
`commands([<FQCN>, ...])` со списком команд пакета из раздела 6.7. **Механизм перечисления
«какие пакеты установлены» для install-команды ядра (раздел 6.9, шаг 2 — оставлен открытым
P3.3)** закрывается здесь: НОВЫЙ config-ключ вводить нельзя (`root/contracts/config-schema.md`
заморожен P2.4), поэтому каждый feature-пакет, владеющий `-config`-тегом, тегирует ИМЯ своего
тега константной строкой через контейнерный тег `Chatom::CONFIG_TAGS_TAG` (тот же идиом, которым
`AzGuardManager::GRANT_SOURCES_TAG` и объявленная здесь ось `Chatom::ERASERS_TAG` (EXT-16,
`extension-points.md`) уже размечают «список поставщиков» — тег, а не строковый литерал,
`RAG:✅ azguard-vaulter-conventions.md п. 4`):

```
// в register() пакета, владеющего -config тегом
$this->app->bind('chatom.publish_tag.forum', static fn (): string => 'chatom-forum-config');
$this->app->tag(['chatom.publish_tag.forum'], Chatom::CONFIG_TAGS_TAG);
```

`InstallCommand` ядра резолвит `$this->laravel->tagged(Chatom::CONFIG_TAGS_TAG)` и публикует
РОВНО перечисленные теги — состав install-команды (раздел 6.9) не меняется, механизм лишь
называет носителя. Реализация — **P7**; тест «install видит только теги установленных пакетов,
без хардкода списка» — **P5.1**.

### 7.8. Feature-флаги: три состояния слоя

Отдельной оси `chatom.features.*` не заводится (замороженное решение `root/contracts/config-schema.md`
раздел 5) — слой имеет РОВНО три состояния, все три наблюдаемы консьюмером:

| Состояние | Как достигается | Что видит консьюмер |
|---|---|---|
| **Слой не установлен** | `composer` не тянет пакет; config-файл пакета не смёржен, push из раздела 7.3 не происходит (провайдера, который бы его выполнил, в приложении нет) | Роутов пакета — `0`; миграций пакета — `0`; команд пакета — `0`; `chatom:install` печатает список ДОСТУПНЫХ (не установленных) слоёв одной строкой (раздел 6.10) — это ЛЕГАЛЬНОЕ состояние L0, а не недоделка |
| **Слой установлен, но выключен** | Единственная поддерживаемая форма — пять осей `chatom.drivers.*` (broadcast/storage/push/search/presence): значение `null` переводит ось на Null-реализацию, остающуюся в ЯДРЕ (`root/contracts/config-schema.md` §5, пункт 2) | Роуты и миграции пакета ПРИСУТСТВУЮТ (пакет физически установлен), но операция проходит через Null-драйвер без внешнего эффекта — наблюдаемо по факту «вызов не падает, но ничего не происходит вовне» |
| **Слой установлен и включён** | Пакет установлен, драйвер сконфигурирован на реальную реализацию (либо для extension/feature-пакетов без driver-оси — сам факт установки означает «включён», push прошёл) | Роуты, миграции, пайпы и события пакета работают end-to-end |

**Панельный флаг — ДРУГАЯ ось, смешивать запрещено.** `Panel::featureEnabled()`
(`participants`/`reactions`/`attachments`/`pins`/`reads`/`extra_data`/`threads`/
`mixed_participants`) переключает СХЕМУ И ПОВЕДЕНИЕ ОДНОЙ панели, а не наличие слоя в
приложении: `chatom.panels[N]->features(['attachments' => false])` убирает колонку и роут для
ЭТОЙ панели, тогда как отсутствие пакета `chatom-attachments` убирает подсистему у ВСЕГО
приложения. Правило `feature-флаг обязан выключать слой ЦЕЛИКОМ` (Code Guidance item'а)
применяется к ПЕРВОЙ оси (пакет/driver), а не ко второй (панельный флаг — сознательно локальный
инструмент, не механизм выключения слоя).

### 7.9. Вердикт: запись в конфиг ядра из `register()`

**Паттерн.** `ForumServiceProvider`/`PollServiceProvider`/`VoiceServiceProvider` пишут в
`config('chatom.channel_types'|'chatom.panels'|'chatom.extensions')` прямо в `register()`
(раздел 7.3, пункт 3). Recon (`findings/current-code-surface.md` §9) помечает паттерн
«config-cache-safe, host-declared wins», но БЕЗ теста; item предписывает не принимать это на
веру.

**Форма проверки, которой опирается вердикт (repo-grounded, не эмпирический тест):**

1. `mergeConfigFrom` (единственное место, которое реагирует на `config:cache`) — НЕ вызывается
   при пуше: `vendor/laravel/framework/.../ServiceProvider.php:163-172` — при
   `configurationIsCached()` метод целиком no-op, но feature-провайдеры пушат через
   `$this->app['config']->get()/->set()` НАПРЯМУЮ, минуя `mergeConfigFrom`, — то есть push
   исполняется НЕЗАВИСИМО от того, закэширован конфиг или нет.
2. **Host-declared wins** доказывается идемпотентным guard'ом (`array_key_exists`/`in_array`)
   САМОГО push-кода: если ключ/FQCN уже присутствует (потому что консьюмер объявил его явно в
   СВОЁМ `config/chatom.php` до кэширования, и это значение попало в закэшированный массив),
   push пропускается — что и есть «явное объявление хоста побеждает».
3. **Порядок push'ей между пакетами не имеет значения** — доказывается механикой
   `mergeConfigFrom` (пункт 1 выше): `array_merge(<пакетный дефолт>, <уже установленный
   конфиг>)` с приоритетом ВТОРОГО аргумента для КАЖДОГО топ-уровневого ключа; какой бы
   провайдер ни прочитал/записал `chatom.channel_types` первым, `mergeConfigFrom` ядра
   (когда бы он ни выполнился) не затирает уже записанное — раздел 7.10 разворачивает
   это в общее правило порядка.

**Вердикт: допустим с оговоркой.** Паттерн НЕ противоречит `mergeConfigFrom`/`config:cache`
семантике по чтению исходного кода фреймворка (пункты 1-3) — это repo-grounded аргумент, а не
исполненный тест. Утверждение «config-cache-safe» остаётся `[UNVERIFIED: эмпирически]` до
появления интеграционного теста, который реально прогоняет `artisan config:cache` →
`artisan config:clear` цикл с установленными forum/poll/voice и проверяет, что
`chatom.channel_types['forum_topic']`/`chatom.extensions['chatom.poll'|'chatom.voice']` доживают
до закэшированного состояния и до повторного некэшированного boot. **Адресат теста — P5.1**
(форма: два прогона — с `config:cache` и без, оба зелёные, плюс прогон с host-declared override,
доказывающий «host wins»). До появления этого теста снапшот P2.8 фиксирует состав, но не
доказанное поведение — тот же класс оговорки, что у publish-тегов (раздел 6.7).

### 7.10. Порядок между провайдерами и auto-discovery

**Гарантия — ФРЕЙМВОРКОВАЯ, не пакетная.** Laravel разделяет фазу `register()` и фазу `boot()`
на уровне `Illuminate\Foundation\Application`: бутстраппер `RegisterProviders` вызывает
`registerConfiguredProviders()`, который регистрирует ВСЕ провайдеры (auto-discovered из
`composer.json` `extra.laravel.providers` наравне с явно перечисленными) ДО того, как
бутстраппер `BootProviders` вызовет `Application::boot()`, а тот единственным проходом по
`$this->serviceProviders` вызывает `boot()` каждого (`Application.php:863, 1120-1138,
1146-1153`). Отсюда: **`register()` ЛЮБОГО провайдера монорепо гарантированно отработал ДО
`boot()` ЛЮБОГО провайдера монорепо**, независимо от взаимного порядка внутри каждой фазы —
composer auto-discovery такой относительный порядок между пакетами вообще не объявляет
(порядок в `vendor/composer/installed.json` — следствие разрешения зависимостей composer'ом, не
контракт).

**Почему канону 7.3/7.9 порядок ВНУТРИ фазы `register()` не нужен.** Push-паттерн читает `[]`
как безопасный дефолт (`config()->get(<ключ>, [])`), поэтому неважно, читает ли
`ForumServiceProvider::register()` config ДО или ПОСЛЕ того, как `ChatomServiceProvider::register()`
смёржил дефолты ядра — оба порядка сходятся к одному и тому же итоговому массиву (доказано
`mergeConfigFrom`'s existing-wins семантикой, 7.9). Форс-резолв реестров (BOOT-02) ПРИНАДЛЕЖИТ
фазе `boot()` ИМЕННО поэтому: он обязан читать состояние конфига ПОСЛЕ того, как ВСЕ push'и
(из `register()` каждого пакета) уже применились, а это гарантировано фазовым разделением
фреймворка, а не порядком регистрации.

**Единственное место, где порядок ВНУТРИ фазы действительно значим — `bind`-биндинги
(таблица 7.6).** «Последний зарегистрированный бинд побеждает» — здесь порядок РЕГИСТРАЦИИ
(порядок вызовов `register()` пакетов) определяет исход ТОЛЬКО если два пакета биндят ОДИН и
тот же контракт (`VoiceServiceProvider::registerProbe()` над `ChatomServiceProvider`'s
дефолтным `NullAttachmentProbe`, докблок `VoiceServiceProvider.php:68-71`); поскольку ядро
объявляет провайдер ПЕРВЫМ пунктом `require` каждого feature/extension-пакета (раздел 1.2, все
строки `PKG-03…PKG-10`), а composer гарантированно устанавливает и автозагружает ЗАВИСИМОСТЬ до
зависящего пакета, ядро физически не может быть ПОСЛЕДНИМ регистрирующимся провайдером в связке
«ядро + один слой» — но с ДВУМЯ слоями, оба перебивающими один и тот же контракт, порядок между
НИМИ (а не между слоем и ядром) остаётся композитор-зависимым и НЕ объявлен: это признанный
пробел, адресат — arch-тест «двух биндов на один контракт из разных пакетов не существует
одновременно без явного приоритета» (**P5.2**), реализация правила приоритета (если понадобится)
— **P7**.

### 7.11. Провайдер-панель и провайдер пакета: где кончается один и начинается другой

Два РАЗНЫХ понятия делят слово «провайдер», и канон обязан развести их явно, чтобы будущий
читатель не спутал их lifecycle:

- **Провайдер пакета** — обычный Laravel `ServiceProvider` (`ChatomServiceProvider`,
  `ForumServiceProvider`, …), раздел 7.2-7.8 целиком про него: регистрируется composer'ом,
  проходит `register()`/`boot()`.
- **Провайдер-панель** (`ChatPanelProvider`, EXT-02 `extension-points.md`) — АБСТРАКТНЫЙ POPO,
  НЕ `ServiceProvider`: `abstract panel(): Panel`, переопределяемые `fillMessage()`/
  `presentMessage()`/`pipes()`/`booted()`. У него нет `register()`/`boot()` вовсе — он
  ИНСТАНЦИРУЕТСЯ (`new $providerClass`, `PanelRegistry.php:39-44`) РЕЗУЛЬТАТОМ форс-резолва
  `PanelRegistry` (BOOT-02), а не Laravel-контейнером напрямую. Тот же разрыв понятий уже назван
  эталоном: vaulter's `StoragePanelProvider` — «абстрактный POPO (НЕ ServiceProvider)»
  (`RAG:✅ azguard-vaulter-conventions.md п. 4`, раздел «Панели / registry»).

**Как они не конфликтуют.** Провайдер ПАКЕТА (`ForumServiceProvider::registerPanel()`) кладёт
FQCN провайдера-ПАНЕЛИ (`ForumPanelProvider::class`) в `chatom.panels[]` идемпотентным guard'ом
(`in_array`, `ForumServiceProvider.php:127-139`) — это push-паттерн раздела 7.3, применённый к
панелям. `PanelRegistry::fromConfig()` (BOOT-02) инстанцирует default-провайдер ПЕРВЫМ, затем
каждый FQCN списка ПО ПОРЯДКУ, и **`register(Panel $panel)` пишет по КЛЮЧУ `$panel->getId()` без
проверки существования** (`PanelRegistry.php:22-24`, факт 7.1) — то есть ДВА провайдера-панели,
объявившие панель с ОДНИМ и тем же `id`, сегодня разрешаются ТИХИМ перезаписыванием (последний
в списке побеждает), а не ошибкой. Это НЕ конфликт push-механизма (он идемпотентен по FQCN
своего элемента списка), а КОНФЛИКТ доменных ID панелей — и здесь эталон расходится с
фактическим кодом: vaulter's `PanelRegistry::register()` вызывает `validate()` fail-loud
(`RAG:✅ azguard-vaulter-conventions.md п. 4`, «Панели / registry»), у chatom — нет.
**Канон обязывает:** `PanelRegistry::register()` обязан кидать именованное исключение
(`DuplicatePanelIdException` либо аналог) на повторный `id`, а не перезаписывать молча — та же
дисциплина, что `DuplicatePipePositionException` для позиций пайпов (`extension-points.md`
раздел 3.5). Реализация — **P7**; тест «два провайдера-панели с одним `id` дают fail-loud, а не
тихий выигрыш последнего» — **P5.1**.

### 7.12. Что раздел НЕ решает

| Вопрос | Адресат |
|---|---|
| Состав publish-тегов, имена artisan-команд, судьба стабов | P3.3 (раздел 6) |
| Config-ключи, их дефолты и типы, форма `chatom.rate_limits`/`peer_moderation` | P2.4 — заморожен |
| Реестр точек расширения, позиции пайпов и их состав как КОНТРАКТ | P2.6 — заморожен |
| Реализация `Chatom::CONFIG_TAGS_TAG`, fail-loud `PanelRegistry::register()`, форс-резолв BOOT-02 в коде | P7 |
| Тесты: config:cache-цикл, двойной прогон, fail-loud на дублирующемся id панели/бинде | P5.1/P5.2 |
| Порядок между двумя feature-пакетами, перебивающими ОДИН и тот же `bind`-контракт | P5.2 (arch-тест), P7 (правило приоритета) |
| Имена пакетов, composer-граф | P3.1 |
| Дифф «факт → цель» и порядок безопасного переезда | P3.5 |

## 8. Дифф «факт → цель»: таблица MOV-*

> Раздел производит **P3.5** поверх утверждённого канона разделов 1–7 (состав пакетов —
> P3.1, namespace-схема и ADR — P3.2, publishables — P3.3, ServiceProvider-канон — P3.4).
> Здесь фиксируется РАЗЛИЧИЕ между деревом `45e14d5` и целевой раскладкой — не решение (оно
> уже принято выше), а его пофайловое покрытие и оценка риска переноса. Порядок переезда —
> раздел 9. Исполнение (сам перенос кода) — P7, отдельный план по коду; здесь код не
> правится (`git status --porcelain packages clients docs planning` — пусто).

### 8.1. Таблица MOV-* — покрытие всех `42` директорий верхнего уровня плюс класс-уровневые и новые записи

Вердикт-источник — раздел 5.1 (директории) и раздел 5.2 (доменные утечки), здесь перепакован
в фиксированную форму диффа с операцией из закрытого перечня `move` / `rename-ns` / `split` /
`new` / `delete` / `stay`. Первые `42` строки — ровно директории `ls -d packages/*/src/*/`
(21 core + 13 forum + 4 poll + 4 voice, на `45e14d5`); строки `MOV-43…MOV-55` — класс- и
пакет-уровневые записи, которых директорийный список не покрывает (публичные контракты,
пересекающие границу, доменные утечки внутрь новых директорий, скелеты новых пакетов, разъезд
тестовых сьют). `delete` в перечне не встречается ни разу — план не удаляет ни одной
директории, только переносит, переименовывает, дробит или заводит новую.

| ID | Сейчас (пакет/директория) | Цель (пакет/директория) | Операция | Риск | Чем прикрыт |
|---|---|---|---|---|---|
| MOV-01 | core/Broadcasting | packages/delivery/src/Listeners (`Chatom\Delivery\Listeners\`) | move | средний — единственный класс-подписчик (`BroadcastDomainEvents`), cross-package, вне публичного контракта | alias-фаза (namespace-refactor-safety) + сьюта core/delivery зелёная на обеих сторонах шва |
| MOV-02 | core/Console | без изменений (`Console/Commands/`) | stay | низкий — `2` из `6` команд уезжают с M-09, слой не пустеет | имена команд уже канонизированы P3.3 |
| MOV-03 | core/Content | без изменений | stay | низкий — публичный вход `SEM-04` заморожен, каталог не переезжает | root/contracts/public-surface.md §6 |
| MOV-04 | core/Contracts | без изменений (19 из 21 остаются) | stay | средний — `2` контракта пересекают границу (см. MOV-43/MOV-44) | contracts-as-seam (namespace-refactor-safety) + P5.1 арх-тест |
| MOV-05 | core/Data | без изменений | stay | низкий — `Data/Attachments` уезжает с M-06, `PushNotificationData` остаётся по `REV-05` | REV-05 записан явно (раздел 4.3) |
| MOV-06 | core/Drivers | без изменений, принимает `Presence/` из ArrayPresenceStore | stay | низкий — реальные драйверы уезжают, Null-реализации остаются объявлением | root/core-boundary.md §1 |
| MOV-07 | core/Enums | без изменений | stay | низкий — кейсы Attachments/Webhooks уезжают с доменом | заморозка enum-FQCN не тронута |
| MOV-08 | core/Events | без изменений | stay | средний — `SEM-05` замораживает FQCN событий, `3` presence-события уезжают с M-07 | alias-фаза + `SEM-05` исключение названо явно (раздел 4.3) |
| MOV-09 | core/Exceptions | без изменений | stay | средний — `SEM-18` замораживает иерархию, Attachments/Drivers-исключения уезжают с M-06 | alias-фаза + `SEM-18` исключение названо явно |
| MOV-10 | core/Facades | без изменений | stay | низкий — одноклассовый публичный вход не переезжает | root/contracts/public-surface.md §6 |
| MOV-11 | core/Http | без изменений, allowlist `К-5` | stay | низкий — транспортное зеркало без домена | allowlist арх-тест P5.2 |
| MOV-12 | core/Jobs | packages/delivery/src/Jobs (`Chatom\Delivery\Jobs\`) | move | средний — единственный класс, снимает `illuminate/queue` из `require` ядра (`КРИТ-1`) | alias-фаза + числовая проверка `C6` (`illuminate/queue` → `0` после переезда) |
| MOV-13 | core/Models | без изменений (10 → 6) | stay | высокий — `4` модели уезжают с M-06; ключи `chatom.models.*`/`chatom.table_names.*` теряют `4` записи каждая — консьюмер, переопределивший такую запись в опубликованном `config/chatom.php`, ломается молча | UPGRADING-инструкция (8.2) + `CFG-03`/`CFG-04` redesign уже зафиксирован P2.4 + alias-фаза на переезжающие FQCN |
| MOV-14 | core/Panels | без изменений | stay | низкий — `6` файлов, собственных публичных контрактов нет | `DefaultChatPanel`/`ForumPanelProvider` адреса не меняются |
| MOV-15 | core/Pipeline | без изменений (9 → 9, 5 уезжают) | stay | средний — `5` пайпов переезжают на объявленные позиции `EXT-*` в свои пакеты | root/core-boundary.md §4 + `chatom.pipeline.send_message` не переименовывается |
| MOV-16 | core/Policies | без изменений | stay | низкий — база наследования `EXT-11` не переезжает | `EXT-11` override-контракт неизменен |
| MOV-17 | core/Presence | `Drivers/Presence/` в ядре (`ArrayPresenceStore`) + packages/presence/src/Drivers (`Chatom\Presence\Drivers\`, cache/redis) | split | высокий — асимметрия `К-3.5` сегодня, cross-package, FQCN меняется у `2` классов одновременно | alias-фаза + арх-тест P5.2 (закрывает асимметрию — `0` нарушений вместо сегодняшних) |
| MOV-18 | core/Repositories | без изменений | stay | низкий — `Repositories/Attachments` уезжает с M-06, шов `EXT-12` (`bind()`) не меняется | `EXT-12` контракт неизменен |
| MOV-19 | core/Schema | без изменений | stay | низкий — построитель форм и `IdStrategy` остаются, миграции вне каталога (граница P4) | схема БД — предмет P4, не этого item'а |
| MOV-20 | core/Services | без изменений | stay | средний — `4` поддомена (Attachments/Presence/Webhooks/Messages·SearchService) уезжают cross-package | alias-фаза по каждому поддомену отдельно (см. STEP-03…06) |
| MOV-21 | core/Support | без изменений, остаётся `1` класс (`Config`) | stay | высокий — `7` из `8` классов покидают каталог (`1` → chatom-attachments, `6` → новые `ChannelTypes/`/`Extensions/` ядра, см. MOV-45/MOV-46) | alias-фаза + арх-тест allowlist (снимает `2` из `3` сегодняшних нарушений `DIR-*`, третье — MOV-17) |
| MOV-22 | forum/Actions | без изменений | stay | низкий — единственный носитель слоя `Actions/`, не переезжает | риска нет — директория и FQCN не меняются |
| MOV-23 | forum/Console | без изменений | stay | низкий — одна команда, имя решает канон P3.3 | имя канонизировано P3.3 |
| MOV-24 | forum/Data | без изменений | stay | низкий | риска нет — директория и FQCN не меняются |
| MOV-25 | forum/Enums | без изменений | stay | низкий — законный случай `К-6` п. 3 (пакет владеет своим словарём) | словарь пакета не пересекает границу ядра (`К-6` п. 3) |
| MOV-26 | forum/Exceptions | без изменений | stay | низкий | риска нет — единственный класс, FQCN не меняется |
| MOV-27 | forum/Http | без изменений | stay | низкий — наследование от `Chatom\Http\Controllers\Controller` (форма `F4`) — дефект механизма связи, не раскладки | уже адресован **P7** (`root/layering-rules.md` §4) |
| MOV-28 | forum/Listeners | без изменений | stay | низкий — образец для `chatom-delivery`, сам не переезжает | риска нет — директория и FQCN не меняются |
| MOV-29 | forum/Models | без изменений, подпапка `Panel/` фанится в шесть доменных (см. MOV-47) | split | средний — `6` FQCN меняются ВНУТРИ форума, некросс-пакетный | alias-фаза + ревью-правило `К-10` (форма `Ф-3`) |
| MOV-30 | forum/Panels | без изменений | stay | низкий — `ForumPanelProvider` (доказательный потребитель `EXT-02`) адреса не меняет | `EXT-02` контракт неизменен |
| MOV-31 | forum/Pipeline | без изменений | stay | низкий | риска нет — директория и FQCN не меняются |
| MOV-32 | forum/Repositories | без изменений | stay | низкий — крупнейший слой монорепо, доменная группировка уже верна | риска нет — доменная группировка уже верна (`А-2` ADR) |
| MOV-33 | forum/Schema | без изменений | stay | низкий — использует `EXT-06` ядра, адрес не меняется | `EXT-06` контракт неизменен |
| MOV-34 | forum/Services | без изменений | stay | низкий | риска нет — директория и FQCN не меняются |
| MOV-35 | poll/Data | без изменений | stay | низкий | риска нет — директория и FQCN не меняются |
| MOV-36 | poll/Handlers | без изменений | stay | низкий — реализация объявленного реестра `EXT-04`, адрес не меняется | `EXT-04` контракт неизменен |
| MOV-37 | poll/Models | без изменений | stay | низкий | риска нет — директория и FQCN не меняются |
| MOV-38 | poll/Schema | без изменений | stay | низкий — не трогает таблицы ядра, инвариант `L4` соблюдается | инвариант `L4` неизменен |
| MOV-39 | voice/Data | без изменений | stay | низкий | риска нет — директория и FQCN не меняются |
| MOV-40 | voice/Exceptions | без изменений | stay | низкий | риска нет — единственный класс, FQCN не меняется |
| MOV-41 | voice/Probes | packages/voice/src/Drivers (`Chatom\Voice\Drivers\FfprobeAttachmentProbe`) | rename-ns | высокий — единственный класс, реализация шва `EXT-08`; консьюмер FQCN не называет напрямую (бинд делает `VoiceServiceProvider`), поэтому цена — смена одного FQCN внутри feature-пакета до `1.0.0` | alias-фаза + единственная точка привязки — `VoiceServiceProvider` |
| MOV-42 | voice/Testing | без изменений | stay | низкий — единственный `Testing/`-фейк монорепо, обязателен (5.3) | `EXT-08` контракт-шов неизменен, фейк обязателен по 5.3 |
| MOV-43 | core/Contracts/Attachments/AttachmentProbe (`CON-06`) | packages/attachments/src/Contracts/AttachmentProbe (`Chatom\Attachments\Contracts\`) | move | высокий — публичный контракт, FQCN меняется, SemVer-breaking по определению; сигнатура НЕ меняется (вердикт P2.1) | alias-фаза + UPGRADING (8.2) + `root/contracts/public-surface.md` §1 (сигнатура зафиксирована) |
| MOV-44 | core/Contracts/Attachments/AttachmentStoreRepository (`CON-07`) | packages/attachments/src/Contracts/AttachmentStoreRepository | move | высокий — тот же класс риска, что MOV-43 | то же |
| MOV-45 | core/Support/Attachments/NullAttachmentProbe | packages/attachments/src/Drivers/NullAttachmentProbe (`Chatom\Attachments\Drivers\`) | move | средний — бинд контейнера меняет FQCN реализации; согласован с MOV-43 в одном срезе (STEP-03) | STEP-03 держит контракт и реализацию в ОДНОМ атомарном срезе |
| MOV-46 | core/Models/Webhooks/OutboxMessage (`TERM-06`) | packages/delivery/src/Models/Outbox/OutboxMessage (`Chatom\Delivery\Models\Outbox\`) | move | высокий — cross-package FQCN + ключ `table_names.outbox`/`models.outbox` уходит из ядрового дефолта (CFG-03/CFG-04); имя таблицы `chatom_outbox` НЕ меняется | alias-фаза + UPGRADING (8.2) + имя таблицы неизменно (доказательство 8.3) |
| MOV-47 | (новая) core/ChannelTypes | принимает `ChannelTypeRegistry`/`ChannelTypePresets`/`ChannelTypeDefinition` из `Support/` | new | средний — `3` FQCN меняются внутри ядра (некросс-пакетно), `EXT-03` — точка расширения | alias-фаза + арх-тест allowlist P5.2 |
| MOV-48 | (новая) core/Extensions | принимает `ExtensionRegistry`/`ExtensionPresets`/`ExtensionTypeDefinition` из `Support/` | new | средний — `3` FQCN, `EXT-04` allowlist документа | то же |
| MOV-49 | (новая) packages/meta | метапакет-скелет (`composer.json`, `type: metapackage`, кода нет) | new | низкий — не несёт кода, только зависимости (раздел 1.1) | STEP-01, освобождённое имя `axioma-studio/chatom` |
| MOV-50 | (новая) packages/delivery/src | скелет пакета (NS-03) | new | низкий — пустой каркас до заселения M-09/M-10 | STEP-02, path-repository в корневом `composer.json` |
| MOV-51 | (новая) packages/attachments/src | скелет пакета (NS-04) | new | низкий | STEP-02 |
| MOV-52 | (новая) packages/presence/src | скелет пакета (NS-05) | new | низкий | STEP-02 |
| MOV-53 | (новая) packages/search/src | скелет пакета (NS-06) | new | низкий | STEP-02 |
| MOV-54 | (новая) packages/push/src | скелет пакета (NS-07) | new | низкий | STEP-02 |
| MOV-55 | tests/ (корень монорепо) | packages/*/tests (`STRUCT-3`, таблица 4.1) | split | высокий — единая сьюта фанится в `10` (`9` с кодом), каждый тест-класс переезжает следом за проверяемым классом | STEP-10 (последний, после всех переездов классов) + полный прогон каждой сьюты изолированно |

**Итого:** `55` строк `MOV-*` (`42` директории верхнего уровня + `13` класс-/пакет-уровневых);
операция `delete` не использована ни разу — план не удаляет директорий, только переносит,
переименовывает, дробит или заводит новые.

### 8.2. FQCN-риски, ломающие опубликованный конфиг консьюмера, и содержание UPGRADING

Проверено по каждому FQCN-несущему config-ключу `root/contracts/config-schema.md`
(`CFG-RULE-3` — только скаляры, массивы и FQCN-строки config-cache safe): `chatom.panels`
(`CFG-09`), `chatom.default_panel` (`CFG-10`), `chatom.extensions` (`CFG-19`),
`chatom.ids.strategies` (`CFG-05.2`) ссылаются на классы, чьи каталоги (Panels/, Schema/,
Poll/Voice-пакеты) получили вердикт `stay` без cross-package переезда — эти ключи НЕ ломаются.
Реально ломаются два ключа (оба — MOV-13):

| Что ломается | Ключ | Что уходит | Что писать в `UPGRADING` |
|---|---|---|---|
| `chatom.models.*` (CFG-04) | 10 записей → 6 | Записи моделей вложений (`attachment` и связанные) | «Если вы переопределяли `chatom.models.attachment*` в своём `config/chatom.php` — удалите: домен вложений и его модели переехали в `chatom-attachments`; переопределение делается через собственный сервис-провайдер пакета-получателя, а не через ядровой ключ» |
| `chatom.table_names.*` (CFG-03) | 10 записей → 6 | `attachments`, `outbox`, `webhook_endpoints`, `webhook_deliveries` | «Те же четыре ключа уходят из дефолта ядра; имена таблиц в БД НЕ меняются (`chatom_attachments`, `chatom_outbox`, …) — переопределение имени таблицы, если оно было, переносится в конфиг пакета-получателя» |

Публичные контракты `MOV-43`/`MOV-44` (`CON-06`/`CON-07`) не читаются из config (FQCN не
хранится ни в одном ключе — проверено выше), но меняют FQCN интерфейса: `UPGRADING` несёт
строку «интерфейс `AttachmentProbe`/`AttachmentStoreRepository` переехал в
`Chatom\Attachments\Contracts\` — обновите `use` в кастомных реализациях, сигнатура не
изменилась». Переименование publish-тега `chatom-config` → `chatom-core-config` (`PUB-01`,
раздел 6.3) уже названо адресатом установочной страницы **P8.1** — здесь не дублируется.

### 8.3. Что переезд НЕ меняет

Ни один шаг раздела 9 не меняет: (1) публичные сигнатуры контрактов
`root/contracts/public-surface.md` §1 — включая `CON-06`/`CON-07`, чья сигнатура «не меняется»
дословно по вердикту P2.1; (2) путь и форму config-ключей `root/contracts/config-schema.md`
(CFG-03/CFG-04 меняют ЧИСЛО записей словаря, не форму ключа и не его путь); (3) имена таблиц
БД (`chatom_outbox`, `chatom_attachments`, `chatom_channels`, …) — миграции и схема остаются
предметом **P4**, переезд трогает ТОЛЬКО адрес файла миграции (`loadMigrationsFrom` путь), не
DDL; (4) наблюдаемое поведение — доказательство: сьюта пакета-донора и пакета-получателя
зелёная И ДО, И ПОСЛЕ каждого `STEP-*` на его точке безопасности (раздел 9), ни один `STEP-*`
не содержит строки диффа, меняющей тело метода (найденные попутно дефекты кода — `PanelRegistry`
fail-loud, `BOOT-01`/`BOOT-02` — остаются в реестре Open risks P3.4, исполняются **P7**
ОТДЕЛЬНЫМ, помеченным как поведенческое, коммитом). Нарушение любого из четырёх пунктов
останавливает исполнение по эскалационному правилу item'а (`целевая структура требует
изменения замороженной поверхности`).

---

## 9. Порядок безопасного переезда

### 9.1. Таблица STEP-*

Дисциплина переезда namespace — трёхфазная (**alias** → **update `use`** → **hard rename**,
`skill namespace-refactor-safety`): класс переносится в целевой файл под НОВЫМ FQCN, на СТАРОМ
FQCN остаётся `class_alias`/re-export, чтобы ничего не сломалось во время переноса; затем
репо-широкая замена `use` по ПОЛНОМУ FQCN (не голому токену — коллизии префиксов, `Message` в
`MessageNotFound`); затем алиас снимается. Шаги, помеченные MOV-* с `move`/`rename-ns`/`split`
между ПАКЕТАМИ (STEP-03…07), проходят три фазы явно; внутриядровые/внутрипакетные утечки
(STEP-08/09) — та же дисциплина, но без composer-графа между сторонами.

| ID | Шаг | Что входит | Предусловие | Точка безопасности | Обратимость |
|---|---|---|---|---|---|
| STEP-01 | Composer/vendor rename | `axioma-studio/chatom` (ядро) → `axioma-studio/chatom-core`; освобождённое имя резервируется под метапакет (`STRUCT-1`); вендор `forum`/`poll`/`voice` (сегодня `chatom/`) → `axioma-studio/` | — (первый шаг) | `composer validate` в каждом из `4` `composer.json` зелёный; корневой `composer.json` (path repositories) резолвит новое имя ядра без конфликта (`composer install --dry-run` зелёный) | да — один коммит, только `composer.json`×4, `git revert`, релизных тегов `0` |
| STEP-02 | Скелеты `5` новых пакетов + метапакет | `packages/meta` (`type: metapackage`) + `packages/delivery`, `packages/attachments`, `packages/presence`, `packages/search`, `packages/push` — каждый: `composer.json` с PSR-4 из таблицы `NS-03…NS-07`, пустой `src/`, `tests/`; регистрация path repositories в корневом `composer.json` | STEP-01 (граф имён устоялся) | `composer install` в корне резолвит все `10` путей без конфликта версий; `find packages/*/composer.json \| wc -l` → `10` | да — удаление шести новых каталогов, `git revert` |
| STEP-03 | Перенос M-06 (вложения) | Контракты `CON-06`/`CON-07`, модели/сервисы/репозитории/enum/exceptions домена (MOV-13 доля, MOV-43/44/45), роут `RTE-16`; трёхфазная дисциплина на каждый класс | STEP-02 (пакет `chatom-attachments` существует) | Сьюта `chatom-attachments` зелёная НА КАЖДОМ файле после hard rename (не пакетно оптом) + сьюта ядра зелёная С алиасом на промежуточном шаге | да до снятия алиаса; после снятия — `git revert` слайса, релизных тегов `0` |
| STEP-04 | Перенос M-07 (presence) | Сервисы/драйверы cache+redis → `chatom-presence` (MOV-17 доля); `ArrayPresenceStore` остаётся в `Drivers/` ядра (асимметрия `К-3.5` закрывается); роуты `RTE-01`, `RTE-26…28`; `3` события | STEP-02 | Сьюта `chatom-presence` зелёная + тест переключения драйвера ядра (`PanelDriverOverrideTest`) зелёный без переезжающих классов | да, тот же критерий |
| STEP-05 | Перенос M-08 (поиск) | `SearchService`, `DatabaseSearchDriver`, роут `RTE-15` → `chatom-search` (MOV-20 доля) | STEP-02 | Сьюта `chatom-search` зелёная + ядро без `Services/Messages/SearchService` | да |
| STEP-06 | Перенос M-09/M-10 (outbox, вебхуки, broadcast) | `OutboxMessage` (MOV-46), `DeliverWebhook` job (MOV-12), `BroadcastDomainEvents` listener (MOV-01), команды `chatom:relay`/`chatom:prune`, доля миграций outbox/webhook → `chatom-delivery`; имя таблицы `chatom_outbox` НЕ меняется | STEP-02 | Сьюта `chatom-delivery` зелёная + миграции применяются на чистой `_test` БД без конфликта имён + `C6` (`illuminate/queue` в `require` ядра) → `False`/отсутствует | да |
| STEP-07 | Перенос M-11 (push) | `NotifyOfflineMembers` пайп → `chatom-push` на объявленную позицию (`root/core-boundary.md` §4); `PushNotificationData` ОСТАЁТСЯ в ядре (`REV-05`) | STEP-02 | Тест позиции пайпа (`chatom.pipeline.send_message`) зелёный — порядок `14` пайпов не меняется, меняется ТОЛЬКО пакет-держатель класса | да |
| STEP-08 | Внутриядровая утечка: `ChannelTypes/`+`Extensions/` | `ChannelTypeRegistry`/`Presets`/`Definition` → `ChannelTypes/` (MOV-47); `ExtensionRegistry`/`Presets`/`TypeDefinition` → `Extensions/` (MOV-48); `Support/` остаётся с одним классом `Config` | STEP-03…07 (Support/ уже избавлен от `NullAttachmentProbe`, эксклюзивно принадлежащего STEP-03) | Арх-тест allowlist `DIR-*` (P5.2) зелёный — `0` нарушений вместо сегодняшних `3` | да |
| STEP-09 | Форумная утечка `Models/Panel/` | Шесть моделей `Models/Panel/*` → `Models/{Channels,Members,Messages,Reactions,Mentions,Attachments}/` (MOV-29); внутрипакетный, `chatom-forum` границу с ядром не пересекает | — (независим от STEP-03…08; здесь размещён после ядра ради читаемой истории) | Сьюта `chatom-forum` зелёная | да |
| STEP-10 | Разнесение тестовых сьют (`STRUCT-3`) | Сьюта `tests/` (корень) → `packages/*/tests` по namespace `Chatom\*\Tests\` (таблица 4.1, MOV-55); каждый тест-класс переезжает СЛЕДОМ за классом, который он проверяет | STEP-03…09 (все классы уже на целевых FQCN — иначе тест ссылается на несуществующий `use`) | Каждая из `9` сьют с кодом (метапакет без сьюты) запускается ИЗОЛИРОВАННО (`cd packages/<pkg> && vendor/bin/pest`) и зелёная | да, тот же критерий; порог выше — переносится больше файлов |
| STEP-11 | Split-репозитории: сухой прогон (`STRUCT-2`) | Настройка `monorepo-split` (D41/D47) на `10` под-путей БЕЗ публикации тега; `SPLIT_ENABLED` остаётся `false` | STEP-01…10 терминальны | Сухой прогон split-инструмента печатает корректное поддерево КАЖДОГО из `10` пакетов; `git tag \| wc -l` остаётся `0` — публикация НЕ происходит | да — конфигурация split удаляется, ничего не опубликовано вовне |

### 9.2. Правило разделения коммитов

Каждый `STEP-*` — МИНИМУМ один коммит, изолированный от любого поведенческого изменения:
находки, попутно вскрытые ревизией (`PanelRegistry::register()` fail-loud, `BOOT-01`/`BOOT-02`,
P3.4 Open risks), исполняются **P7** ОТДЕЛЬНЫМИ коммитами вне слайсов переезда — смешение
«заодно поправили» ломает `git bisect` и делает откат непредсказуемым. `STEP-01` (composer-
переименование `4` существующих файлов) и `STEP-02` (создание `6` новых директорий) не
объединяются: разная природа диффа затрудняет ревью и откат порознь. Каждый `STEP-*` с
трёхфазной дисциплиной (`STEP-03…07`) коммитит МИНИМУМ дважды: (а) перенос файла + алиас на
старом FQCN, (б) снятие алиаса после зелёного прогона ОБЕИХ сторон шва — слияние (а)+(б) в один
коммит лишает диффа читаемости «что стало доступно под старым именем ВРЕМЕННО» и снимает
возможность частичного отката только hard-rename фазы.

### 9.3. Критерий отката и точка невозврата

До первого релизного тега (`git tag | wc -l` → `0`, раздел 6.1) каждый шаг обратим `git revert`
соответствующего коммита(ов); `STEP-11` на этом окне ничего не публикует вовне (`SPLIT_ENABLED
false`), поэтому revert не оставляет следов в split-репозиториях. **Точка невозврата** — первый
релизный тег метапакета (`REL-2`, **P8.3**), совмещённый с первой успешной публикацией
split-репозиториев (гейт того же item'а): после него смена FQCN контракта становится MAJOR по
`root/contracts/semver-policy.md`, а однажды опубликованный split-репозиторий не сливается
обратно без потери истории у консьюмера, который его уже подключил.

### 9.4. Передача строк диффа в P7.2/P7.3

Каждая строка `MOV-*` с операцией `move`/`rename-ns`/`split`/`new` (`43` из `55` — `stay` не
порождает работы) становится одним или несколькими items **P7.2**, сгруппированными ПО
`STEP-*`, к которому строка отнесена (столбец «Чем прикрыт» указывает `STEP-NN` при переезде);
разбиение и порядок P7.2 обязаны сохранить порядок `STEP-01…11`, а не переизобретать его.
Строки с риском `высокий` (`MOV-13`, `MOV-17`, `MOV-41`, `MOV-43`, `MOV-44`, `MOV-46`, `MOV-55`
— `7` строк) — обязательные записи реестра рисков **P7.3** (`namespace-refactor-safety`,
`findings/P7-rag-git-2026-07-26.md` F1–F3); критерий отката каждого `STEP-*` (9.3) становится
критерием отката соответствующего среза P7.2, а не переизобретается заново.

---

## Числа и как они получены

Команды выполняются из корня репозитория; дерево — `45e14d5`, неизменность `packages/**` и
`.github/**` относительно рабочего дерева подтверждена пустым выводом
`git diff --stat 45e14d5 HEAD -- .github packages`.

- Имя ядра — `axioma-studio/chatom`, зависимостей сверх `php`+`illuminate/*` — `0` (на `45e14d5`):
  `python3 -c "import json;d=json.load(open('packages/core/composer.json'));print(d['name'], len([k for k in d['require'] if k!='php' and not k.startswith('illuminate/')]))"`
  → `axioma-studio/chatom 0`.
- Пакетов с вендором не `axioma-studio/` — `3` (на `45e14d5`):
  `python3 -c "import json,glob;print(len([1 for f in glob.glob('packages/*/composer.json') if not json.load(open(f))['name'].startswith('axioma-studio/')]))"` → `3`.
- Workflow'ов в `.github/workflows` — `1` (на `45e14d5`): `ls .github/workflows | wc -l` → `1`.
- Каталогов `packages/*/tests` — `0` (на `45e14d5`): `find packages -maxdepth 2 -type d -name tests | wc -l` → `0`.
- PHP-пакетов в `packages/*` — `4` (на `45e14d5`): `find packages -maxdepth 2 -name composer.json | wc -l` → `4`; целевое число — `10` (таблица 1.2, из них метапакет кода не несёт).
- C1) Обращений ядра к пространствам имён feature-пакетов — `0` (на `45e14d5`):
  `grep -rn 'Chatom\\(Forum|Poll|Voice)' packages/core/src | wc -l` → `0`.
- C2) Собственных пакетов монорепо в `require` ядра — `0` (на `45e14d5`):
  `grep -E '"(chatom|axioma-studio)/(forum|poll|voice)"' packages/core/composer.json | wc -l` → `0`.
- Директорий верхнего уровня в `packages/core/src` — `21`, во всех пакетах — `42`
  (на `45e14d5`): `ls -d packages/core/src/*/ | wc -l` → `21`;
  `ls -d packages/*/src/*/ | wc -l` → `42`. По пакетам: core `21`, forum `13`, poll `4`,
  voice `4` — строк вердиктов раздела 5.1 ровно столько же (`42`).
- Каталога `packages/core/src/Testing` не существует (на `45e14d5`):
  `find packages/core/src -maxdepth 1 -name Testing | wc -l` → `0`; `Testing/`-каталогов во
  всех пакетах — `1` (`packages/voice/src/Testing`):
  `find packages -maxdepth 3 -type d -name Testing | wc -l` → `1`.
- Файлов в `packages/core/src/Support` — `8`, из них инфраструктурный `1` (`Config`), а `7`
  доменных получают целевой адрес строками раздела 5.2 (на `45e14d5`):
  `find packages/core/src/Support -name '*.php' | wc -l` → `8`.
- Файлов в корне `packages/core/src` — `3` (менеджер, фасадный менеджер, ServiceProvider),
  на `45e14d5`: `ls packages/core/src/*.php | wc -l` → `3`.
- Имён директорий верхнего уровня вне закрытого перечня `DIR-*` ADR — `3`
  (`Broadcasting/`, `Presence/`, `Probes/`), на `45e14d5`: вычитание перечня из вывода
  `ls -d packages/*/src/*/ | xargs -n1 basename | sort -u`.
- Root-namespace'ов, объявленных PSR-4 в пакетах, — `4` (на `45e14d5`), целевых — `9`
  (метапакет кода не несёт): `python3 -c "import json,glob;print([list(json.load(open(f))['autoload']['psr-4'])[0] for f in sorted(glob.glob('packages/*/composer.json'))])"`
  → `['Chatom\\', 'Chatom\\Poll\\', 'Chatom\\Forum\\', 'Chatom\\Voice\\']` (порядок —
  алфавит каталогов).
- Каталогов `packages/*/tests` — `0` (на `45e14d5`):
  `find packages -maxdepth 2 -type d -name tests | wc -l` → `0`. Целевое значение
  `STRUCT-3` (раздел 3.5) — `10`; namespace'ов сьюты в таблице 4.1 — `9`, потому что
  метапакет кода не несёт и тестировать в нём нечего. Расхождение на единицу принадлежит
  проверяемой форме `STRUCT-3`, а не namespace-схеме: уточнение ожидаемого значения —
  адресат **P3.5** (он же владелец раздела 8–9 и дельта-проверок переезда).
- Publish-тегов в монорепо — `2`, оба у ядра (на `45e14d5`):
  `grep -c "publishes(" packages/core/src/ChatomServiceProvider.php` → `2`;
  `grep -rc "publishes(" packages/forum/src/ForumServiceProvider.php packages/poll/src/PollServiceProvider.php packages/voice/src/VoiceServiceProvider.php`
  → `0` в каждом. Целевой состав — `4` тега (раздел 6.3: `PUB-01`, `PUB-03`, `PUB-04` плюс
  снятый `PUB-02`).
- Artisan-команд — `7` (`6` core плюс `1` forum), на `45e14d5`:
  `grep -rn "signature = " packages/*/src --include=*.php | wc -l` → `7`.
- Стабов генераторов — `8` (`5` extension плюс `3` panel), на `45e14d5`:
  `find packages/*/stubs -type f | wc -l` → `8`. Число `10` в `root/baseline-surface.md`
  (`CMD-07`) ошибочно; исправление внесено `root/contracts/api-snapshot.md` разделом 1.2 и
  здесь потребляется.
- Поставляемых config-файлов — `3` (на `45e14d5`): `find packages/*/config -type f | wc -l`
  → `3` (`chatom.php`, `forum.php`, `voice.php`).
- Каталогов `resources/` и `lang/` в пакетах — `0` (на `45e14d5`):
  `find packages -maxdepth 2 -type d \( -name resources -o -name lang \) | wc -l` → `0`;
  поэтому тегов `-views` и `-translations` не заводит ни один пакет (раздел 6.3).
- Тестов, выполняющих публикацию тега, — `0` (на `45e14d5`):
  `grep -rl "vendor:publish" tests/ | wc -l` → `0`. Тесты на команды есть у всех `7`:
  `for c in chatom:install chatom:make-panel chatom:make-extension chatom:panel:migrations chatom:relay chatom:prune chatom:forum:rerank; do printf '%s %s\n' "$c" "$(grep -rl "$c" tests | wc -l)"; done`
  → `1 6 1 3 1 1 1`.
- Миграций ядра, загружаемых `loadMigrationsFrom`, — `11` (на `45e14d5`):
  `find packages/core/database/migrations -name '*.php' | wc -l` → `11`.
- Релизных тегов — `0` (на `45e14d5`): `git tag | wc -l` → `0`; поэтому снятие тега
  `chatom-migrations` и переименования команд стоят сегодня ноль (раздел 6.4).
- C6) `illuminate/queue` в `require` ядра — присутствует (на `45e14d5`):
  `python3 -c "import json;print('illuminate/queue' in json.load(open('packages/core/composer.json'))['require'])"`
  → `True`; единственный потребитель — `packages/core/src/Jobs/DeliverWebhook.php`
  (`root/core-boundary.md` «Числа»), уезжает с M-09.
- Провайдеров с содержательным `boot()` — `3` из `4` (на `45e14d5`):
  `grep -L "function boot" packages/*/src/*ServiceProvider.php` → `packages/voice/src/VoiceServiceProvider.php`
  (единственный без `boot()`, раздел 7.1/7.5).
- Fail-fast валидации конфига и форс-резолва трёх реестров в существующих провайдерах — `0`
  каждого (на `45e14d5`): `grep -rc "assertValid\|validate()" packages/*/src/*ServiceProvider.php | grep -vc ':0'`
  → `0`; `grep -rn "app->make(PanelRegistry::class)\|app->make(ChannelTypeRegistry::class)\|app->make(ExtensionRegistry::class)" packages/*/src/*ServiceProvider.php | wc -l`
  → `0` — оба шага канона `BOOT-01`/`BOOT-02` целевые, не сегодняшний факт кода (раздел 7.4).
- `scoped()`-биндингов в монорепо — `0`, `singleton()` — `6`, `bind()` — `10` (на `45e14d5`):
  `grep -rn "app->scoped(\|->scoped(" packages/*/src --include=*.php | wc -l` → `0`;
  `grep -rn "app->singleton(\|->singleton(" packages/*/src --include=*.php | wc -l` → `6`;
  `grep -rn "app->bind(\|->bind(" packages/*/src --include=*.php | wc -l` → `10` (раздел 7.6).
- `PanelRegistry::register()` перезаписывает по `id` без проверки существования ключа (на
  `45e14d5`): `packages/core/src/Panels/PanelRegistry.php:22-24` — `$this->panels[$panel->getId()] = $panel`,
  `throw`/`if isset` в теле метода нет (раздел 7.11, канон обязывает fail-loud, реализация P7).
- `laravel/framework` — версия установленной зависимости монорепо (на `45e14d5`):
  `python3 -c "import json;d=json.load(open('vendor/composer/installed.json'));print([p['version'] for p in d['packages'] if p['name']=='laravel/framework'][0])"`
  → `v12.62.0`; `mergeConfigFrom` no-op при `configurationIsCached()` —
  `grep -n "function mergeConfigFrom" -A 9 vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php`
  → строки `163-172` (раздел 7.9).
- Строк `MOV-*` в таблице диффа (раздел 8.1) — `55` (на дереве закрытия item'а):
  `grep -c '^| MOV-' plans/2026.07.26-CHATOM-API-FREEZE/root/structure.md` → `55`; из них
  директорийного уровня — `42`, ровно столько, сколько строк вердиктов раздела 5.1
  (`grep -c '^| MOV-' plans/2026.07.26-CHATOM-API-FREEZE/root/structure.md` минус `13`
  класс-/пакет-уровневых строк `MOV-43…MOV-55`).
- Строк `STEP-*` в таблице порядка переезда (раздел 9.1) — `11` (на дереве закрытия item'а):
  `grep -c '^| STEP-' plans/2026.07.26-CHATOM-API-FREEZE/root/structure.md` → `11`.
- Операций диффа только из закрытого перечня (раздел 8.1) — `0` нарушений (на дереве закрытия
  item'а): `awk -F'|' '/^\| MOV-[0-9]+ \|/ {print $5}' plans/2026.07.26-CHATOM-API-FREEZE/root/structure.md | grep -vcE '^[[:space:]]*(move|rename-ns|split|new|delete|stay)[[:space:]]*$'`
  → `0`.
