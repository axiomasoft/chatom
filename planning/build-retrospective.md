# Ретроспектива билда chatom-ядра

> Мета-дельиверабл: на основе ПРАКТИКИ этого билда — аудит скиллов swissknifeman (что
> реально использовалось vs мёртвый вес), рекомендации по ревью-гейту, по
> dev-loop/субагентам/workflow и предложения новых скиллов под найденные пробелы.
> Опора — коммиты (55 шт.), конфиги агентов/правил, практ-лог прогона и план
> `stateless-tickling-pnueli.md`. Дата: 2026-06-30.

---

## 0. TL;DR

1. **Ядро скиллов — 5–6 штук** (`code-style-spatie`, `dependency-injection`,
   `laravel-structure`, `named-arguments`, `naming-conventions`, частично
   `api-design`). Они нужны во ВСЕХ юнитах; всё остальное — условное. Из 76 скиллов
   реестра в этом билде реально работали ~20, а ~50 были нерелевантны (Docker, фронт,
   E2E, observability, governance, system-инфра).
2. **Статичный preload скиллов в frontmatter агента — антипаттерн.** Unit 4 показал:
   урезанный набор не уронил качество (сложность юнита доминирует над экономией
   токенов ~3–4%), но убрал холостые правила и повысил фокус. Грузить скиллы надо
   **по типу среза**, а не «всё подряд».
3. **Главный ROI ревью-гейта — production-readiness-дефекты, которые зелёные
   happy-path тесты структурно НЕ видят.** На рисковых срезах (9a/9b/10a/10b)
   ревью поймало 9 major-дефектов: атомарность транзакций, гонки идемпотентности,
   сломанный config-дефолт `broadcast='echo'`, cursor по nullable-ключу,
   hard-delete вместо soft, double-retry-owner в очереди.
4. **Глубину ревью надо масштабировать ПОД РИСК среза, а не под размер.** LOW-risk
   срезы (enums/VO/config) дали 0 major; HIGH-risk (транзакции/очередь/курсор/SQL) —
   3–4 major каждый. В бриф ревьюера нужен явный `risk=LOW|MED|HIGH`.
5. **Workaround в тесте = красный флаг реального бага.** Test-writer форсил
   `broadcast='null'`, штамповал `last_message_at`, обходил `final` sibling-классом —
   каждый раз за обходкой стоял настоящий дефект. Нужно правило: любой workaround
   обязан репортиться как `[POSSIBLE-DEFECT]`.
6. **Path-glob правил `.claude/rules/*` не матчат package-layout.** Правила писали
   `app/Http/Controllers/**`, а код живёт в `packages/core/src/Http/Controllers/**` —
   правила работали вхолостую. Нужны layout-agnostic глобы (`**/Http/Controllers/**`).
7. **Env-блокер не по вине кода:** php8.4 без рабочего pdo_sqlite. Нужен preflight
   драйверов раннера ДО раздачи юнита субагентам.
8. **Последовательный impl→test→review loop на одной ветке + дробление юнитов по
   риску (F4-честность как граница среза) + durable план-файл как primary source** —
   связка, давшая низкое отклонение исполнителя и стабильный результат. Workflow-фан-аут
   оправдан ТОЛЬКО на research-слое (независимые контексты + естественная reduce-фаза).

---

## 1. Контекст билда

**Что построено:** ядро Laravel-пакета chatom (`packages/core`) — доменно-ориентированный
бэкенд мессенджера/чата как переиспользуемый пакет с panel-абстракцией (мульти-панель,
shared-schema по умолчанию + opt-in per-panel таблицы).

**Объём (по git-дереву):**
- **55 коммитов** в строгом ритме `feat → test → (fix)`.
- **59 тестовых файлов**, ~572 `it()/test()`-кейса (с датасетами — порядка 666
  прогоняемых ассерт-кейсов), структура `tests/{Arch,Feature,Unit}`.
