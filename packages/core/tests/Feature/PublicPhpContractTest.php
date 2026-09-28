<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Internal\Http\Resolvers\IdChatable;
use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Exceptions\CapabilityAbsentException;
use Chatom\Capabilities\Internal\Services\PanelCapabilities;
use Chatom\Chatom;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Facades\Chatom as ChatomFacade;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Enums\MessageType;

it('keeps facade @method lines identical to the manager public proxies', function (): void {
    $manager = new ReflectionClass(Chatom::class);
    $managerNames = collect($manager->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(static fn (ReflectionMethod $method): bool => $method->isConstructor() || $method->isStatic())
        ->map(static fn (ReflectionMethod $method): string => $method->getName())
        ->sort()
        ->values()
        ->all();

    $doc = (new ReflectionClass(ChatomFacade::class))->getDocComment();
    expect($doc)->toBeString();

    preg_match_all('/@method static \S+ (\w+)\(/', $doc, $matches);
    $docNames = collect($matches[1])->sort()->values()->all();

    expect($docNames)->toBe($managerNames)
        ->and($docNames)->toContain('pins');
});

it('stores public mention and channel ids as strings', function (): void {
    $sender = new IdChatable('7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49');
    $data = new SendMessageData(
        channelId: '9007199254740993',
        sender: $sender,
        body: 'hi',
        mentions: [42, '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49'],
    );

    expect($data->channelId)->toBe('9007199254740993')
        ->and($data->mentions)->toBe(['42', '7ec64ad7-bbc9-5754-89ea-e73b9bb1ab49']);
});

it('rejects an unknown MessageType at the PHP boundary', function (): void {
    expect(MessageType::tryFrom('vendor.extension.kind'))->toBeNull()
        ->and(fn () => MessageType::from('not-a-type'))->toThrow(ValueError::class);
});

it('returns an explicit absence outcome instead of a missing class', function (): void {
    $registry = new CapabilityRegistry([
        'bare' => new PanelCapabilities(
            panelId: 'bare',
            states: [Capability::Attachments->value => CapabilityState::Absent],
        ),
    ]);

    expect(function () use ($registry): void {
        $registry->requireEnabled('bare', Capability::Attachments);
    })->toThrow(CapabilityAbsentException::class);

    try {
        $registry->requireEnabled('bare', Capability::Attachments);
    } catch (CapabilityAbsentException $exception) {
        expect($exception->errorCode())->toBe(ErrorCode::CapabilityAbsent)
            ->and($exception->capability)->toBe(Capability::Attachments)
            ->and($exception->state)->toBe(CapabilityState::Absent);
    }
});

it('exposes Chatable implementer ids without closing them to string-only', function (): void {
    $intId = new class implements Chatable
    {
        public function getChatomId(): int|string
        {
            return 15;
        }

        public function getChatomName(): string
        {
            return 'int';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };

    expect($intId->getChatomId())->toBe(15);
});
