# HANDOFF — 2026-07-28 — after P8.2

**Next:** Item `P8.2` закрыт `🟢 Done` (`plan-run`, `sonnet/high`) — создан
`root/prior-art.md` (реестр `REF-01…08` восьми reference-источников, таблица заимствований
`BOR-01…38`, таблица отказов `REJ-01…13`, раздел «Что стало обязательством», раздел «Судьба
документа»), контракт `frozen` (D56, `15`-й из `16`). Следующий шаг — `P8.3` (релизный
процесс: SemVer, changelog, теги, split): `Exec = manual`, Routing `frontier/high`
(`plan.md` §3) — ВЫШЕ модели/effort текущей сессии (`sonnet/high` = `implementation/high`).
Форма — ЗАПУСК ВРУЧНУЮ.

| Параметр | Значение |
|:--|:--|
| Model | opus |
| Thinking | high — открытая развилка момента `1.0.0` + необратимость первого тега и первой публикации на Packagist (§3 Routing, тот же признак `frontier`, что поднял D20 P3.3, D24 P4.7, D33 P6.2) |
| Context | `continue (/clear) — ручной item` |
| Суть | P8.3: `root/release-process.md` разделы 1–6 — версионная модель, CHANGELOG-канон (Keep a Changelog 2.0.0, D42), вердикт по тегированию и split (`danharrin/monorepo-split-github-action`, D41), таблица гейтов `RG-*`, чеклист `V1-*` и момент объявления `1.0.0` (`REL-2`) |

```
Исполни item P8.3 мастер-плана 2026.07.26-CHATOM-API-FREEZE строго по его ТЗ
(plans/2026.07.26-CHATOM-API-FREEZE/phases/P8.md → блок «### P8.3»): выполни Required Reads,
закрой Scope Included, прогони КАЖДУЮ клаузу Validation с печатью фактического вывода,
закрой item по §8 (item-коммит строго по Files → отдельный bookkeeping-коммит) и напечатай
в Completion Notes коды ОБЕИХ границ строкой `write-site: pre_mutation: <код> · pre_final: <код>`.
```

Либо: `/model opus` + `/effort high` + `/task:plan-run 2026.07.26-CHATOM-API-FREEZE P8.3` (D18).

**Done:** P0 терминальна (3/3); P1 терминальна (6/6); P2 терминальна (8/8); P3 закрыта и
сверена (5/5 items, счётчик `4/5`, фаза 🟠); P4 закрыта и сверена (8/8 items, счётчик `6/8`,
фаза 🟠); P5 терминальна и проаудирована (`plan-audit P5`, вердикт **ATTENTION**, счётчик
`4/5`); P6 ТЕРМИНАЛЬНА (`5`/`5`, оба гейта владельца закрыты); P7 ЗАКРЫТА и проаудирована
(`plan-audit P7`, вердикт **ATTENTION**, `4`/`4` items, `2`/`4` 🟢: `P7.1` 🟢 `7e1a457`, `P7.2`
🟠 `a1c0f6e`, `P7.3` 🟢 `1ac4cf9`, `P7.4` 🟠 `c70d74e`).
**P8 — 2/4:** `P8.1` 🟢 `8b9a888`; `P8.2` 🟢 `2e636e0` (item-коммит; bookkeeping `a92fd18`,
фикс-коммиты журнала/Known Deviations `934f602`/`674d8d8`).