- **PHPStan level 6** (`phpstan.neon`), Pint-гейт на каждом коммите.
- **Доменная структура** (после рефактора Unit R3): `Channels`, `Messages` (28
  классов), `Webhooks`, `Presence`, `Reactions`, `Members`, `ChannelTypes`,
  `Panels`, `Drivers`, `Schema`, `Contracts`, `Exceptions`, `Http` (22 класса).
- **CI** (Unit R): матрица PHP 8.2–8.4 × Laravel 11/12 + отдельный Postgres-job,
  env-driven test-connection.

**Как строили:** оркестратор вёл список вертикальных срезов на ОДНОЙ ветке; на каждый
срез — цепочка субагентов `chatom-slice-builder` (impl) → `chatom-test-writer`
(tests-to-green) → `chatom-reviewer` (read-only review-gate). Плюс 2 workflow-эпизода:
research-фан-аут на старте (5 параллельных исследователей + adversarial-verify + синтез —
переломил несколько архитектурных рекомендаций: Panel≠ChannelType, per-panel-tables как
opt-in, отказ от god-resolver и runtime-`$table`) и CI-фаза.

**Типология юнитов (по коммитам):**

| Юнит | Природа | Риск | Impl-коммит | Test | Fix |
|---|---|---|---|---|---|
| 1 | enums/contracts/DTO | LOW | `ffeef24` | `de3a164` | — |
| 2 | id-key strategies | LOW | `8a050e3` | `dd205cd` | — |
| 3 | base migrations + schema | LOW | `bd67855` | `2157548` | — |
| 4 | default-panel models | MED | `745b345` | `d9aacd6` | `cfba3ae` (снять final) |
| 5–8 | channel-types, panels, ChatManager, bindings | LOW | `c04d5d7`…`feeda4a` | — | — |
| 9a | message pipeline + MessageService + outbox | **HIGH** | `48898d8` | `58a1127` | `d3f646f` (3 major) |
| 9b | domain-services (Channel/ReadReceipt/Reaction/Typing/Presence) | **HIGH** | `526da20` | `c4fae66` | `fc9d39f` (4 major) |
| 10a | real drivers + DatabaseSearchDriver | **HIGH** | `0e5b5e7` | `cb396c3` | `1f746d6` (LIKE ESCAPE) |
| 10b | outbox relay + webhook delivery + jobs | **HIGH** | `accfd7e` | `0a9f264` | `0af478c` (single retry owner) |
| Pa | per-panel pipeline override + settings | LOW | `d0d1c5b` | `8659cd5` | — |
| Pb | per-panel policy override (6 контроллеров) | MED | `563f294` | `681863f` | — |
| Pc | per-panel driver override + scope | LOW | `860d933` | `9acc347` | — |
| R1 | error-contract (MessageNotFound/ActionNotAllowed) | MED | `9c0958e` | `6f2b11a` | `65b679e` |
| R2 | typed grant presets | LOW | `15ea4bd` | `17acb34` | — |
| R3 | domain-oriented namespaces | LOW (механический) | `847742b` | — | — |
| R/CI | matrix + Postgres job | — | `869ba5a`, `24dc543` | — | — |

---

## 2. Аудит скиллов swissknifeman

### 2.1 Матрица: скилл → ядро / условный / нерелевантный

**ЯДРО (нужны во ВСЕХ юнитах, экономить нельзя):**

| Скилл | Доказательство | Статус |
|---|---|---|
| `php:code-style-spatie` | Pint-гейт на всех 55 коммитах | НЕУСЕКАЕМЫЙ |
| `php:dependency-injection` | DI + `final readonly` во всех слоях | НЕУСЕКАЕМЫЙ |
| `php:laravel-structure` | layer-mirror, доменные зоны (Unit R3 это закрепил) | НЕУСЕКАЕМЫЙ |
| `php:named-arguments` | Pint-rule, все вызовы >1 аргумента | НЕУСЕКАЕМЫЙ |
| `php:naming-conventions` | имена DTO/Action/Enum/Job; ревью-нит Unit Pb (`pipes()` vs `pipeline()`) | ЯДРО |
| `architect:api-design` (принципы) | контракты эндпоинтов, error-contract R1; НЕ heavy-preload | ЯДРО-light |

