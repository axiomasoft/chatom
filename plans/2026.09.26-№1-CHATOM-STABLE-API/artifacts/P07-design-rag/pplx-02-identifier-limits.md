# pplx-02 — лимиты идентификаторов PostgreSQL / MySQL / SQLite

- Инструмент: perplexity-web `search`, 2026-09-27 (дизайн P07).
- Запрос: «PostgreSQL maximum identifier length 63 bytes truncation NOTICE for index and constraint names; are index names unique per schema in PostgreSQL; MySQL 8.4 identifier length limit 64 characters for table, index and constraint names; SQLite identifier limit»
- Источники ответа: postgresql.org/docs/current/sql-syntax-lexical.html, sql-createindex.html, sql-createtable.html; dev.mysql.com/doc/refman/8.4/en/identifier-length.html.

## Ответ (дословно, сокращены только пустые строки)

Yes: PostgreSQL’s default limit is 63 bytes, and an index name must be unique within its schema—not merely among indexes. MySQL 8.4 allows 64 characters for table, index, and constraint names. SQLite’s official limits do not specify a separate identifier-name length cap.

PostgreSQL uses at most NAMEDATALEN - 1 bytes for an identifier; the default NAMEDATALEN is 64, so the limit is 63 bytes. Longer names are truncated, and the parser normally emits a NOTICE showing the truncated identifier. Because the limit is in bytes, a multibyte UTF-8 name can reach it in fewer than 63 characters.

Index names are unique across all relation names in the same schema—including tables, sequences, views, and other indexes. So two indexes in one schema cannot share a name, even if they belong to different tables.

For constraints, the naming rule depends on the constraint type: PostgreSQL permits some constraint names to repeat on different tables, but PRIMARY KEY, UNIQUE, and EXCLUDE constraints have backing indexes, and those index names must be unique across relations in the schema.

The manual specifies limits in characters: table, index, and constraint names may each be up to 64 characters. […] One practical wrinkle: when MySQL generates a constraint name from a table name, the generated suffix can make the constraint name exceed the limit, causing an error.

SQLite’s documented implementation limits […] give no separate maximum length for identifiers. […] For portable migration-generated names, keep names at or below 63 bytes to satisfy PostgreSQL’s default, and avoid relying on truncation: distinct long names can collapse to the same truncated name.

## Проверка первичным источником

`http-05` (PostgreSQL 18 docs §4.1.1): «The system uses no more than NAMEDATALEN-1 bytes of an identifier; longer names can be written in commands, but they will be truncated. By default, NAMEDATALEN is 64 so the maximum identifier length is 63 bytes.» Подтверждено. MySQL 64 — `http-06` (namespace CHECK per schema) + manual identifier-length (ссылка в ответе).
