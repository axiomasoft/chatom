# pplx-15 — perplexity search, 2026-09-26 (для D04 accepted)

## Query A

As of September 2026: latest PostgreSQL major versions supported (PostgreSQL 18 release date, 17), MySQL current LTS version (8.4 LTS, 9.x LTS?) and MariaDB LTS; which database versions does Laravel 13 officially support; GitHub Actions service images postgres:18 mysql:9

**Answer (verbatim):**

```
"Database","Current supported/LTS picture"
"PostgreSQL","PostgreSQL 18 was released September 25, 2025; PostgreSQL 17 was released November 14, 2024. Both remain supported. The project supports each major release for five years. postgresql+1"
"MySQL","8.4 is the LTS line for 8.x, and 9.7 is the LTS line for 9.x. The official MySQL image lists 8.4 and 9 tags; as of the retrieved image listing, these resolve to 8.4.11 and 9.7.2, respectively. dev.mysql+1"
"MariaDB Community","Maintained LTS series are 12.3, 11.8, 11.4, and 10.11. The August 2026 maintenance releases were 12.3.3, 11.8.9, 11.4.13, and 10.11.19. MariaDB 10.6 reached Community EOL on July 6, 2026. mariadb"
```

## Query B

Laravel 13 minimum database versions supported (PostgreSQL, MySQL, MariaDB, SQLite) per official docs; does Laravel 13 support PostgreSQL 18 and MySQL 9.7 LTS

**Answer (verbatim):**

```
"Database version","Laravel 13 status, per the docs"
"PostgreSQL 18","Meets the documented PostgreSQL 10.0+ minimum. The docs do not explicitly name or certify PostgreSQL 18."
"MySQL 9.7 LTS","Meets the documented MySQL 5.7+ minimum. The docs do not explicitly name or certify MySQL 9.7."
```

[VERIFY в P01.4] точные теги Docker-образов (`postgres:18`, `mysql:9.7`) на дату исполнения.