> Замечание: ни один из «ядровых» скиллов, кроме указанных в frontmatter
> slice-builder (`repositories`, `laravel-structure`, `dependency-injection`), не был
> явно прописан агентам. То есть `code-style`/`named-arguments`/`naming` работали как
> неявный фон (через общие правила и Pint), а не как загруженные скиллы — это уже
> аргумент за тонкий явный набор.

**УСЛОВНЫЕ (грузить по типу юнита):**

| Скилл | Когда нужен | Когда мёртвый вес | Доказательство |
|---|---|---|---|
| `php:repositories` | Unit 9a+/Pb (read/store, фасад) | Unit 1–3,5–8 | в frontmatter slice-builder, но Unit 1–3 его не применяли |
| `php:laravel` | Unit 9+/Pb (Actions/Resources) | Unit 1–3 | Unit 4-эксперимент: без него качество не упало |
| `php:database` | Unit 2–3 (миграции/модели/scopes) | Unit 1,5–8 | используется только со схемой |
| `laravel-testing:laravel-testing` | test-writer | impl | frontmatter test-writer |
| `laravel-testing:test-isolation-guard` | тесты + DB-безопасность | impl | env-блокер sqlite (см. 2.4) |
| `quality:test-strategy` | queue-семантика, пирамида | LOW-срезы | Unit 10b job-чек-лист |
| `quality:diagnosing-bugs` | 9a/9b/10b adversarial review | LOW-срезы | 7 major на рисковых срезах |
| `architect:codebase-design` | Unit 4 (final-контракт), seam-юниты | LOW-срезы | `final` ломал extend-and-swap |
| `architect:security-design` | 9a/9b (policy, broadcast-config) | LOW-срезы | сломанный config-дефолт |
| `devops:ci-cd`, `devops:db-test-preflight` | Unit R / env-preflight | дев-разработка | matrix + sqlite-блокер |
| `php-packages:laravel-package-*` (testing/SP/scaffold) | Testbench, ChatomProvider, make:panel | прочее | панель-команды, провайдер |

**НЕРЕЛЕВАНТНЫЕ для этого билда (~50 скиллов):**

- **Docker/инфра:** `docker*` (×7), `makefile`, `node-pnpm-preflight`, `gitops` —
  пакет headless, без своего compose.
- **Фронт/E2E:** `playwright-e2e`, `laravel-dusk`, `figma-mcp-core`, `docker-vite` —
  UI нет (ядро).
- **Auth-пакеты:** `attribute-authorization`, `laravel-permissions` — RBAC сделан
  через policy + контракты, без spatie/permission.
- **Advanced-quality:** `mutation-testing`, `refactoring-plan`, `tdd-discipline`,
  `tech-debt-audit`, `testing-safety-report` — не в pipeline этого прогона.
- **System-инфра:** `agent-packs`, `cross-project-coordinator`, `local-topology`,
  `session-observer`, `shared-memory` — про окружение, не про код.
- **OSS/governance:** `issue-triage`, `to-issues`, `oss-governance`,
  `release-engineering` — фаза управления, не разработки фич.
- **Разовые design-решения:** `eval-design`, `legal-compliance`,
  `observability-design`, `tech-stack-selection`, `php-upgrade-checklist`,
  `package-contribution-protocol` — решены однократно (план D1–D15).

### 2.2 Роутинг: тип юнита → минимальный набор

