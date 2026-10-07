-- Disposable default-space PostgreSQL test database only; the caller rolls this back.
ALTER TABLE chatom_messages DROP CONSTRAINT chatom_messages_channel_position_unique;
