<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests;

use Acme\ChatomBadge\BadgePlugin;
use Acme\ChatomBadge\Stages\RejectEmptyBadge;
use Acme\ChatomBadge\Stages\ValidatedBadges;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Testkit\Contracts\StageContractTestCase;
use PHPUnit\Framework\MockObject\MockObject;

final class BadgeStageTest extends StageContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    protected function stage(): StageDefinition
    {
        return BadgePlugin::validationStage();
    }

    protected function context(): OperationContext
    {
        return $this->badgeContext('Gold', 1);
    }

    protected function expectedFact(): object
    {
        return new ValidatedBadges(['badge-1' => 'Gold']);
    }

    public function test_empty_title_is_rejected_before_projection(): void
    {
        $context = $this->badgeContext('   ', 2);
        $context->expects(self::never())->method('put');
        $this->expectException(MessageRejectedException::class);
        $this->expectExceptionMessage('acme.badge.empty');
        (new RejectEmptyBadge)->handle($context);
    }

    private function badgeContext(string $title, int $version): OperationContext&MockObject
    {
        $command = $this->createMock(MessagePipeData::class);
        $command->method('content')->willReturn(MessageDocument::fromArray(['type' => 'doc', 'content' => [[
            'type' => 'paragraph', 'content' => [[
                'type' => 'extension', 'attrs' => ['ext' => 'acme.badge', 'instanceId' => 'badge-1',
                    'version' => $version, 'data' => [$version === 1 ? 'label' : 'title' => $title], 'fallbackText' => '[Badge]'],
            ]],
        ]]]));
        $facts = [];
        $context = $this->createMock(OperationContext::class);
        $context->method('command')->willReturn($command);
        $context->method('put')->willReturnCallback(static function (object $fact) use (&$facts): void {
            $facts[$fact::class] = $fact;
        });
        $context->method('has')->willReturnCallback(static function (string $class) use (&$facts): bool {
            return isset($facts[$class]);
        });
        $context->method('get')->willReturnCallback(static function (string $class) use (&$facts): object {
            return $facts[$class];
        });

        return $context;
    }
}