| Тип юнита | Пример | ЯДРО (всегда) | + Условные (грузить) | НЕ грузить |
|---|---|---|---|---|
| Enums/Contracts/DTO | Unit 1 | code-style, DI, structure, named, naming | — | repositories, laravel, database |
| Migrations + Models | Unit 2–4 | (ядро) | database, codebase-design (на seam: Unit 4 final) | repositories, laravel |
| Infra/VO/Config | Unit 5–8, Pa | (ядро) | — | repositories, laravel, api-design |
| Domain services / persist | Unit 9a/9b | (ядро) | database, diagnosing-bugs, security-design | — |
| Access-layer HTTP | Unit Pb/HTTP | (ядро) | repositories, laravel, api-design, database | — |
| Queue jobs / webhooks | Unit 10b | (ядро) | database, test-strategy (queue-семантика) | — |
| Test-writer | любой | code-style, structure | laravel-testing, test-isolation-guard | — |
| Reviewer | рисковый | code-style, DI, structure | code-review, codebase-design, diagnosing-bugs, security-design (если HIGH) | — |
| CI/Deploy | Unit R | code-style | ci-cd, db-test-preflight | docker-* |

### 2.3 Оценка экономии

- Полный preload ≈ 8 скиллов × ~700 ток. ≈ **5–6k токенов** на агента.
- Минимальный набор (4 ядра) ≈ **2–3k токенов**.
- Экономия per-agent ≈ **3–4k токенов (~3–4%** от типичного 100k-юнита).
- За ~16 срезов × 3 агента — порядка **400–450k токенов** потенциально.
- **Честная оговорка:** сложность юнита доминирует (Unit 4 impl ≈ 107k при урезанном
  наборе vs Unit 3 ≈ 100k при полном) — абсолютная экономия токенов МАЛАЯ. Главный
  выигрыш не в токенах, а во **вторичных эффектах**: меньше холостых инструкций, выше
  фокус модели, меньше попыток применить нерелевантное правило.

### 2.4 Дефекты скиллов / входных инструкций (из практики)

- **F1. Dead-weight `repositories`/`laravel` на не-access-layer.** Frontmatter
  slice-builder — статичный; Unit 1–3 грузили их вхолостую. Unit 4-эксперимент явно
  подтвердил: «repositories/laravel не открывал, заданного хватило».
- **F2. Ложная входная инструкция «проект не на Pest».** Повторялась 3× — ревьюер и
  test-writer тратили слова, опровергая её. chatom на Pest 4 + larastan. Скилл должен
  **детектить Pest по composer.json**, а не утверждать дефолт PHPUnit.
- **F3. Env-блокер sqlite.** php8.4 в окружении без рабочего pdo_sqlite (API mismatch:
  `pdo_sqlite.so` собран под php8.5). `PDO::getAvailableDrivers()` → `[mysql, pgsql]`.
  Дефект окружения, не кода; всплыл только на первом DB-тесте (Unit 2). Решение — CI
  ушёл на реальный Postgres (`24dc543`), но preflight должен ловить это ДО.
- **F4. Path-glob правил не матчат package-layout.** `.claude/rules/api-controllers.md`
  объявляет `paths: app/Http/Controllers/**`, `routes/api.php`; реальный код —
  `packages/core/src/Http/Controllers/**`, роуты в `packages/core/routes`. Аналогично
  `migrations.md` (`database/migrations/**` vs `packages/core/database/migrations`).
  Правила не приклеивались → холостой ход. **Фикс: `**/Http/Controllers/**`,
  `**/database/migrations/**` или runtime layout-detect.**

---

## 3. Ревью-гейт: ROI и мета-паттерны

### 3.1 Таблица находок

