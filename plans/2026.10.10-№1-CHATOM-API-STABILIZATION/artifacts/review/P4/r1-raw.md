FAIL

### 1. High — `verify-qualified` принимает прогон самого тега `v*` за квалификацию

`plans/2026.10.10-№1-CHATOM-API-STABILIZATION/phases/P4/P4.7.json:12`, `knowledge/p4-release.json:29`, `decisions/D38.json:19`, `decisions/D36.json:18`

D38 и отказ от варианта C в D36 требуют зелёные workflows именно candidate-прогона на SHA до тега `v1.0.0`. P4.7 задаёт `verify-qualified.sh` иначе: последний run с тем же `head_sha` на push тега `candidate/*` или `v*`, `conclusion=success`. Self-test перечисляет green, missing workflow, skipped, empty runner, failed, другой SHA и не содержит кейс «зелёный push `v*` без candidate-run».

Сценарий: на SHA без зелёного `candidate/*` ставится `v1.0.0`. Push тега запускает CI/Quality/Bench/Docs (триггеры P4.4). Пока они не success, qualify в `release.yml` падает. После их success `workflow_dispatch` того же тега проходит qualify, build и release. Чеклист P4.10 V1 при этом локальный, в workflow его нет. Обратная сторона того же правила «последний run»: push `v1.0.0` на уже зелёный candidate SHA открывает новые runs; qualify смотрит уже их, а не candidate-прогон. Незаконченный или упавший повтор снимает прежнюю квалификацию.

Воспроизведение: текст P4.7 и D36/D38. Скрипта ещё нет.

### 2. High — baseline до `v1.0.0` — это `v0.5.0`, приёмка P4.9 с этим не сходится

`knowledge/p4-release.json:14`, `decisions/D37.json:19`, `phases/P4/P4.5.json:10`, `phases/P4/P4.5.json:13`, `phases/P4/P4.5.json:157`, `phases/P4/P4.9.json:77`, `phases/P4/P4.9.json:81`

Резолвер: наибольший достижимый тег `^v(\d+)\.(\d+)\.(\d+)$`, и только при его отсутствии — `candidate/1.0.0-<N>`. `v0.5.0` этому шаблону соответствует и является предком HEAD (`a99c90a8`, `git merge-base --is-ancestor` → 0). D36 прямо фиксирует, что кроме `v0.5.0` тегов нет. Ветка candidate в резолвере до появления `v1.0.0` не выбирается.

Дальше три требования расходятся. P4.9 V1 требует, чтобы `baseline-ref.php` напечатал `candidate/1.0.0-*`, иначе exit 1. P4.9 V4 ждёт `bc-gate.sh` с exit 0 и пустым breaking «против candidate tag», а резолвер подставит `v0.5.0`, то есть весь переход 0.5 → 1.0. P4.5 V6 на текущем дереве ждёт `no baseline yet` и exit 0, с оговоркой «нет candidate/v1 тегов». Self-test P4.5 поднимает временный repo только с `candidate/1.0.0-1` и эту историю не видит.

Воспроизведение: `git tag -l 'v*'` → `v0.5.0`; предок HEAD; regex и V1/V4/V6 в указанных строках.

### 3. Medium — создание `v1.0.0` сразу меняет baseline, а V6 это не проверяет

`phases/P4/P4.10.json:11`, `phases/P4/P4.10.json:59`, `phases/P4/P4.10.json:93`, `knowledge/p4-release.json:14`

Ruleset в scope — deletion, non_fast_forward, update для `refs/tags/v*` и `refs/tags/candidate/*`. Создание первого `v1.0.0` эти правила не останавливают. После push резолвер из находки 2 возвращает `v1.0.0` как максимальный stable, даже если qualify в `release.yml` упал и архивов нет. Откатить тег тот же ruleset уже не даёт. V6 проверяет только `length >= 1` у активного ruleset с `target == tag`: набор include и типы rules в команду не входят.

Воспроизведение: команда V6 в `P4.10.json:93`. Поведение GitHub для чужого tag-ruleset — PLAUSIBLE.

### 4. Medium — notes релиза вызывают скрипт, который версию не принимает

`knowledge/p4-release.json:29`, `scripts/changelog-slice.php:8`

Workflow на все теги `v*` берёт notes так: `php scripts/changelog-slice.php 1.0.0`. Скрипт ждёт имя каталога `packages/<package>` и при ином аргументе пишет usage и выходит с кодом 2. Каталога `packages/1.0.0` нет. В validation P4.7 отдельной проверки notes нет, поэтому буквальная сборка release-job падает до `gh release create`.

