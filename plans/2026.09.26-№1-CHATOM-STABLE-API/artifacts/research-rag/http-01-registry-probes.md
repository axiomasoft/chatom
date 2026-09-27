# http-01 — прямые HTTP-пробы реестров, 2026-09-26

| Команда | Результат |
|:--|:--|
| `git ls-remote --tags origin` | `refs/tags/v0.5.0` → `a99c90a8b5e6d0bd849cbdec33381ad088e7c626` |
| `curl -w '%{http_code}' https://repo.packagist.org/p2/axioma-studio/chatom.json` | 404 |
| `… /p2/chatom/forum.json` | 404 |
| `… /p2/axiomasoft/chatom.json` | 404 |
| `curl https://packagist.org/packages/list.json?vendor=axiomasoft` | `{"packageNames":[]}` |
| `… ?vendor=axioma-studio` | `{"packageNames":[]}` |
| `… ?vendor=chatom` | `{"packageNames":[]}` |
| `curl https://registry.npmjs.org/@chatom%2fclient` | 404 |
| `curl https://registry.npmjs.org/-/org/chatom/package` | `{"error":"Scope not found"}` |
| `curl https://api.github.com/repos/axiomasoft/chatom` (без токена) | not found → приватный репозиторий |

Вывод: публикаций нет (F01 §Публикация). Пустой vendor-список Packagist ≠ гарантия, что имя
vendor не зарезервировано другим аккаунтом; npm «Scope not found» ≠ гарантия доступности —
проверка при регистрации (owner-only, P14).