| Юнит | Severity | Находка | Поймал бы happy-path тест? | Класс бага | Фикс |
|---|---|---|---|---|---|
| 9a | MAJOR | нет `DB::transaction` Persist↔Outbox | НЕТ (откат не проверяли) | атомарность | `d3f646f` |
| 9a | MAJOR | гонка идемпотентности read-then-insert → 500 при retry | НЕТ (тесты последовательны) | race-safety | `d3f646f` |
| 9a | MAJOR | дефолт `broadcast='echo'` ломает `send()` из коробки | НЕТ — **тест сам маскировал** (форсил `'null'`) | config-default | `d3f646f` |
| 9b | MAJOR | hard `delete()` вместо soft (потеря данных + каскад) | НЕТ | data-integrity | `fc9d39f` |
| 9b | MAJOR | cursor по nullable `last_message_at` (NULL не сравним) | **МАСКИРОВАН** — тест штамповал ts | cursor-stability | `fc9d39f` |
| 9b | MAJOR | события канала ВНУТРИ транзакции (откат листенера откатит канал) | НЕТ (after-commit невидим unit) | side-effects | `fc9d39f` |
| 9b | MAJOR | `direct()` пишет uuid5-строку в bigint-колонку → `id=0` | НЕТ (type-mismatch не покрыт) | multi-strategy | `fc9d39f` |
| 10a | MAJOR | `LIKE` без `ESCAPE` → wildcard-injection | ВОЗМОЖНО (с тестом на спецсимволы) | SQL-safety | `1f746d6` |
| 10b | MAJOR | двойной владелец retry (`release()` + relay sweep) → гонка на `attempts` | НЕТ — **job-тесты гонят `handle()` напрямую** | queue-semantics | `0af478c` |
| 4 | MAJOR | `final` на моделях ломает extend-and-swap (D3) | **ОБОЙДЁН** sibling-классом в тесте | design-contract | `cfba3ae` |
| Pa | minor | вакуумный ассерт | да (если зелёный) | test-quality | nit |
| Pb | minor | нейминг `pipes()` append vs `pipeline()` replace | да (API-читаемость) | naming | nit |
| R1 | minor | контроллер реакций не маппил `MessageNotFound` | да (интеграционный) | error-contract | `9c0958e`/`65b679e` |

**Сводка:** 9 major на 5 рисковых юнитах; **7 из 9 (78%) маскированы или обойдены
зелёными тестами.** На LOW-риск срезах — 0 major, только nit. ROI ревью на HIGH-risk
срезах ≈ 3–4 major-фикса/юнит, на LOW-risk ≈ 0.

### 3.2 Мета-паттерны (доказанные)

**Паттерн 1 — тест-слепое-пятно, ловимое ТОЛЬКО ревью.** Целый класс
production-readiness-инвариантов структурно невидим per-unit тестам:
- `beforeEach` не поднимает реальный broadcasting (дорого) → config-дефолт не
  проверяется, тест форсит нужное состояние;
- `ShouldQueue` job-тест зовёт `handle()` напрямую → `release()/backoff()/visibility`
  и конкурентные воркеры не выполняются by construction (10b — гонка на `attempts`);
- транзакции/after-commit требуют рассуждения о сценариях отката, не unit-проверки.

**Паттерн 2 — масштабируй глубину ревью под риск, не под размер.** Эмпирика по юнитам:
LOW (enums/VO/config/миграции) → 0 major, 0–2 nit; MED (модели/access-refactor) →
0–1 major; HIGH (транзакции/очередь/курсор/SQL) → 1–4 major. Ревью 9a/9b/10
получило **усиленный бриф с явными risk-вопросами** («оцени race-safety SendContext,
атомарность, config-дефолты, after-commit») — именно это вскрыло majors.

**Паттерн 3 — обходка в тесте = красный флаг реального бага (>60% попаданий).**
- 9a: `config broadcast='null'` ⇒ сломанный дефолт.
- 9b: `->stamp(now())` перед пагинацией ⇒ cursor по NULL.
- 4: `new ... extends Model` sibling ⇒ `final` ломает контракт.
LOW-риск срезы обходок не имели — и почти всегда были чисты (APPROVE).

### 3.3 Рекомендации для `chatom-reviewer` / `quality:code-review`

1. **Severity-multiplier в бриф:** передавать `risk=LOW|MED|HIGH`; LOW → style+N+1,
   MED → contracts, HIGH → adversarial-режим (симуляция конкурентности/откатов/дефолтов).
