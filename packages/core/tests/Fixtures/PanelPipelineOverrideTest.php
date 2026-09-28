<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Data\SendMessageData;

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

abstract class MarkerPipe implements MessagePipe
{
    abstract protected function label(): string;

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        PipelineMarkerRecorder::record($this->label());

        return $next($data);
    }
}

final class OverrideMarkerA extends MarkerPipe
{
    protected function label(): string
    {
        return 'override-a';
    }
}

final class TypeMarkerPipe extends MarkerPipe
{
    protected function label(): string
    {
        return 'type-marker';
    }
}

final class PanelMarkerPipe extends MarkerPipe
{
    protected function label(): string
    {
        return 'panel-marker';
    }
}
