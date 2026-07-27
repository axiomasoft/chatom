# Roadmap исполнения — 2026.07.26-CHATOM-API-FREEZE

**Обновлён:** 2026-07-27 · **Соответствует plan.md:** v0.14.0 (пересобран прогоном дизайна
3/3 = `finish`; правка ремедиации D63 — route-гард в трёх групповых launch-block'ах. Состав
items, батчи и модели ремедиацией НЕ менялись: §3 Routing не пересматривался)

Карта отвечает на «какую команду дальше?» без перечитывания всего плана. Модели и effort
она НЕ переопределяет — источник истины `plan.md` §3 Routing; здесь только группировка
запусков, гейты владельца и готовые launch-block'и.

**Главный факт этой карты: батчей почти нет, и это не упущение.** План спроектирован так,
что `Inputs` каждого следующего item'а фазы ссылаются на `Deliverables` предыдущего ВНУТРИ
той же фазы (по этой же причине ни одна из девяти фаз не заявляет оркестрацию — критерий
SKILL §7 проверен пофазно и записан в `Phase Context` каждой). Критерий слияния в батч
(SKILL §9) требует ОТСУТСТВИЯ такой связи внутри группы, поэтому легален ровно один батч —
`B1` (P0.1 + P0.2, взаимно независимы). Остальные 46 items идут solo; обоснование solo у
каждого одно и то же по природе и приведено в колонке «Примечание» построчно.

**Второй факт, добавленный прогоном 3/3 (D53): порядок фаз несёт не только зависимости по
данным, но и ЦЕПОЧКУ ПРИЁМА.** Четыре приёмных реестра сшиты построчными join-гейтами:
`TST-*` (P5.1) → `LOAD-*` (P6.1) → `WRK-*` (P7.1) → `DOC-*`/`COV-*` (P8.1), плюс возврат
недоказуемого в раздел принятых рисков P7.3. Запуск приёмника раньше источника даёт
ПУСТОЙ реестр с формально зелёной Validation — переставлять порядок нельзя даже там, где
«кажется независимым».

## Карта исполнения