Воспроизведение: контракт в шапке `changelog-slice.php` и команда в `p4-release.json:29`.

### 5. Medium — локальная команда G8 вызывает режим, которого нет

`knowledge/p4-release.json:19`, `scripts/mutation.php:19`, `phases/P4/P4.4.json:12`, `phases/P4/P4.8.json:168`

Карта G8 задаёт предквалификацию `php scripts/mutation.php --package=<p> --zone=<z> --mode=release`. Usage скрипта — `--mode=full|pr`. P4.4 для tag-профиля и P4.8 V11 уже пишут `--mode=full`. ReleaseGateMapTest по scope проверяет, что файл из `local` существует, и не проверяет, что флаги принимает CLI. Команда из карты, скопированная в `gate-map.json` и запущенная P4.8 («все команды local»), завершится usage-ошибкой.

Воспроизведение: строка usage `mutation.php:19` и ячейка G8 в `p4-release.json:19`.

### 6. Medium — текст подавления cache-poisoning не описывает ключ

`.github/workflows/ci.yml:58`

Фикс r1 #4 заменил формулировку ignore. Комментарий говорит, что кэш ключуется хешем lockfile и пишется read-only pull_request jobs. Рядом ключ — `composer-lint-${{ hashFiles('composer.json') }}`, плюс `restore-keys: composer-lint-` без хеша. `lookup-only` нет. Тот же шаг стоит на workflow с `push` (main и `v*`), `schedule` и `workflow_dispatch`, не только на `pull_request`. Те же комментарии на строках 91, 163, 212, 378, 415, 584, 725, 756. `docs.yml:60` по-прежнему `cache: npm` без ignore; это была рекомендация r1, zizmor здесь не перезапускался.

Воспроизведение: чтение `ci.yml:58-62`. Прогон zizmor не входил в разрешённые команды.

### 7. Medium — CHANGELOG оставляет обещание rc.1 внутри будущего `[1.0.0]`

`CHANGELOG.md:11`, `docs/reference/semver-policy.md:12`, `phases/P4/P4.8.json:11`

Политика, `docs/reference/wire-versioning.md:9` (фикс r1 #2), ввод `docs/upgrade.md:27` и `UPGRADING.md:3` ставят границу совместимости на `1.0.0`, а `1.0.0-rc.1` описывают как незатеганный переход. `CHANGELOG.md:11` по-прежнему называет `1.0.0-rc.1` первым публичным релизом. P4.6 этот файл не меняет. P4.8 переименовывает `## [Unreleased]` в `## [1.0.0]` и не трогает это предложение, так что оно попадает в раздел 1.0.0. V6 пункта P4.6 этот файл не сканирует.

Воспроизведение: `CHANGELOG.md:11` и scope P4.8.

Проверено и сходится. Цикла в `depends_on` нет: P4.4 → P4.5 → P4.7; P4.1 блокирует P4.2 и дальше P4.8–P4.10; P4.3 и P4.6 от runner не зависят и уже `done_with_deviations`. Параллельно с P4.4–P4.7 можно вести только работу вне общих workflow: `depends_on` пускает P4.2 одновременно с P4.4, оба правят `ci.yml`/`quality.yml`/`docs.yml`, а batches ставят P4.2 после P4.7. У G1–G12 в карте есть CI job; у G11 локальной команды нет по тексту карты. Матрица текущего `ci.yml` совпадает с `docs/support-matrix.json` (PHP 8.4/8.5, Laravel 12/13, PostgreSQL 17/18, MySQL 8.4/9.7, Node 22/24). Release-профиль описан как расширение: `CHATOM_FULL_SEEDS` уже включается на `refs/tags/`, PR остаётся на `pull_request`. В текущих workflow top-level `contents: read`; `contents`/`id-token`/`pages`/`issues`/`security-events` write только у codeql, scheduled-failure и docs deploy; `persist-credentials: false`; внешние `uses` — 40 hex, init/analyze CodeQL — один SHA; gitleaks — digest. Фиксы r1 #1 и #3 держатся: `php8.4 -l` и `bash -n` чистые, `generate-upgrade-guide.php --check` exit 0, Pest `WorkflowPolicyTest` и `UpgradeGuideTest` — 20 passed. Retire и close+move публичного baseline попадают в гайд как removed / closed (internal), строки `Internal\` в секции нет, D35 (`tearDownInteractsWithMigrations` и смена `$id` presence) в сгенерированном разделе есть. Каталог `tests/Support/db-known-red/mysql.json` пуст: `|| true` у MySQL pest не делает job зелёным, известный flake остаётся на P4.2.