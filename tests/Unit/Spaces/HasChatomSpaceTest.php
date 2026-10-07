<?php

declare(strict_types=1);

use Chatom\Configuration\Data\IdStrategySettings;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;

class P128SpaceParent extends Model
{
    protected $table = 'parent_messages';

    protected $connection = 'parent_connection';

    protected function chatomIdStrategyKey(): string
    {
        return 'ulid';
    }

    public function declaredStrategy(): string
    {
        return $this->chatomIdStrategyKey();
    }
}

final class P128UndeclaredSpaceModel extends P128SpaceParent
{
    use HasChatomSpace;
}

final class P128EmptySpaceModel extends P128SpaceParent
{
    use HasChatomSpace;

    protected string $chatomSpace = '';

    protected string $chatomEntity = 'messages';
}

final class P128DeclaredSpaceModel extends P128SpaceParent
{
    use HasChatomSpace;

    protected string $chatomSpace = 'demo';

    protected string $chatomEntity = 'messages';
}

enum P128Connection: string
{
    case Explicit = 'explicit_connection';
}

final class P128KeyModel extends Model
{
    use HasChatomKey;
}

it('preserves parent resolution for absent and empty declarations and resolves a declared space', function (): void {
    $previous = Container::getInstance();
    $container = new Container;
    Container::setInstance($container);
    $container->instance(SpaceRegistry::class, new SpaceRegistry([
        'demo' => new Space(id: 'demo', tableMap: ['messages' => 'demo_messages'], idStrategy: 'uuid7', connection: 'demo_connection'),
    ]));

    try {
        foreach ([new P128UndeclaredSpaceModel, new P128EmptySpaceModel] as $model) {
            expect($model->getTable())->toBe('parent_messages')
                ->and($model->getConnectionName())->toBe('parent_connection')
                ->and($model->declaredStrategy())->toBe('ulid');
        }
        $declared = new P128DeclaredSpaceModel;
        expect($declared->getTable())->toBe('demo_messages')
            ->and($declared->getConnectionName())->toBe('demo_connection')
            ->and($declared->declaredStrategy())->toBe('uuid7');
    } finally {
        Container::setInstance($previous);
    }
});

it('normalizes an explicitly selected enum connection through Eloquent', function (): void {
    $previous = Container::getInstance();
    $container = new Container;
    $container->instance(IdStrategySettings::class, new IdStrategySettings(IdStrategy::Bigint));
    Container::setInstance($container);

    try {
        $model = new P128KeyModel;
        $model->setConnection(P128Connection::Explicit);
        expect($model->getConnectionName())->toBe('explicit_connection');
    } finally {
        Container::setInstance($previous);
    }
});