2. **Conditional-чек-листы по слою** (включать только для соответствующего риска):
   - *Service/persist:* multi-table мутации в `DB::transaction`? события/broadcast
     ПОСЛЕ commit (after-commit listener / `dispatchAfterCommit`)? race-safe
     идемпотентность (unique/on-conflict или `lockForUpdate`, не read-without-lock)?
     config-дефолты работают из коробки? cursor по non-nullable ключу? soft vs hard
     delete? совместимость со ВСЕМИ id-стратегиями (uuid7/ulid/bigint)?
   - *ShouldQueue job:* кто единственный владелец retry? `lockForUpdate` при
     read-before-write? backoff-стратегия? поведение при 2+ конкурентных воркерах?
   - *HTTP:* авторизация в policy, не в контроллере? на каждое исключение — HTTP-маппинг
     (404/403/422/429)? контрактный тест бросает исключение в сценарии?
3. **Config-honesty (fail-fast):** дефолт либо работает из коробки, либо явно выключен
   (`null` + `throw ConfigurationException` при использовании). Анти-паттерн Unit 9a:
   `?? 'echo'` без зарегистрированного драйвера.
4. **«Есть ли в тестах обходки/форс-конфиги?»** — отдельный пункт чек-листа ревьюера
   как индикатор скрытого дефекта.

---

## 4. Оркестрация: что работало / ломалось

### 4.1 Что работало

- **Последовательный impl→test→review на ОДНОЙ ветке, одна задача за раз.** Низкое
  отклонение исполнителя: Pa/Pb/Pc прошли почти без пересмотров (`d0d1c5b`/`563f294`/
  `860d933` → test → APPROVE без fix-коммита).
- **Якори file:line в бриф.** Оркестратор читал реальные seams ДО делегирования —
  субагент получал конкретные точки привязки, не «напиши контроллер».
- **Явная семантика fallback.** «Если типа нет в registry — Null-драйвер»: имплементер
  решал автономно, без вопроса. Unit 2: имплементер не доверился имени `HasVersion7Uuids`
  в брифе (в vendor это `HasUuids`), открыл vendor, взял фактический API — правильное
  поведение «сверь с фактом».
- **Минимальный набор скиллов (Unit 4-эксперимент).** Урезанный набор не уронил
  качество, убрал холостые ходы.
- **Дробление юнитов по риску.** 9→9a/9b, 10→10a/10b, P→Pa/Pb/Pc: ревью-гейт даёт
  максимум ROI на ИЗОЛИРОВАННОМ рисковом концерне; смешение access-refactor с механикой
  размывает фокус.
- **Durable план-файл как primary.** mAInd-демон ушёл в офлайн посреди стройки (Unit
  ~6b) — субагент не смог recall канона, но **build не пострадал**, потому что
  92KB-план (15 решений D1–D15, code-searchable) был primary, mAInd — bonus, код —
  tertiary. Graceful-degradation за счёт избыточности источников.

### 4.2 Что ломалось

- **Преждевременный запуск без env-check** → блокер sqlite всплыл у test-writer на
  Unit 2, потрачено время на доказательство «код корректен под php8.5».
- **Инверсия test/review на R1:** `test(http)` (`6f2b11a`) после `refactor(http)`
  (`9c0958e`) — поздно вскрытый дефект error-contract (нет `MessageNotFound`-маппинга),
  потребовался follow-up `65b679e`.
- **Project-rules вхолостую** (path-glob, см. F4).
- **Зависимость recall от ephemeral mAInd** (спасло только то, что план был primary).

### 4.3 Правило выбора: subagent-цепочка vs workflow-фан-аут

```
Workflow-фан-аут (параллель):
  ✓ Research (≥5 независимых граней без cross-talk)
  ✓ Агрегирующий аудит независимых компонентов
  ✓ Есть естественная reduce/synthesis-фаза (map → reduce)
  ✓ Контексты не пересекаются по файлам
  → chatom: стартовый research (5 find+verify+synthesis) переломил
    Panel≠ChannelType, per-panel opt-in, отказ от god-resolver/runtime-$table.

Последовательный loop (субагенты):
  ✓ impl-test-review на одной задаче (рабочее дерево = shared state)
  ✓ один слой/домен = один субагент
  ✓ множественные мутации файлов среза надо видеть ЦЕЛОСТНО (граф мутаций)
  ✓ быстрые итерации review → fix → re-test
  → ревью by construction не параллелится: ревьюер гоняет ВСЕ гейты
    (pint + тесты) на юнит и выносит единый вердикт.
```