| Item | Batch | Запуск | Model class/Effort | Гейт владельца | Примечание |
|---|---|---|---|---|---|
| P0.1 — Вердикты по `planning/` | B1 | plan-exec серия | implementation/medium | — | взаимно независим с P0.2 (оба читают дерево `planning/`, не друг друга) |
| P0.2 — Baseline-реестр поверхности | B1 | ↑ | implementation/medium | — | тот же батч; общий вход — код на `45e14d5` |
| P0.3 — Gap-лист | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` потребляют Deliverables P0.1 и P0.2; effort high (разрешение конфликтующих требований) ⇒ `Exec = manual` |
| P1.1 — `root/philosophy.md` | solo | plan-run (manual) | frontier/high | — | solo: SSOT всех фаз, на него ссылаются P1.2–P8.4; объединять нельзя — ошибка формулировки протекает во все items |
| P1.2 — `root/glossary.md` | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P1.1; имена уходят в контракты и таблицы необратимо |
| P1.3 — Стресс-тест модели | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P1.1/P1.2; открытое решение «модель выдерживает или переделывается» |
| P1.4 — Развёртка D11 | solo | plan-run (manual) | frontier/xhigh | — | solo: `Inputs` ← P1.3; вход четырёх фаз (P2.1/P2.6/P3.1/P4.1), 18 не предписанных решений |
| P1.5 — Правило слоёв | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P1.4; инварианты `L1…L7` предписаны спекой, тир понижен D48 (effort и `Exec` не изменились) |
| P1.6 — Пирамида как контракт | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P1.4; `S1–S14` — блокирующий вход P4 и корневые теги цепочки D53 |
| P2.1 — Ревизия контрактов | solo | plan-run (manual) | frontier/xhigh | — | solo: единственный item фазы без внутрифазовых зависимостей, но его Deliverables — вход остальных семи; 21 контракт с вердиктом на каждый |
| P2.2 — Фасад | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P2.1 |
| P2.3 — События и broadcast | solo | plan-run (manual) | frontier/xhigh | — | solo: `Inputs` ← P2.1; payload связывает будущий TS SDK; вход дополнен свипом P0–P3 (F3b, D54) |
| P2.4 — Config-контракт | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P2.1; первый доказанный случай правила живой поверхности (D17) |
| P2.5 — REST-контракт | solo | plan-run (manual) | frontier/xhigh | — | solo: `Inputs` ← P2.1/P2.3; wire-контракт замораживается |
| P2.6 — Extension points | solo | plan-run (manual) | frontier/xhigh | — | solo: `Inputs` ← P2.1; несущий механизм расширяемости |
| P2.7 — SemVer-политика | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P2.1…P2.6; правило, по которому живёт весь пакет |
| P2.8 — Api-снапшот | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P2.3/P2.4/P2.5/P2.7; закрывает фазу P2 |
| P3.1 — Раскладка монорепо и split | solo | plan-run (manual) | frontier/high | — | solo: вход остальных четырёх items фазы; `STRUCT-1…3` необратимы после первого тега |
| P3.2 — Namespace-канон (ADR) | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P3.1; производит ADR-0001 и разделы 4–5 `root/structure.md` |
| P3.3 — Publishables | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P3.1/P3.2; publish-теги = публичная поверхность |
| P3.4 — ServiceProvider-канон | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P3.1/P3.3 |
| P3.5 — Дифф структуры и переезд | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P3.1…P3.4; закрывает фазу P3 |
| P4.1 — Целевые таблицы и колонки | solo | plan-run (manual) | frontier/xhigh | — | solo: вход шести items фазы; выбор ID-стратегии необратим |
| P4.2 — Индексы и keyset | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P4.1; ключ курсора уже в wire-контракте |
| P4.3 — Денормализация | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P4.1; отсюда уходит требование профиля «один горячий канал» (приём — P6.1) |
| P4.4 — Идемпотентность и конкурентность | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P4.1/P4.2 |
| P4.5 — Outbox и доставка | solo | plan-run (manual) | frontier/high | — | solo по риску, не по связям: item независим внутри фазы, но `frontier/high` против `frontier/xhigh` у P4.1 — тиры несовместимы, батч запрещён (§9) |
| P4.6 — Партиционируемость | solo | plan-run (manual) | frontier/xhigh | — | solo: `Inputs` ← P4.1/P4.2; доказательство upgrade-path по трём веткам |
| P4.7 — Миграционный контракт | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P4.1/P4.6; имя panel-таблицы в БД консьюмера |
| P4.8 — ГЕЙТ: `root/data-model.md` | solo | plan-run (manual) | frontier/xhigh | ✅ **утверждение схемы БД** | solo и не батчится по D6-инварианту: вердикт владельца посреди; не утверждено → item остаётся 🟡 |
| P5.1 — Реестр `TST-*` и бутстрапы | solo | plan-run (manual) | frontier/high | — | solo: вход остальных четырёх items фазы; ПЕРВОЕ звено цепочки D53 — адресаты вперёд (`P6.x`/`P7.x`/`P8.x`) и корневой тег в колонке «Источник» |
| P5.2 — Arch-правила и охрана заморозки | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P5.1; принимает строки со статусом `не покрывается машинно` |
| P5.3 — Гейты качества | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P5.1; разрешение расхождения эталонов |
| P5.4 — CI-матрица и коридор версий | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P5.1/P5.2/P5.3; владелец решения о коридоре версий (`VER-*`, трассировка брифа A3) |
| P5.5 — Live e2e и запись пробела | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P5.1/P5.4; закрывает фазу P5 |
| P6.1 — Приёмный реестр `LOAD-*` | solo | plan-run (manual) | frontier/high | — | solo: вход остальных четырёх items фазы; ВТОРОЕ звено цепочки — построчный join от `TST-*` (Validation 1а/1б, D53) |
| P6.2 — Стенд и точка измерения | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P6.1; `MEAS-1`/`MEAS-3` определяют смысл всех чисел фазы |
| P6.3 — Генератор датасета | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P6.1/P6.2 |
| P6.4 — Baseline и калибровка порогов | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P6.1/P6.2/P6.3; правило вывода порога объявляется ДО прогона |
| P6.5 — ГЕЙТ: gate-критерии нагрузки | solo | plan-run (manual) | frontier/xhigh | ✅ **утверждение порогов** | solo и не батчится по D6-инварианту: вердикт владельца посреди; не утверждено → item остаётся 🟡 |
| P7.1 — Сводный реестр `WRK-*` | solo | plan-run (manual) | frontier/xhigh | — | solo: сводит решения СЕМИ фаз и ищет между ними противоречия; ТРЕТЬЕ звено цепочки + раздел «Сквозная трассировка корневых тегов» (D53); вход остальных трёх items |
| P7.2 — Срезы и точки безопасности | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P7.1; открытая декомпозиция порядка работ |
| P7.3 — Риски и откат | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P7.1/P7.2; приёмник возврата «не доказывается нагрузкой» / «остаётся пробелом» (Validation 8а, D53) |
| P7.4 — Судьба `planning/` и legacy | solo | plan-exec | implementation/medium | — | solo: `Inputs` ← P7.2 (срезы `SLICE-*`); единственный `plan-exec` вне батча B1 |
| P8.1 — Док-план и покрытие поверхности | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P7.4 (`LEG-*`), P7.1 (`WRK-*` ось `доки`) и P5.1 (`TST-*` адресат `P8.x`) — ЗАМЫКАЮЩЕЕ звено цепочки, три источника приёма (D53); вход остальных трёх items фазы |
| P8.2 — Prior art | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P8.1 (тип и конечный путь назначает карта) |
| P8.3 — Релизный процесс | solo | plan-run (manual) | frontier/high | — | solo: `Inputs` ← P8.1 (док-гейт входит строкой `RG-*`); `REL-2` — момент объявления `1.0.0` |
| P8.4 — Governance- и upgrade-доки | solo | plan-run (manual) | implementation/high | — | solo: `Inputs` ← P8.3 (тот же файл, разделы 7–9); вердикт `REL-1` по `LICENSE` (трассировка брифа A4); закрывает фазу P8 и план |

## Готовые launch-block'и групп

### B1 — P0.1 + P0.2: вердикты по `planning/` и baseline-реестр поверхности

| Параметр | Значение |
|:--|:--|
| Model class | implementation |
| Effort | medium — сведение готовых recon-вердиктов и пересчёт фактической поверхности; новых решений items не открывают |
| Capabilities | — |
| Context | same-session — item |
| Суть | Серия P0.1–P0.2 одной сессией: items взаимно независимы, общий вход — дерево `planning/` и код на `45e14d5` |

```
/task:plan-exec 2026.07.26-CHATOM-API-FREEZE P0.1 P0.2
```

### S-frontier-xhigh — solo-items верхнего тира (P1.4, P2.1, P2.3, P2.5, P2.6, P4.1, P4.6, P4.8, P6.5, P7.1)

| Параметр | Значение |
|:--|:--|
| Model class | frontier |
| Effort | xhigh — кросс-фазовый синтез либо замораживание публичного контракта; effort high+ MANDATORY (§9) |
| Capabilities | — |
| Context | same-session — item (одна сессия на ОДИН item; между items — handoff и рестарт контекста) |
| Суть | Шаблон запуска для каждого `frontier/xhigh` item'а по отдельности: подставить ID; P4.8 и P6.5 дополнительно несут гейт владельца |

```
# ПЕРЕД запуском ВЫСТАВИТЬ route сессии: /model Opus  +  /effort xhigh   (frontier/xhigh)
# task:plan-run route НЕ пинит — он ИНВЕРТИРУЕТ гейт и сверяет ФАКТИЧЕСКИЙ route сессии с §3 Routing:
# undershoot по классу ИЛИ по effort → ROUTING-BLOCKED, item не исполняется. Самоатрибуция машинно
# не проверяема, поэтому забытое переключение всплывёт только на аудите фазы (D63).

