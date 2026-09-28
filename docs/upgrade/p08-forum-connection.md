# Forum named connection

Set `forum.connection` to a declared Laravel connection before the forum space
registry is compiled. The forum's channels, messages, and all companion sidecar
tables then migrate and operate on that connection together. Leaving it null
uses `database.default`.

Changing the connection for an existing forum does not copy its data. Move the
populated forum core and sidecar tables to the new database before switching the
setting, then run migrations there and verify counts, foreign keys, and topic
rank keys. Do not point a populated forum at an empty database as an upgrade
shortcut. PostgreSQL named-connection, lock-contention, and populated rank-key
upgrade checks run in `ForumNamedPostgresTest`.

The forward poll integrity migration also removes the historical PostgreSQL FK
from the shared `chatom_poll_extensions.message_id` column to default
`chatom_messages`. That FK rejected poll instances attached to forum messages
on their dedicated space. The poll write path checks the owning space's
message, and ballot rows retain their FK to the poll instance. A rollback
cannot safely restore the default-only FK after forum poll rows exist; restore
from backup or remove those rows before an explicit FK re-add.