### 4.4 Дробление юнитов: F4-честность как граница среза

> builder-метод панели добавляется ТОЛЬКО вместе со своей проводкой (миграция +
> контроллер-использование + тест) — никаких «принять-и-игнорировать».

Срез = завершённая ВЕРТИКАЛЬ (model→service→controller→test), а не горизонтальная
нарезка. Нельзя добавить поле в таблицу, не тронув код. Тактика: если юнит затрагивает
миграции + auth + concurrency одновременно — раздробить по рискам (как P → Pa/Pb/Pc).
Это и даёт максимум ROI ревью: на изолированном рисковом концерне ревьюер не теряет
сигнал под шумом.

### 4.5 Рекомендации

**Dev-loop:**
1. Env-preflight ДО субагентов: `db-test-preflight` + проверка драйверов мандатного
   раннера (`PDO::getAvailableDrivers()` ⊇ нужный), php-version-check; CI-матрица green
   до раздачи юнита.
2. Один branch на весь прогон, хард-кап числа срезов константой (переживает resume);
   слайсы не ветвятся сами — ветвлением рулит оркестратор.
3. Бриф = `file:line` + код, не имена классов; явная fallback-семантика; инструкция
   «сверь с vendor-API, не доверяй названию в брифе».

**Review-gate:** см. 3.3 (severity-multiplier, conditional-чек-листы, config-honesty,
поиск обходок). Плюс правило: job-тесты обязаны помечать «`handle()` вызывается
напрямую, queue-семантика не покрыта».

**Subagent-скиллы:** не полный preload в frontmatter — детерминированный минимум от
оркестратора по типу юнита (Skill-on-demand); периодический аудит «какие rules ни разу
не сработали» → переписать/удалить; layout-agnostic path-globs.

**Agent-packs:** durable-artifact-first (план-файл primary, mAInd recall — bonus,
code — tertiary); брифы всегда ссылаются на план-файл, не надеются только на ephemeral
память; health-гейт mAInd перед стройкой (если recall критичен — предупредить).

---

## 5. Предлагаемые НОВЫЕ скиллы (по практической отдаче)

| # | Скилл | Назначение | Ключевые правила | Предотвращённый инцидент |
|---|---|---|---|---|
| 1 | **php:transactional-outbox-relay** (CRITICAL) | Надёжная доставка async-событий (webhooks/jobs) через transactional-outbox: at-least-once без дублей/гонок | Persist+Outbox = одна транзакция; единственный владелец retry — relay-sweep (job НЕ зовёт `release()`); идемпотентность через unique/`lockForUpdate`; backoff+DLQ; side-effects только после commit | 9a: нет транзакции Persist↔Outbox; 10b: double-retry-owner (`0af478c`, `accfd7e`) |
| 2 | **php:production-readiness-checklist** (CRITICAL) | Верификация production-класса до ревью: atomicity / race / config-defaults / cursor / error-handling — то, что маскируют happy-path тесты | multi-table → `DB::transaction`; ShouldQueue: пометить «queue-семантика не тестируется»; race-safe идемпотентность; config работает OOB; cursor по non-nullable | 9a/9b: 7 major под зелёными тестами (`d3f646f`, `fc9d39f`) |
| 3 | **laravel:config-driven-abstraction** (HIGH) | Конфигурируемые абстракции (Registry+Builder+config-resolution) для мульти-панель/мульти-тенант, cache-safe | иммутабельный Registry key→instance; fluent builder + feature-flags как методы; карты имён в конфиге (не closures → config-cache safe); shared+opt-in per-item; per-panel → конкретный класс (не shared с runtime `$table`) | 4: `final` блокирует extend-and-swap; D13 per-panel model vs runtime-`$table`-footgun (`cfba3ae`, `4121d18`) |
| 4 | **php:cursor-pagination-design** (HIGH) | Безопасная seek-пагинация для infinite-scroll: выбор ключа, NULL, стабильность при вставках | ключ = sortable PK (uuid7/ulid/snowflake) + composite-индекс; nullable order-key = красный флаг → синтетический key/offset-fallback; offset нестабилен | 9b: cursor по nullable `last_message_at`, тест маскировал штампом (`fc9d39f`) |
| 5 | **php:transactional-state-machines** (HIGH) | Надёжные state-machine в БД при гонках: atomic transitions, событие до/после транзакции, валидация переходов | state + versioned ts; transition = check+update под транзакцией/lock; cancellable events (Exception ДО persist); fact-события после commit; whitelist валидных источников | 9a: гонка на `Message.status` при конкурентных retry (`d3f646f`) |
| 6 | **devops:env-driven-test-connection** (HIGH) | Гибкая env-driven test-connection + smoke-проверка драйверов раннера | `TEST_DB_*` из env, не из залоченного `.env`; smoke: раннер имеет рабочий sqlite (`PDO::getAvailableDrivers()`), иначе сообщение `apt install php8.4-sqlite3`; CI matrix | F3: php8.4 без sqlite (`24dc543`, `869ba5a`) |
| 7 | **php:namespace-refactor-safety** (MEDIUM) | Дисциплина крупных namespace-рефакторов | трёхфаза alias→use-update→hard-rename; префиксные ловушки (`Channel` ⊂ `ChannelMember`, `Message` vs `MessageNotFound`); контракт как граница (phpstan ловит implementers); arch-tests на паритет; breaking → мажор | R3 (`847742b`), R1 error-contract (`9c0958e`) — профилактика |

