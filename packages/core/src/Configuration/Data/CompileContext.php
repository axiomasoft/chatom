<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;

/**
 * The application facts compilation may depend on besides the chatom config tree. Sections read these
 * instead of the framework config; all of them are part of the definitions cache fingerprint.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class CompileContext
{
    /**
     * @param  list<string>  $connections  names of the declared database connections
     * @param  list<StageDefinition>  $stages
     * @param  array<string, class-string<Stage>>  $unsafePipelineReplacements
     * @param  array<string, string>  $connectionIdentities  name => ConnectionIdentity::of()
     * @param  array<string, string>  $connectionPrefixes  name => connection `prefix` ('' when unset)
     */
    public function __construct(
        public string $environment,
        public string $defaultConnection,
        public array $connections,
        public ?string $userModelFallback,
        public bool $allowUnsafe,
        public array $stages = [],
        public array $unsafePipelineReplacements = [],
        public array $connectionIdentities = [],
        public array $connectionPrefixes = [],
        public string $appName = 'Laravel',
    ) {}

    public function isProduction(): bool
    {
        return $this->environment === 'production';
    }

    /** @return array{environment: string, defaultConnection: string, connections: list<string>, userModelFallback: string|null, allowUnsafe: bool, stages: list<StageDefinition>, unsafePipelineReplacements: array<string, class-string<Stage>>, connectionIdentities: array<string, string>, connectionPrefixes: array<string, string>, appName: string} */
    public function toArray(): array
    {
        return [
            'environment' => $this->environment, 'defaultConnection' => $this->defaultConnection,
            'connections' => $this->connections, 'userModelFallback' => $this->userModelFallback,
            'allowUnsafe' => $this->allowUnsafe, 'stages' => $this->stages,
            'unsafePipelineReplacements' => $this->unsafePipelineReplacements,
            'connectionIdentities' => $this->connectionIdentities, 'connectionPrefixes' => $this->connectionPrefixes,
            'appName' => $this->appName,
        ];
    }
}
