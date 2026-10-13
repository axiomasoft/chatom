<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Security;

use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Errors\Exceptions\ChatomException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class MatrixEntries
{
    public static function run(MatrixFixture $fixture, string $entry, ?string $route = null): string
    {
        try {
            if ($entry === 'php') {
                $fixture->php();
            } elseif ($entry === 'http') {
                return self::http($fixture, $route);
            } elseif ($entry === 'realtime') {
                $authorization = app(Authorizer::class);
                $channel = ChannelId::from($fixture->channel->getKey());
                $member = $authorization->memberOf($channel, $fixture->ref, $fixture->space);
                // Pin both host callback surfaces: mute preserves subscription but denies sending.
                $expectedSend = in_array($fixture->role, ['guest', 'member', 'moderator', 'owner'], true);
                expect($authorization->can($fixture->ref, ChannelAction::SendMessage, $channel, $fixture->space))->toBe($expectedSend);

                return $member === null ? 'deny:not_a_member' : 'allow';
            } elseif ($entry === 'job' && $fixture->row['op'] === 'worker.agent') {
                app()->call([$fixture->agentJob, 'handle']);
            } elseif ($entry === 'job') {
                app()->call([$fixture->scopeJob, 'handle']);
            } else {
                throw new LogicException('Unknown matrix entry '.$entry);
            }

            return 'allow';
        } catch (ChatomException $exception) {
            return 'deny:'.$exception->errorCode();
        } catch (ValidationException) {
            return 'deny:validation_failed';
        } catch (AuthorizationException) {
            return 'deny:authorization_denied';
        } catch (HttpException $exception) {
            return 'deny:http_'.$exception->getStatusCode();
        }
    }

    private static function http(MatrixFixture $f, string $route): string
    {
        $parameters = ['channel' => $f->channel->getKey(), 'message' => $f->message->getKey(), 'member' => MatrixFixture::TARGET,
            'instance' => 'matrix-poll', 'slug' => $f->topic?->slug, 'id' => $route === 'forum.flags.resolve' ? $f->flag?->getKey() : $f->message->getKey(), 'space' => $f->space->value];

        if ($f->row['op'] === 'member.add') {
            // members.store has no {member} segment; a stray query `member` would collide with the body ActorRef.
            unset($parameters['member']);
        }

        $data = match ($f->row['op']) {
            'channel.create' => ['type' => 'messaging', 'name' => 'New channel'],
            'channel.update' => ['name' => 'Changed', 'revision' => $f->channel->revision],
            'channel.archive', 'channel.unarchive', 'channel.delete' => ['revision' => $f->channel->revision],
            'member.add' => ['user_id' => MatrixFixture::TARGET, 'role' => 'member'],
            'message.send' => ['body' => 'New body', 'client_message_id' => 'matrix-send'],
            'message.edit' => ['body' => 'Changed', 'revision' => $f->message->revision],
            'message.delete' => ['scope' => 'everyone', 'revision' => $f->message->revision],
            'reaction.add', 'reaction.remove' => ['emoji' => '👍'],
            'node.act' => ['action_id' => 'vote', 'value' => 'a', 'idempotency_key' => 'matrix-vote'],
            'read.mark' => ['up_to' => $f->message->getKey()],
            'forum.create-topic' => ['title' => 'New matrix topic', 'body' => 'New body'],
            'forum.accept-answer' => ['message_id' => $f->message->getKey()],
            'forum.cast-vote' => ['value' => 1],
            'forum.flag-post' => ['reason' => 'Report'],
            'forum.hide-post', 'forum.restore-post' => ['revision' => $f->message->revision],
            'forum.mark-read' => ['post_number' => 1],
            'forum.set-subscription' => ['target_type' => 'topic', 'target_id' => $f->channel->getKey(), 'level' => 'watching'],
            'forum.delete-subscription' => ['target_type' => 'topic', 'target_id' => $f->channel->getKey()],
            'attachments.upload' => ['file' => UploadedFile::fake()->image('matrix.png')],
            'channels.search' => ['q' => 'Existing'],
            default => [],
        };
        $registered = Route::getRoutes()->getByName('chatom.'.$route);
        $method = $registered->methods()[0];
        $response = test()->json($method, route('chatom.'.$route, array_filter($parameters, static fn ($v) => $v !== null)), $data, ['X-Chatom-Actor' => MatrixFixture::ACTOR, 'X-Idempotency-Key' => 'matrix-http']);

        if ($response->status() >= 200 && $response->status() < 300) {
            return 'allow';
        }
        // All package HTTP denials expose the stable Problem Details code.
        $code = $response->json('code');

        if (! is_string($code)) {
            $code = 'http_'.$response->status();
        }

        return 'deny:'.$code;
    }
}
