<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateLength implements Stage
{
    public function __construct(
        private MessageLimits $limits,
        private SpaceRegistry $spaces,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $space = $this->spaces->get($data->space ?? 'default');

        $max = Values::integer($space->settingValue('messages.max_length') ?? $this->limits->maxLength);

        if (! $this->limits->unbounded && mb_strlen($data->body) > $max) {
            throw new MessageRejectedException(reason: RejectionCode::MessageTooLong);
        }

    }
}
