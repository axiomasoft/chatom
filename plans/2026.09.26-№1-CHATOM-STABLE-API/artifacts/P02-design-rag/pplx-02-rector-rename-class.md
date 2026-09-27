# pplx-02 — perplexity search, 2026-09-26

**Query:** Rector 2 RenameClassRector: does it rename the namespace and class name in the declaring file itself, does it move files, does it update string class names in config arrays; RenameNamespaceRector behavior

**Answer (verbatim):**

В Rector 2 RenameClassRector — это переименование ссылок на класс, а не самого объявления класса. Он не переименовывает объявление в declaring file, не переносит и не переименовывает файлы и не переписывает произвольные строковые имена классов в конфигурационных массивах.

Для маппинга вроде `'App\\OldClass' => 'App\\NewClass'` Rector обновляет распознаваемые ссылки в PHP-коде — например, use, new, type hints и instanceof. … Но не следует рассчитывать, что он изменит: объявление (`namespace App; class OldClass {}`) и строку (`['handler' => 'App\\OldClass']`). … в обсуждении проекта сопровождающий указывает, что правило должно менять ссылки, а не имя класса или namespace.

RenameClassRector не перемещает файлы и не переименовывает файл объявления под PSR-4. … RenameNamespaceRector удалён начиная с Rector 0.17, поэтому в Rector 2 его нет. … Для строковых значений в PHP-коде есть отдельное правило RenameStringRector …

**Sources:** github.com/rectorphp/rector/discussions/8290

**Primary confirmation:** `http-02-rector-ClassRenamer.php.txt` — `rector-src@main` `rules/Renaming/NodeManipulator/ClassRenamer.php`: `refactorClassLike()` only rewrites `implements` of a `Class_`; the declaration name/namespace is untouched. Latest `rector/rector` on Packagist 2026-09-26: `2.6.7`.