**Что сделала эта сессия (`plan-run P8.2`, `sonnet/high`):** прочитаны Required Reads P8.2
целиком (phases/P8.md Phase Context, research/00-user-intent.md §C, findings/ref-block-buzz.md
весь файл, findings/ref-block-buzz-deep.md §0/§11/§12/§14, findings/ref-chat-systems.md все
семь подразделов «(е)», root/docs-plan.md §1/§3, plan.md §5 D1–D46, plan.md §2); исполнен
P8.2 по ТЗ — реестр `REF-01…08`, таблица заимствований `BOR-01…38` (`9` `применено` с
D#-адресатом `D4`/`D8`/`D11`/`D17`/`D18`×2/`D23`×2/`D31`/`D35`, `29` честно `отложено` —
join на схемные теги требует `root/data-model.md`/`root/contracts/*.md`, вне Required Reads
item'а), таблица отказов `REJ-01…13` (минимум по одному на каждую из восьми систем), раздел
«Что стало обязательством», раздел «Судьба документа» (находка: `root/docs-plan.md` не несёт
собственной строки для `root/prior-art.md` — процитирован `## 7. Contracts` `Exported`,
тип `explanation`). Контракт `root/prior-art.md` `draft`→`frozen`. Validation `13`/`13`
passed, линтер `0 ERROR / 18 WARN`, новых `0`. **Два process-отклонения зафиксированы в
Known Deviations item'а** (статус остался `🟢`): (1) Pre-mutation Task Contract прогнан
ПОСЛЕ первой мутации, не до неё; (2) финальная `journal.jsonl`-запись дописана после
bookkeeping-коммита — исправлено фикс-коммитом `934f602`, текст Known Deviations —
фикс-коммитом `674d8d8`.

**Remaining:** P8 (`2` items ⬜ — `P8.3`/`P8.4`) — единственная нетерминальная фаза плана.
Всего терминальных items — `46` из `48`, из них 🟢 — `40`, 🟠 — `6`
(`for s in 🟢 🟠 ⬜; do grep -h "^\*\*Status:\*\* $s" plans/2026.07.26-CHATOM-API-FREEZE/phases/P*.md | wc -l; done`
→ 🟢 `40`, 🟠 `6`, ⬜ `2`, на bookkeeping-дереве этого закрытия).

**Sources of truth:** plans/2026.07.26-CHATOM-API-FREEZE/plan.md (§0 Meta, §2 Execution Rules,
§3 Routing, §4 Phase Index — **P8 `2/4` 🟡**, §5 D1–D47, §6 Update Log, §7 Contracts —
**пятнадцать** `frozen`) · roadmap.md (`:74`–`:77` — четыре solo-item'а P8, батчей нет) ·
phases/P0.md … phases/P7.md (все терминальны; **phases/P5.md несёт блок `## Audit P5 —
2026-07-28`, НЕ закоммичен** — без изменений; **phases/P7.md несёт блок `## Audit P7 —
2026-07-28`**, статус коммита не проверялся этой сессией — без изменений, см. Open risks) ·
**phases/P8.md (P8.1/P8.2 🟢, P8.3/P8.4 ⬜ — фаза 2/4)** · root/docs-plan.md (`frozen`) ·
root/prior-art.md (`frozen`, разделы 1–6: «Как читать», `REF-01…08`, `BOR-01…38`,
`REJ-01…13`, «Что стало обязательством», «Судьба документа») · root/code-plan.md (`frozen`,
разделы 1–4) · root/load-testing.md (`frozen`) · root/test-strategy.md (`frozen`) ·
root/data-model.md (`frozen`) · root/structure.md (`frozen`) · root/layering-rules.md ·
root/core-boundary.md · root/philosophy.md · root/glossary.md · root/baseline-surface.md
(join-ключ `COV-*`) · root/contracts/semver-policy.md (`SEM-01…23`, join-ключ `COV-*`) ·
root/contracts/api-snapshot.md (`SNAP-01…09`) · root/adr/0001 · root/adr/0002 ·
root/contracts/** (все `frozen`) ·
findings/P8-rag-release-docs-2026-07-26.md (F1–F6, слой 1 P8.1/P8.2) ·
findings/ref-block-buzz.md · findings/ref-block-buzz-deep.md · findings/ref-chat-systems.md
(слой 1, потреблены P8.2 полностью) · research/04-gap-list.md (`GAP-08`, `GAP-19` — приняты
`DOC-*`) · research/05-p1-premortem.md (R1, R2, R5, R10, R11, R12) · index.md ·
open-questions.md (OQ-7 — живая запись) · journal.jsonl

**Open risks:**
- **`29` из `38` строк `BOR-*` в `root/prior-art.md` — статус `отложено`, а не `применено`.**
  Новое (P8.2). Точный join на `D#`/тег для схемных заимствований (participant_hash,
  тombstone-контракты, denormalized-проекции, presence TTL и т.п.) требует чтения
  `root/data-model.md`/`root/contracts/*.md`, которые вне Required Reads P8.2 (список ровно
  восьми пунктов item'а). Не material-отклонение (Validation п. 4/5 не требует большинства
  `применено`, только закрытый статус-набор и непустой адресат у того, что `применено`) —
  адресат уточнения: следующий проход `plan-design` над P8.2, если владелец сочтёт точный
  join ценным, либо будущий план работ по коду.
- **`root/docs-plan.md` (P8.1) не несёт собственной строки `PG-*`/`DOC-*` для
  `root/prior-art.md`.** Новое (P8.2). Тип (`explanation`) взят из `plan.md` `## 7. Contracts`
  `Exported`, а не из карты P8.1, как буквально требовало ТЗ item'а — честно
  задокументировано в `root/prior-art.md` §6, не эскалировано (Validation п. 10 проверяет
  лишь наличие подстроки `docs-plan.md`, что выполнено). Адресат — `plan-design` над P8.1,
  если владелец хочет явную строку.
- **Лицензии восьми reference-источников не проверены.** Новое (P8.2). `REF-01…08` несут
  `не установлена: не проверялась этим item'ом` по всем строкам (слой 1 фактов о лицензии
  не содержит, новый research вне Scope Excluded) — публикация цитат из источников
  запрещена до проверки, адресат `root/docs-plan.md` §6 (та же переадресация, что физическая
  публикация страниц).
- **`6` вердиктов `rewrite`/`split` в `root/docs-plan.md` (`PG-05/09-14/16-19/21`) не
  исполнены физически** — вне Scope P8.1, адресат — отдельный план работ по докам. Без
  изменений.
- **Клауза Validation п. 7 item'а `P7.2` красна на строке ЧУЖОГО раздела.** Без изменений.
  Сужение формы — **`plan-design`**.
- **Замок ставится последним** (между `SLICE-03` и `SLICE-20` замораживаемая поверхность
  машинно не охраняется). Без изменений — обязанность `P7.3` (мера `RISK-04`).
- **Две строки реестра обслуживают работу, разложенную по двум срезам** (`WRK-38`, `WRK-101`).
  Без изменений — расщепление принадлежит **P7.1** через `plan-design`.
- **Реестр не несёт собственной строки на введение снапшот-гейта как файла проверки.** Без
  изменений — уточнение принадлежит **P7.1** через `plan-design`.
- **`CONFLICT-01`…`CONFLICT-05`** — без изменений, адресаты прежние (`plan-design`, P3.5, P3.1).
- **Гейт `LG-*` утверждён без единого измерения** — без изменений, обязанность `P8.3`.
- **Блок `## Audit P5 — 2026-07-28` в `phases/P5.md` НЕ ЗАКОММИЧЕН** — без изменений, посторонний
  дифф этой сессии не трогался.
- **Блок `## Audit P7 — 2026-07-28` в `phases/P7.md`** — без изменений, посторонний дифф этой
  сессии не трогался.
- **Признанный пробел доказательства (D27/R5) не закрыт** — без изменений; возврат на
  `TRG-1…TRG-6`.
- **Находки `F-3…F-8` из `Audit P7 — 2026-07-28`** — без изменений, адресат `plan-design`.
- **Линтер плана:** `0 ERROR / 18 WARN`, новых `0` (эта сессия прогнала `--baseline HEAD`
  трижды — до item-коммита, после item-коммита, после каждого фикс-коммита).
- **Дерево репозитория грязное вне скоупа плана** — без изменений от предыдущего handoff
  (`composer.json`/`.claude/**`/`.gitignore`/`.mcp.json.example`/`CLAUDE.md`/`.swissknife.json`/
  `.claude/run-report.env.ini`); исполнитель не трогал.
- **Плагин `task@swissknifeman` подключён символической ссылкой** `packages/task` (в
  `.gitignore`) — инфраструктурное предусловие среды.

**Workarounds/Deferred/Open questions:**
- workarounds: не заводились.
- deferred: без изменений (срез `SLICE-99`, `DEFER-01`/`DEFER-03`, `EXT-12`/`EXT-13`/`EXT-16`,
  `LOAD-15`/`LOAD-16`, `LOAD-17`/`LOAD-18` — принятые риски P7.3; физическое исполнение `6`
  вердиктов `rewrite`/`split` и `9` строк `DOC-*` из P8.1) плюс новое: точный `D#`/тег-join
  `29` строк `BOR-*` (P8.2, см. Open risks) и проверка лицензий восьми `REF-*`.
- open_questions: **OQ-7** — без изменений. Гейтов в плане по-прежнему два, оба закрыты
  (**P4.8**, **P6.5**). `plan-run P8.2` новых развилок владельца не открыл.
