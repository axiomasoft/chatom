<!-- plan-projection
projection: decision-open-questions
projection_version: v1
source_scope: decisions/
through: 2026-09-28/D38
inputs_sha256: 8a64e5409759bbc5339518f2f88e8bea6cbd0f359b9c52f3481e43326d544d12
generated_by: task plan-views decisions
-->

# Открытые развилки

> Не править руками: это генерируемый вид.

| ID | Date | Status | Items | Решение |
|:--|:--|:--|:--|:--|
| D32 | 2026-09-26 | proposed | P02.2, P08.4 | **Предложение (default, если P08.4 не решит иначе):** узаконить ребро `forum → attachments` на тех же условиях, что `voice-message → attachments` (только `#[Spi]` attachments), и дописать его в правило рёбер `root/architecture.md`. **Промежуточно (P02, D-P02-09 досье `research/P02-design.md`):** существующая скрытая зависимость объявляется явно — `axiomasoft/chatom-forum` требует `axiomasoft/chatom-attachments: self.version`; forum-панель не меняется. |
| D38 | 2026-09-28 | proposed | P03.1 | 1. Snapshot acceptance: six newly exported types plus OutboundEventSink and OutboxConsumer already exported by P02; all eight target types exported, lost=[]. 2. Golden acceptance: allow FQCN-import updates in EventGoldenTest.php, Support/GoldenBroadcastDriver.php and Support/GoldenWorld.php only. All Golden JSON data (including rename-map.json) remain unchanged. |
