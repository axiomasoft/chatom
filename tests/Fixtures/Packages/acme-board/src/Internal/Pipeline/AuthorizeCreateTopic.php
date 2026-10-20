<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Pipeline;

use Acme\Board\Data\CreateTopic;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Auth\Access\AuthorizationException;

/** Any actor may open a topic; the same decision is taken again, on the locked rows, in Reauthorize. */
final readonly class AuthorizeCreateTopic implements Stage
{
    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof CreateTopic);

        if ($command->title === '' || $command->reference === '') {
            throw new AuthorizationException('A topic needs a title and a subject reference.');
        }
    }
}
