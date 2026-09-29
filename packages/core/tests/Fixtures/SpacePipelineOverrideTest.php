<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Space;

class PipelineMarkerRecorder
{
    /** @var array<int, string> */
    public static array $ran = [];

    public static function reset(): void
    {
        self::$ran = [];
    }

    public static function record(string $label): void
    {
        self::$ran[] = $label;
    }
}

abstract class MarkerStage implements Stage
{
    abstract protected function label(): string;

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);
        PipelineMarkerRecorder::record($this->label());

    }
}

final class OverrideMarkerA extends MarkerStage
{
    protected function label(): string
    {
        return 'override-a';
    }
}

final class TypeMarkerStage extends MarkerStage
{
    protected function label(): string
    {
        return 'type-marker';
    }
}

final class SpaceMarkerStage extends MarkerStage
{
    protected function label(): string
    {
        return 'space-marker';
    }
}

final class ContributedStageSpaceProvider extends ChatSpaceProvider
{
    public static Space $definition;

    public function space(Space $space): Space
    {
        return self::$definition;
    }
}
