<?php

declare(strict_types=1);

namespace Chatom\Tests\Events;

use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Tests\Support\ForumEventTestCase;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class ForumEventReplayTest extends ForumEventTestCase
{
    #[DataProvider('families')]
    public function test_domain_write_and_fact_roll_back_and_retry_emits_one_new_identity(string $name): void
    {
        $this->prepare($name);
        $before = $this->facts($name);
        $topics = ForumTopic::query()->count();
        $message = ForumMessage::query()->findOrFail($this->topic->first_message_id)->attributesToArray();

        try {
            app(SpaceTransactions::class)->run(SpaceId::from('forum'), function () use ($name, $before): void {
                $this->perform($name);
                expect($this->facts($name))->toHaveCount(count($before) + 1);

                throw new RuntimeException('rollback after Record');
            });
            $this->fail('The fault must roll back the operation.');
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toBe('rollback after Record');
        }
        expect($this->facts($name))->toBe($before)
            ->and(ForumTopic::query()->count())->toBe($topics)
            ->and(ForumMessage::query()->findOrFail($this->topic->first_message_id)->attributesToArray())->toBe($message);
        $this->perform($name);
        expect($this->facts($name))->toHaveCount(count($before) + 1);
        $stored = $this->facts($name);

        if (in_array($name, ['post.hidden', 'post.restored', 'flag.resolved'], true)) {
            expect(fn () => $this->perform($name))->toThrow(ValidationException::class);
        } else {
            $this->perform($name);
        }
        expect($this->facts($name))->toBe($stored);
    }

    public function test_receipt_replay_skips_record_and_does_not_reconstruct_a_withheld_creation(): void
    {
        $this->prepare('topic.created');
        $this->perform('topic.created');
        $before = $this->facts('topic.created');
        $created = ForumTopic::query()->where('slug', 'events-replay')->firstOrFail();
        ForumMessage::query()->whereKey($created->first_message_id)->update(['status' => 'hidden']);
        $this->perform('topic.created');
        expect($this->facts('topic.created'))->toBe($before);
    }
}