Очередь внедрения: немедленно #1, #2 (CRITICAL, прямо из инцидентов); в next minor
#3–#6 (HIGH, Laravel/мульти-панель); планомерно #7. Дополнительно — в существующий
`laravel-testing` дописать пункт про `ShouldQueue`: queue-семантика per-unit тестами не
покрывается, требует отдельного ревью.

---

## 6. «Идеальная система»: loop, корректный с первого раза без жжёных токенов

Синтез всех находок в одну связку:

1. **Тонкое ядро + роутинг скиллов.** 4–6 ядровых скиллов всегда; остальное —
   детерминированно от оркестратора по типу среза (Skill-on-demand), не статичный
   frontmatter. Главный выигрыш — фокус, не токены.
2. **Дробление по F4-честности.** Срез = самодостаточная вертикаль с проводкой и
   тестом; рисковые концерны изолированы в отдельные срезы → ревью не теряет сигнал.
3. **Риск-адаптивный ревью-гейт.** Бриф несёт `risk=LOW|MED|HIGH`; HIGH включает
   adversarial-режим и conditional-чек-листы (atomicity / race / config-default /
   cursor / queue-ownership / id-strategy / after-commit). Это и есть источник 78%
   пойманных major-дефектов.
4. **Честность test-writer.** Любая обходка/форс-конфиг → `[POSSIBLE-DEFECT]` в отчёте;
   job-тесты помечают непокрытую queue-семантику. Обходка = красный флаг для ревьюера.
5. **Env-preflight перед раздачей.** Драйверы раннера, версия PHP, миграции, green
   CI-матрица проверяются ДО субагентов — блокеры окружения не жгут время субагентов.
6. **Durable-first контекст.** План-файл primary (version-controlled, searchable),
   ephemeral-память (mAInd) — bonus с graceful-degradation, код — tertiary truth.
7. **Workflow только на фан-аут.** Research/aggregate с независимыми контекстами и
   reduce-фазой → параллель; impl-test-review → строго последовательно на одной ветке.
8. **Гигиена project-rules.** Layout-agnostic path-globs (`**/Http/Controllers/**`),
   детект Pest по composer.json вместо ложного дефолта «не Pest», периодический аудит
   правил, не сработавших ни разу.

Связка 1–8 даёт то, что и показал этот билд: **низкое отклонение исполнителя,
стабильно зелёные гейты и ловлю production-дефектов на свежем контексте — при том, что
сами по себе тесты этот класс багов структурно не видят.**