/task:plan-run 2026.07.26-CHATOM-API-FREEZE <Pn.m>
```

### S-frontier-high — solo-items фронтира (P1.1–P1.3, P1.6, P2.2, P2.4, P2.7, P3.1–P3.3, P4.2–P4.5, P4.7, P5.1, P5.2, P5.5, P6.1, P6.2, P6.4, P7.2, P8.3)

| Параметр | Значение |
|:--|:--|
| Model class | frontier |
| Effort | high — открытые design-решения с необратимой ценой |
| Capabilities | — |
| Context | same-session — item |
| Суть | Шаблон запуска для каждого `frontier/high` item'а по отдельности: подставить ID |

```
# ПЕРЕД запуском ВЫСТАВИТЬ route сессии: /model Opus  +  /effort high    (frontier/high)
# task:plan-run route НЕ пинит — он ИНВЕРТИРУЕТ гейт и сверяет ФАКТИЧЕСКИЙ route сессии с §3 Routing:
# undershoot по классу ИЛИ по effort → ROUTING-BLOCKED, item не исполняется. Самоатрибуция машинно
# не проверяема, поэтому забытое переключение всплывёт только на аудите фазы (D63).

/task:plan-run 2026.07.26-CHATOM-API-FREEZE <Pn.m>
```

### S-impl-high — solo-items предписанной реализации (P0.3, P1.5, P2.8, P3.4, P3.5, P5.3, P5.4, P6.3, P7.3, P8.1, P8.2, P8.4)

| Параметр | Значение |
|:--|:--|
| Model class | implementation |
| Effort | high — предписанный канон, но конфликтующие требования или полнота больших join'ов; `Exec = manual` по деривации (effort > medium) |
| Capabilities | — |
| Context | same-session — item |
| Суть | Шаблон запуска для каждого `implementation/high` item'а по отдельности: подставить ID |

```
# ПЕРЕД запуском ВЫСТАВИТЬ route сессии: /model Sonnet  +  /effort high  (implementation/high)
# task:plan-run route НЕ пинит — он ИНВЕРТИРУЕТ гейт и сверяет ФАКТИЧЕСКИЙ route сессии с §3 Routing:
# undershoot по классу ИЛИ по effort → ROUTING-BLOCKED, item не исполняется. Самоатрибуция машинно
# не проверяема, поэтому забытое переключение всплывёт только на аудите фазы (D63).

