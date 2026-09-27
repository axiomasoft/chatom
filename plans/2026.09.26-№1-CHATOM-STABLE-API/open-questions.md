<!-- plan-projection
projection: decision-open-questions
projection_version: v1
source_scope: decisions/
through: 2026-09-27/D36
inputs_sha256: 4993c0bed3f6c47568024c21e3204cf650d5505250b2096d333892bd3a983485
generated_by: task plan-views decisions
-->

# Открытые развилки

> Не править руками: это генерируемый вид.

| ID | Date | Status | Items | Решение |
|:--|:--|:--|:--|:--|
| D32 | 2026-09-26 | proposed | P02.2, P08.4 | **Предложение (default, если P08.4 не решит иначе):** узаконить ребро `forum → attachments` на тех же условиях, что `voice-message → attachments` (только `#[Spi]` attachments), и дописать его в правило рёбер `root/architecture.md`. **Промежуточно (P02, D-P02-09 досье `research/P02-design.md`):** существующая скрытая зависимость объявляется явно — `axiomasoft/chatom-forum` требует `axiomasoft/chatom-attachments: self.version`; forum-панель не меняется. |
