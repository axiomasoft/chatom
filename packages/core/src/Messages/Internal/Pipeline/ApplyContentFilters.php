<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\ContentFilterSettings;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ApplyContentFilters implements Stage
{
    public function __construct(private ContentFilterSettings $filters) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        /** @var array<int, string> $blocklist */
        $blocklist = $this->filters->blocklist;

        if ($blocklist === []) {
            return;
        }

        $haystack = mb_strtolower($data->body);

        foreach ($blocklist as $term) {
            if ($term !== '' && str_contains($haystack, mb_strtolower($term))) {
                throw new MessageRejectedException(reason: RejectionCode::BlockedContent);
            }
        }

    }
}
