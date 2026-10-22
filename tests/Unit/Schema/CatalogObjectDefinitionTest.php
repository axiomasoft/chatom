<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Services\CatalogObjectDefinition;
use Chatom\Schema\Internal\Services\SqlTokens;

it('normalizes trigger function formatting while preserving quoted identifiers and literal values', function (): void {
    $create = <<<'SQL'
        CREATE FUNCTION guard_message() RETURNS trigger AS $$
        BEGIN
            IF NEW."status" = 'can''t  write' THEN
                RETURN NEW;
            END IF;
            RETURN OLD;
        END;
        $$ LANGUAGE plpgsql;
        SQL;
    $replace = <<<'SQL'
        create or replace function "guard_message" ( ) returns trigger as $body$
        begin if new."status"='can''t  write' then return new; end if; return old; end;
        $body$ language plpgsql
        SQL;
    $expected = [
        'name' => 'guard_message',
        'body' => [
            'w:begin', 'w:if', 'w:new', '.', 'q:status', '=', "s:can't  write", 'w:then',
            'w:return', 'w:new', ';', 'w:end', 'w:if', ';', 'w:return', 'w:old', ';', 'w:end', ';',
        ],
    ];
    $changedLiteral = CatalogObjectDefinition::function(str_replace("can''t  write", "can''t write", $replace));
    $changedReturn = CatalogObjectDefinition::function(str_replace('return old', 'return new', $replace));

    expect(CatalogObjectDefinition::function($create))->toBe($expected)
        ->and(CatalogObjectDefinition::function($replace))->toBe($expected)
        ->and($changedLiteral)->not->toBeNull()->not->toBe($expected)
        ->and($changedReturn)->not->toBeNull()->not->toBe($expected);
});

it('refuses unsupported trigger function declarations', function (string $sql): void {
    expect(CatalogObjectDefinition::function($sql))->toBeNull();
})->with([
    'arguments' => ['CREATE FUNCTION guard_message(integer) RETURNS trigger AS $$ BEGIN RETURN NEW; END; $$ LANGUAGE plpgsql'],
    'schema qualified declaration' => ['CREATE FUNCTION foreign_schema.guard_message() RETURNS trigger AS $$ BEGIN RETURN NEW; END; $$ LANGUAGE plpgsql'],
    'ordinary return type' => ['CREATE FUNCTION guard_message() RETURNS integer AS $$ BEGIN RETURN 1; END; $$ LANGUAGE plpgsql'],
    'different language' => ['CREATE FUNCTION guard_message() RETURNS trigger AS $$ BEGIN RETURN NEW; END; $$ LANGUAGE sql'],
    'mismatched body delimiter' => ['CREATE FUNCTION guard_message() RETURNS trigger AS $body$ BEGIN RETURN NEW; END; $$ LANGUAGE plpgsql'],
    'security modifier' => ['CREATE FUNCTION guard_message() RETURNS trigger AS $$ BEGIN RETURN NEW; END; $$ LANGUAGE plpgsql SECURITY DEFINER'],
    'additional statement' => ['CREATE FUNCTION guard_message() RETURNS trigger AS $$ BEGIN RETURN NEW; END; $$ LANGUAGE plpgsql; DROP TABLE messages'],
]);

it('refuses function bodies whose tokens cannot be proved safely', function (string $body): void {
    $sql = 'CREATE FUNCTION guard_message() RETURNS trigger AS $body$ '.$body.' $body$ LANGUAGE plpgsql';

    expect(CatalogObjectDefinition::function($sql))->toBeNull();
})->with([
    'unclosed string' => ["BEGIN RAISE EXCEPTION 'unfinished; END;"],
    'unclosed identifier' => ['BEGIN RETURN NEW."unfinished; END;'],
    'backslash escaped value' => ["BEGIN RAISE EXCEPTION 'can\\'t'; END;"],
    'line comment' => ["BEGIN -- hidden SQL\n RETURN NEW; END;"],
    'block comment' => ['BEGIN /* hidden SQL */ RETURN NEW; END;'],
    'unsupported token' => ['BEGIN RETURN NEW ? OLD; END;'],
]);

it('normalizes row trigger qualification and event and column ordering', function (string $sql): void {
    expect(CatalogObjectDefinition::trigger($sql, 'public'))->toBe([
        'name' => 'guard_message',
        'timing' => 'before',
        'events' => ['insert', 'update'],
        'columns' => ['channel_id', 'status'],
        'table' => 'chatom_messages',
        'function' => 'check_message',
    ]);
})->with([
    'unqualified' => ['CREATE TRIGGER guard_message BEFORE INSERT OR UPDATE OF status, channel_id ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message()'],
    'qualified and quoted' => ['CREATE TRIGGER "guard_message" BEFORE UPDATE OF "channel_id", "status" OR INSERT ON "public"."chatom_messages" FOR EACH ROW EXECUTE FUNCTION "public"."check_message"();'],
    'mixed qualification and whitespace' => ["create trigger guard_message before insert or update of \"status\", channel_id\n on public . chatom_messages for each row execute function \"check_message\" ( );"],
]);

