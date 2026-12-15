<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests\Unit;

use Chatom\Poll\Data\PollData;
use Chatom\Poll\Data\PollOption;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Poll\Tests\TestCase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use ReflectionMethod;
use UnitEnum;

uses(TestCase::class);

enum PollTestConnection: string
{
    case Testing = 'testing';
}

enum PollTestUnitConnection
{
    case testing;
}

test('poll models normalize Laravel enum connections', function (string $modelClass, UnitEnum $connection): void {
    $model = new $modelClass;
    $model->setConnection($connection);
    expect($model->getConnectionName())->toBe('testing');
})->with([
    [PollVote::class, PollTestConnection::Testing],
    [PollExtension::class, PollTestConnection::Testing],
    [PollVote::class, PollTestUnitConnection::testing],
    [PollExtension::class, PollTestUnitConnection::testing],
]);

test('vote normalization preserves scalar identifiers', function (mixed $value, array $expected): void {
    $config = new PollData('Q', [new PollOption('0', 'Zero'), new PollOption('1', 'One')], true);
    $normalize = new ReflectionMethod(PollHandler::class, 'normalizeChosen');
    expect($normalize->invoke(app(PollHandler::class), $value, $config))->toBe($expected);
})->with([[0, ['0']], [1, ['1']], [[0, '1', 0], ['0', '1']]]);

test('empty scalar votes retain validation refusal', function (mixed $value): void {
    $config = new PollData('Q', [new PollOption('0', 'Zero')]);
    $normalize = new ReflectionMethod(PollHandler::class, 'normalizeChosen');
    expect(fn () => $normalize->invoke(app(PollHandler::class), $value, $config))->toThrow(ValidationException::class);
})->with([true, false, null, '']);

test('nested vote values are rejected without coercing arrays into option names', function (): void {
    $config = new PollData('Q', [new PollOption('Array', 'Array')]);
    $normalize = new ReflectionMethod(PollHandler::class, 'normalizeChosen');
    expect(fn () => $normalize->invoke(app(PollHandler::class), [['a']], $config))->toThrow(ValidationException::class);
});

test('projection refuses ambiguous message ids shared by two spaces before reading ballots', function (): void {
    expect(fn () => app(PollHandler::class)->projectForViewer('viewer', [
        ['messageId' => '1', 'instanceId' => 'poll', 'space' => 'a', 'actorType' => 'user'],
        ['messageId' => '1', 'instanceId' => 'poll', 'space' => 'b', 'actorType' => 'user'],
    ]))->toThrow(InvalidArgumentException::class);
});
