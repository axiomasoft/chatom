<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Stages;

use Acme\ChatomBadge\Nodes\BadgeCodec;
use Acme\ChatomBadge\Nodes\V1ToV2;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use LogicException;

final class RejectEmptyBadge implements Stage
{
    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof MessagePipeData) {
            throw new LogicException('badge.reject-empty requires message.send data.');
        }
        $titles = [];
        foreach ($command->content()?->extensionNodes() ?? [] as $attrs) {
            if ($attrs['ext'] !== 'acme.badge' || ! in_array($attrs['version'], [1, 2], true)) {
                continue; // Future versions remain opaque to this plugin too.
            }
            $data = $attrs['version'] === 1 ? (new V1ToV2)->upgrade($attrs['data']) : $attrs['data'];
            $title = (new BadgeCodec)->decode($data)->title;

            if (trim($title) === '') {
                throw new MessageRejectedException(reason: BadgeRejection::Empty);
            }
            $titles[$attrs['instanceId']] = $title;
        }
        $context->put(new ValidatedBadges($titles));
    }
}
