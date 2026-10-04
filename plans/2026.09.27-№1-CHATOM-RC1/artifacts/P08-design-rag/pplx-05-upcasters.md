# pplx-05-upcasters

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** event sourcing upcasters pattern versioned payload lazy upgrade on read vs eager migration, EventSauce spatie laravel-event-sourcing upcaster chain v1 to v2 best practices
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

"Подход","Когда подходит","Основные издержки"
"Upcast при чтении","Схема меняется, но исходная история должна оставаться нетронутой; преобразование детерминированное и недорогое","Цена преобразования при replay; старые upcaster'ы приходится сохранять и тестировать"
"Eager migration","Есть измеримая проблема производительности или хранения; нужно массово нормализовать данные для инструмента, который не умеет upcast","Риск порчи/потери аудиторской истории, сложный rollback, блокировки и координация записи"
"Мягкая совместимость","Изменение аддитивное: новое необязательное поле можно безопасно заполнить default-значением","Подходит не для переименования, изменения смысла или разбиения поля"