/task:plan-run 2026.07.26-CHATOM-API-FREEZE <Pn.m>
```

### S-P7.4 — единственный solo-`plan-exec`

| Параметр | Значение |
|:--|:--|
| Model class | implementation |
| Effort | medium |
| Capabilities | — |
| Context | same-session — item |
| Суть | Оформление готовых вердиктов P0.1 в физический план операций с командой проверки |

```
/task:plan-exec 2026.07.26-CHATOM-API-FREEZE P7.4
```

## Гейты владельца (сводно)

| Где | Что утверждает | Блокирует |
|---|---|---|
| P4.8 | `root/data-model.md` — финальная схема БД (таблицы, колонки, индексы, партиционируемость, миграционный контракт) | всю фазу P5 и далее: тест-стратегия и нагрузочные профили строятся на утверждённой схеме; не утверждено → P4.8 остаётся 🟡 |
| P6.5 | `root/load-testing.md` — числовые пороги нагрузки и их место в релизе | фазу P7 (реестр `WRK-*` принимает строки `LOAD-*`) и релизные гейты `RG-*` в P8.3; не утверждено → P6.5 остаётся 🟡 |

Других гейтов в плане нет (D14/D11 закрыли гейт границы ядра). Вердикты внутри items
(`BLOCK-*`, `STRUCT-*`, `SCHEMA-*`, `MEAS-*`, `REL-*`) выносит исполнитель с записанной
ценой альтернативы — третьего гейта они не создают (R10 пре-мортема); построчные
join-гейты цепочки D53 — тоже машинные проверки внутри items, не гейты владельца.
Единственное исключение по форме: строка CLA/DCO в P8.4 несёт пометку «Подтверждается
владельцем при релизе» — она не блокирует закрытие item'а, а входит листом подтверждения
в момент релиза.

## Порядок и предусловие исполнения

Фазы закрываются последовательно (phase-first): P0 → P1 → … → P8. Порядок обязателен по
двум независимым причинам: (1) `Inputs` поздних фаз суть Deliverables ранних; (2) цепочка
приёма D53 — приёмник, запущенный раньше источника, получает пустой реестр при формально
зелёной Validation.

**Третий факт (D63): 45 из 48 items — `Exec = manual` и запускаются через `task:plan-run`,
который route НЕ пинит.** Он инвертирует гейт: сверяет ФАКТИЧЕСКИЙ route сессии с §3 Routing
и на undershoot по классу ИЛИ по effort отдаёт `ROUTING-BLOCKED`. Поэтому каждый групповой
launch-block ниже несёт копипастную строку выставления route ПЕРЕД командой — забытое
переключение даёт исполнение `frontier/xhigh`-item'а под текущим route, и самоатрибуция
машинно не проверяема: расхождение всплывёт только на аудите фазы.

**Бюджет дизайна израсходован: `Design Passes` = 3/3** (прогон 1 — детализация девяти фаз,
прогон 2 — RAG-свип P0–P3 и ревизия §3, прогон 3 — `finish`). Ремедиация находок
design-аудита (2026-07-27, D56–D65) прогоном дизайна НЕ является и счётчик не двигает.
Исполнение начинается ПОСЛЕ ЗЕЛЁНОГО `plan-audit design` (SKILL §5) — первый заход дал
вердикт `RED`, находки закрыты ремедиацией, требуется повторный заход.

```
/task:plan-audit 2026.07.26-CHATOM-API-FREEZE design
```
