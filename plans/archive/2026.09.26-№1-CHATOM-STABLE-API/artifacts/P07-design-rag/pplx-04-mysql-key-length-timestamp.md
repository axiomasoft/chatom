# pplx-04 — MySQL: длина ключа индекса (utf8mb4) и диапазон TIMESTAMP

- Инструмент: perplexity-web `search`, 2026-09-27 (дизайн P07).
- Запрос: «MySQL 8.4 InnoDB maximum index key prefix length 3072 bytes with DYNAMIC row format and utf8mb4 4 bytes per character: composite unique index on several VARCHAR(255) columns fails "Specified key was too long"; and MySQL TIMESTAMP column range ends 2038-01-19 while DATETIME supports up to 9999 — still true in MySQL 8.4 and 9.x?»
- Источники ответа: dev.mysql.com/doc/refman/8.4/en/innodb-limits.html, dev.mysql.com/doc/refman/9.0/en/innodb-limits.html.

## Ответ (дословно, сокращены только пустые строки)

Yes—both statements are still true in MySQL 8.4 and the 9.x manuals checked.

For InnoDB using DYNAMIC or COMPRESSED row format, the maximum index key length is 3,072 bytes with the default 16 KB page size. The limit applies to the combined key, not separately to each indexed column; smaller InnoDB page sizes lower it. With utf8mb4, each VARCHAR(255) can require up to 1,020 bytes for indexed character data. So three such columns can exceed the limit (up to 3,060 bytes before other key-size overhead); four plainly exceed it. […] The MySQL 9.x manual reports the same 3,072-byte limit for DYNAMIC/COMPRESSED InnoDB tables.

Those ranges remain the same in MySQL 8.4 and the 9.1 documentation checked. Both types support fractional seconds up to microsecond precision […]. TIMESTAMP is converted between the session time zone and UTC, while DATETIME is not. So for dates beyond 2038—or values that should not undergo session-time-zone conversion—DATETIME remains the appropriate choice.

## Проверка первичным источником

- `http-04` (MySQL 8.4 innodb-limits): «The index key prefix length limit is 3072 bytes for InnoDB tables that use DYNAMIC or COMPRESSED row format.» + «The limits that apply to index key prefixes also apply to full-column index keys.» — подтверждено.
- `http-03` (MySQL 8.4 datetime): «TIMESTAMP has a range of '1970-01-01 00:00:01' UTC to '2038-01-19 03:14:07' UTC»; DATETIME `'1000-01-01 00:00:00'`–`'9999-12-31 23:59:59'`; конверсия TIMESTAMP через time zone сессии — подтверждено.
- Следствие для репозитория (RAG:— дамп `artifacts/P07-design/facts/schema-current.json`): `receipts` unique из 6 колонок `varchar(255)` = до 6120 байт → на MySQL `CREATE UNIQUE` падает (F-P07-05).