it('retains material differences between supported row triggers', function (string $sql, array $changes): void {
    $expected = [
        'name' => 'guard_message', 'timing' => 'before', 'events' => ['insert', 'update'],
        'columns' => ['channel_id', 'status'], 'table' => 'chatom_messages', 'function' => 'check_message',
    ];

    expect(CatalogObjectDefinition::trigger($sql, 'public'))->toBe([...$expected, ...$changes]);
})->with([
    'timing' => ['CREATE TRIGGER guard_message AFTER INSERT OR UPDATE OF status, channel_id ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message()', ['timing' => 'after']],
    'event' => ['CREATE TRIGGER guard_message BEFORE DELETE OR UPDATE OF status, channel_id ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message()', ['events' => ['delete', 'update']]],
    'columns' => ['CREATE TRIGGER guard_message BEFORE INSERT OR UPDATE OF status ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message()', ['columns' => ['status']]],
    'table' => ['CREATE TRIGGER guard_message BEFORE INSERT OR UPDATE OF status, channel_id ON archived_messages FOR EACH ROW EXECUTE FUNCTION check_message()', ['table' => 'archived_messages']],
    'function' => ['CREATE TRIGGER guard_message BEFORE INSERT OR UPDATE OF status, channel_id ON chatom_messages FOR EACH ROW EXECUTE FUNCTION other_check()', ['function' => 'other_check']],
    'single event without a column restriction' => ['CREATE TRIGGER guard_message BEFORE UPDATE ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message()', ['events' => ['update'], 'columns' => []]],
]);

it('refuses foreign schemas and unsupported row trigger forms', function (string $sql): void {
    expect(CatalogObjectDefinition::trigger($sql, 'public'))->toBeNull();
})->with([
    'foreign table schema' => ['CREATE TRIGGER guard_message BEFORE INSERT ON foreign_schema.chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message()'],
    'foreign function schema' => ['CREATE TRIGGER guard_message BEFORE INSERT ON chatom_messages FOR EACH ROW EXECUTE FUNCTION "foreign_schema"."check_message"()'],
    'statement trigger' => ['CREATE TRIGGER guard_message BEFORE INSERT ON chatom_messages FOR EACH STATEMENT EXECUTE FUNCTION check_message()'],
    'conditional trigger' => ['CREATE TRIGGER guard_message BEFORE INSERT ON chatom_messages FOR EACH ROW WHEN (NEW.status = 1) EXECUTE FUNCTION check_message()'],
    'function argument' => ["CREATE TRIGGER guard_message BEFORE INSERT ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message('argument')"],
    'missing event' => ['CREATE TRIGGER guard_message BEFORE ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message()'],
    'trailing SQL' => ['CREATE TRIGGER guard_message BEFORE INSERT ON chatom_messages FOR EACH ROW EXECUTE FUNCTION check_message(); DROP TABLE chatom_messages'],
]);

it('matches MySQL inline trigger DDL to the catalog body and retains material differences', function (): void {
    $ddl = <<<'SQL'
        CREATE TRIGGER `guard_message` BEFORE INSERT ON `chatom_messages` FOR EACH ROW
        BEGIN
            INSERT INTO message_audit (status) VALUES (1);
        END;
        SQL;
    $expected = [
        'name' => 'guard_message', 'timing' => 'before', 'events' => ['insert'], 'columns' => [],
        'table' => 'chatom_messages', 'body' => 'BEGIN INSERT INTO message_audit (status) VALUES (1); END',
    ];

    expect(CatalogObjectDefinition::trigger($ddl, 'chatom_test'))->toBe($expected)
        ->and(CatalogObjectDefinition::mysqlTrigger('guard_message', 'BEFORE', 'INSERT', 'chatom_messages', "\nBEGIN\n INSERT INTO message_audit (status) VALUES (1);\nEND\n"))->toBe($expected)
        ->and(CatalogObjectDefinition::trigger(str_replace('(1)', '(2)', $ddl), 'chatom_test'))->toBe([...$expected, 'body' => 'BEGIN INSERT INTO message_audit (status) VALUES (2); END'])
        ->and(CatalogObjectDefinition::trigger(str_replace('BEFORE INSERT', 'AFTER UPDATE', $ddl), 'chatom_test'))->toBe([...$expected, 'timing' => 'after', 'events' => ['update']])
        ->and(CatalogObjectDefinition::trigger(str_replace('`chatom_messages`', '`archived_messages`', $ddl), 'chatom_test'))->toBe([...$expected, 'table' => 'archived_messages']);
});

it('preserves doubled identifier quotes and distinguishes identifiers from values', function (): void {
    expect(SqlTokens::read('NEW."display""name"'))->toBe(['w:new', '.', 'q:display"name'])
        ->and(SqlTokens::read('NEW.`display``name`'))->toBe(['w:new', '.', 'q:display`name']);
});

it('accepts only supported identifier tokens as catalog names', function (string $sql, ?string $expected): void {
    $tokens = SqlTokens::read($sql);

    expect($tokens)->toHaveCount(1)
        ->and(SqlTokens::identifier($tokens[0]))->toBe($expected);
})->with([
    'unquoted identifier' => ['messages', 'messages'],
    'quoted identifier' => ['"messages"', 'messages'],
    'mixed case quoted identifier' => ['"Messages"', null],
    'quoted punctuation' => ['"message-log"', null],
    'string literal' => ["'messages'", null],
    'number' => ['123', null],
]);
