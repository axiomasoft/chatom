<?php

declare(strict_types=1);

namespace Chatom\Configuration\Data;

use Chatom\Attributes\Spi;

/**
 * The application facts compilation may depend on besides the chatom config tree. Sections read these
 * instead of the framework config; all of them are part of the definitions cache fingerprint.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class CompileContext
{
    /**
     * @param  list<string>  $connections  names of the declared database connections
     * @param  list<string>  $providedFeatures  features installed companions provide (e.g. 'attachments')
     */
    public function __construct(
        public string $environment,
        public string $defaultConnection,
        public array $connections,
        public ?string $userModelFallback,
        public bool $allowUnsafe,
        public array $providedFeatures = [],
    ) {}

    public function isProduction(): bool
    {
        return $this->environment === 'production';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
