# P01–P02 — аудит Grok 4.7 и завершение Sol

Дата: 2026-09-28. Состояние: команды зафиксированы; аудит и завершение по его результатам ещё не запускались.

## Запрос владельца (дословно)

> зафикмируй в плане команду для аудита, чтобы ее сделал grok 4.7 и sol сделал finish по 1-2 фазам плана

Уточнение владельца (дословно):

> Да, аудит P01 и P02, затем finish Sol

Подтверждённый объём: уже выполненные фазы P01 и P02. Приоритет этого follow-up — перед рекомендацией P03.1. Модели назначены владельцем: независимый аудитор Cursor/Grok 4.7 high; исправления и завершение Codex/GPT-6 Sol medium.

## Порядок и границы проверки

1. Grok проверяет P01: соответствуют ли архитектурные/ownership/golden/consumer гейты заявленным требованиям, достоверны ли позитивные и негативные доказательства, есть ли существенные пробелы в проверках. Исторические ошибки оформления Completion Notes оцениваются отдельно от продуктовых дефектов.
2. Grok проверяет P02: сохранены ли границы core/companions, самостоятельность Composer-пакетов и размещение JS; корректны ли strict ownership, residue/Legacy гейты и D37; доказывают ли consumer receipts и архивы текущий результат. Проверить обоснованность повторного использования прежнего design GREEN при изменениях формата и Phase Handoff.
3. Grok сохраняет findings, verdict и точную owning continuation. Продуктовые файлы он не исправляет. Неизменившиеся доказательства используются повторно; повторный полный прогон требует конкретного основания.
4. Sol исправляет подтверждённые findings через указанную owning continuation, выполняет затронутые проверки и завершает соответствующую фазу. Завершение после аудита использует свежий `audit-finalization/v1`; существующий GREEN не заменяется заранее.

Перед каждым аудитом Task оформляет адресный `audit-admission/v2` для соответствующей фазы, текущего material candidate и одного run с provenance запроса владельца и вопросами выше. Этот файл фиксирует требуемую работу и команды, а не выдаёт ещё не выполненный verdict или runtime receipt.

## Grok 4.7 — одна команда для P01 и P02

Уточнение владельца (дословно):

> надо объединить их в 1 команду, зафиксируй

Одна shell-команда запускает два отдельных аудита последовательно на одной модели. Запуск P02 происходит после завершения процесса аудита P01 с кодом 0. Вердикт первого аудита сохраняется отдельно; код процесса не заменяет GREEN/ATTENTION/RED.

```bash
agent --workspace /home/vostrikov/projects/packages/chatom --model grok-4.7-high --force --sandbox disabled --trust --approve-mcps 'task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API P01' && agent --workspace /home/vostrikov/projects/packages/chatom --model grok-4.7-high --force --sandbox disabled --trust --approve-mcps 'task:plan-audit 2026.09.26-№1-CHATOM-STABLE-API P02'
```

## Sol — finish результатов фаз

В Task `plan-design <ID> finish` завершает дизайн всего плана; синтаксиса `finish P01-P02` нет. Здесь finish означает завершение фаз после проверки: исправления выполняются owning-командой из verdict, затем `plan-close` сверяет доказательства и закрытие.

```bash
codex -C /home/vostrikov/projects/packages/chatom -m gpt-6-sol -c 'model_reasoning_effort="medium"' -a never -s danger-full-access '$ task:plan-close 2026.09.26-№1-CHATOM-STABLE-API P01'
```

```bash
codex -C /home/vostrikov/projects/packages/chatom -m gpt-6-sol -c 'model_reasoning_effort="medium"' -a never -s danger-full-access '$ task:plan-close 2026.09.26-№1-CHATOM-STABLE-API P02'
```

Если findings нет, повторная реализация не требуется. После завершения обеих фаз вновь вычислить Next; текущая продуктовая рекомендация — P03.1. Тегирование, публикация и push этим follow-up не запрашиваются.
