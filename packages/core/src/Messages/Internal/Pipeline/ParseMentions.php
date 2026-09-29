<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final class ParseMentions implements Stage
{
    /**
     * Matches @handle / @user_id tokens: a letter/underscore start then word
     * characters, dots or hyphens (handles and slug-ish ids).
     */
    private const string MENTION_PATTERN = '/(?<![\\w@])@([a-zA-Z0-9_][\\w.\\-]*)/';

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $parsed = $data->content instanceof MessageDocument
            ? $data->content->mentionUserIds()
            : $this->fromBody(body: $data->body);

        /** @var array<int, string|int> $mentions */
        $mentions = array_values(array_unique([...$data->mentions, ...$parsed]));

        $context->replaceCommand($data->with(mentions: $mentions));
    }

    /**
     * @return array<int, string>
     */
    private function fromBody(string $body): array
    {
        preg_match_all(self::MENTION_PATTERN, $body, $matches);

        return $matches[1];
    }
}
