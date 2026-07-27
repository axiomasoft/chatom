# Целевая раскладка монорепо chatom: пакеты, метапакет, composer-граф, split

> **Что это.** Физическая форма решения D11 (вариант C): окончательные имена пакетов на
> Packagist, роли, namespace'ы, composer-граф, метапакет «батарейки включены», режим
> локальной разработки, расположение тестовых сьют и split-механика. После первого тега
> эти решения необратимы иначе как major breaking — имя пакета меняет строку `require`
> у каждого консьюмера.
>
> **Границы документа.** Разделы 1–3 произведены item'ом **P3.1**. Разделы 4–9 —
> раскладка `src/` и namespace-схема (P3.2), publishables и генераторы (P3.3),
> ServiceProvider-канон (P3.4), дифф «факт → цель» и порядок переезда (P3.5). Статус
> строки в `## 7. Contracts` плана — `partial: разделы 1–3`; флип в `frozen` принадлежит
> **P3.5** (D56).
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
- C6) `illuminate/queue` в `require` ядра — присутствует (на `45e14d5`):
  `python3 -c "import json;print('illuminate/queue' in json.load(open('packages/core/composer.json'))['require'])"`
  → `True`; единственный потребитель — `packages/core/src/Jobs/DeliverWebhook.php`
  (`root/core-boundary.md` «Числа»), уезжает с M-09.
