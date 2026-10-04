# pplx-12-php85

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** PHP 8.4 and PHP 8.5 features useful for readonly value objects and plugin APIs: property hooks, asymmetric visibility, clone with, #[\NoDiscard], pipe operator; PHP 8.5 release date and status 2026
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

На 1 октября 2026 года PHP 8.5 — стабильный релиз, выпущен 20 ноября 2025 года. Для immutable value objects наиболее полезны private(set) из PHP 8.4 и clone($object, [...]) из 8.5; property hooks и pipe operator решают другие задачи.
- PHP 8.4 asymmetric visibility: public private(set). readonly — отдельная гарантия.
- PHP 8.5 clone with: clone($this, ['field' => $value]) для withX() у readonly-объектов.
- Property hooks (8.4) несовместимы с readonly-свойствами.
- #[\NoDiscard] (8.5) — результат нельзя случайно проигнорировать; (void) для намеренного отбрасывания.
- Pipe operator |> (8.5) — композиция вызовов, не механизм регистрации.
Поддержка: PHP 8.5 active до 31.12.2027, security до 31.12.2029; PHP 8.4 active до 31.12.2026, security до 31.12.2028.

Sources: 1. https://www.php.net/releases/8.5/en.php
