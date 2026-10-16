FAIL

### 1. High — Из гайда выпали все retire и close+move поддерживаемых типов

`scripts/generate-upgrade-guide.php:74`, `docs/upgrade.md:34`, `tests/Fixtures/Api/transition-map.json:54`, `tests/Arch/UpgradeGuideTest.php:35`

Фильтр `target_marker !== 'internal'` снимает строку целиком. В карте так помечены все 9 переходов с публичного baseline: 5 `retire` (`AttachmentProbe` [SpiI], `AttachmentType`, `BroadcastingServiceProvider`, `PresenceServiceProvider`, `SearchServiceProvider`) и 4 `close+move` (`BroadcastingPlugin`, `OutboxRelay`, `PresencePlugin`, `SearchPlugin` → `Internal\…`). Секции «Closed or removed types» в `docs/upgrade.md` нет, `AttachmentProbe` в файле нет. `MediaProbe` и `MediaKind` видны только как добавленные типы. Правило upgrade-map говорит, что не перечисляются internal FQCN moves, а supported-типы перечисляются все; retire с `target: null` таким move не является. Текст секции обещает каждый изменившийся supported-тип. `UpgradeGuideTest` повторяет тот же фильтр.

Воспроизведение: `php8.4 scripts/generate-upgrade-guide.php --check` → exit 0, `docs/upgrade.md matches the transition map`.

### 2. Medium — Граница совместимости в docs всё ещё от rc.1

`docs/reference/wire-versioning.md:9`, `docs/reference/semver-policy.md:12`, `CHANGELOG.md:11`, `docs/upgrade.md:8`

`semver-policy.md` и ввод `docs/upgrade.md` ставят обещание на `1.0.0` и описывают `1.0.0-rc.1` как сборку, которую можно было ломать. `wire-versioning.md` по-прежнему пишет: граница с `1.0.0-rc.1`, including release candidates, и ссылается на эту же политику. `CHANGELOG.md` называет `1.0.0-rc.1` первым публичным релизом. Локальных тегов `*1.0*` и `*rc*` нет, поэтому фраза «never tagged» с тегами согласована. Ссылка `/upgrade#from-1-0-0-rc-1-to-1-0` совпадает со slug заголовка `## From 1.0.0-rc.1 to 1.0` в VitePress 1.6 (`@mdit-vue`: точка становится дефисом). Якорь `#deprecation-policy` есть: `## Deprecation policy`.

Воспроизведение: чтение этих четырёх мест. `git tag -l '*1.0*' '*rc*'` пуст.

### 3. Medium — WorkflowPolicyTest зелёный на обходах своих же правил

`tests/Arch/WorkflowPolicyTest.php:22`, `tests/Arch/WorkflowPolicyTest.php:27`, `tests/Arch/WorkflowPolicyTest.php:31`, `tests/Arch/WorkflowPolicyTest.php:50`, `.github/workflows/quality.yml:39`, `.github/workflows/ci.yml:455`

`php8.4 vendor/bin/pest tests/Arch/WorkflowPolicyTest.php`: 12 passed. Негативные фикстуры в той форме, как они записаны, дают нарушение; чистая фикстура и четыре реальных workflow проходят.

Дыры по коду правила:

- `on: [pull_request_target]` — `array_key_exists` смотрит ключи map. Список значений не считается. Фикстура использует map-форму.
- `continue-on-error` читается только у job. Step-level остаётся зелёным. В текущих workflow такого ключа нет.
- `services` и `container` не обходятся. `postgres:${{ matrix.postgres }}`, `postgres:18`, `mysql:${{ matrix.mysql }}`, `postgres:17` в bench проходят. Это ровно принятое отклонение, и тест его не фиксирует.
- Образ в `run` должен иметь registry с точкой (`ghcr.io/...`). `rhysd/actionlint:1.7.7` без `@sha256` не матчится, хотя digest сейчас на строке есть. Снятие digest у actionlint тест не краснит. `ghcr.io/gitleaks/gitleaks` без digest краснит: фикстура `unpinned-image` это покрывает.
- Многострочный `uses` без 40 hex не проходит `$`. Якоря Symfony YAML разворачивает до обхода. `./` не пинится; локальных composite actions нет. Тест сверяет `ci-gate.needs` с id job-ов и не читает списки skip в `scripts/ci-gate.sh`.

Воспроизведение: чтение правила и прогон Pest выше.

### 4. Low — Подавление cache-poisoning называет кэш restore-only

` .github/workflows/ci.yml:58` (тот же комментарий на строках 91, 163, 212, 378, 415, 584, 725, 756)

`lookup-only` нет ни в одном workflow, поэтому `actions/cache` и `setup-node` с `cache:` ещё и сохраняют кэш на `pull_request`. Эти девять шагов сидят в lint, test, coverage, consumer, gate-sensitivity, security и js. Отдельного publish/release job в `ci.yml` нет. `pull_request_target` нет. Composer кэширует `cache-files-dir`, далее `composer install`; pnpm идёт с `--frozen-lockfile`.

`docs.yml:57` кэширует npm в том же workflow, где `deploy` имеет `pages: write` и `id-token: write`, и ignore там нет. `quality.yml:44` и `bench.yml:62` тоже кэшируют без ignore. `scripts/workflow-lint.sh:27` гоняет zizmor по всем `.github/workflows` с `--min-severity=medium`. zizmor не запускался.

Воспроизведение комментария: поиск `lookup-only` пуст. Поведение zizmor на docs/quality/bench — PLAUSIBLE.

Проверено и сходится с заявленным. Все `uses:` в четырёх workflow — 40 hex, один и тот же SHA на одну и ту же метку комментария; tag-like ref, reusable workflow и `docker://` нет. SHA с тегами по сети не сверялся. `persist-credentials: false` на каждом checkout (18/18, 3/3, 2/2, 4/4). Write только у `codeql` (`security-events`), `scheduled-failure` (`issues`, только schedule после красного gate) и `docs` deploy (`pages`, `id-token`). `secrets` в `run:` нет; `GH_TOKEN` приходит через env. Единственный поправленный injection — `github.base_ref` ушёл в env (`ci.yml:72`). Оставшиеся `${{ }}` внутри `run` — статические ячейки matrix. `workflow-security` и `codeql` входят в `needs` gate и в `expected` `scripts/ci-gate.sh`; в skip-списки (`commits`, `product`, `js`) их не добавили. У обоих job нет `if`, CodeQL: `javascript-typescript` и `actions`, `build-mode: none`, на всех триггерах workflow, включая pull_request. PHP в комментарии job исключён. `dependabot.yml` в диапазоне не менялся. gitleaks и actionlint запинены digest. `bash -n` для обоих shell-скриптов и `php8.4 -l` для генератора и двух arch-тестов чистые.

Генератор сортирует типы и members, platform сортирует `sort()`, surfaces идут в порядке JSON; `--check` сравнивает байты между маркерами, ручная правка раздела его роняет. D# / PLAN4 в сгенерированном разделе нет. В коммите P4.6 нет правок публичных PHP-типов вне transition-map; `CHANGELOG.md` не менялся. В consumer-сценарий добавлены `config:show chatom` и `migrate:status` после `migrate`.