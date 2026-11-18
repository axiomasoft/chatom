<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Contract;

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Tests\Support\ForumEventTestCase;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Testkit\ContractSchema;
use Illuminate\Validation\ValidationException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function chatomConformanceProof;

final class WithholdFirstPost implements Stage
{
    public function handle(OperationContext $context): void
    {
        $topic = $context->get(ForumTopic::class);
        ForumMessage::query()->whereKey($topic->first_message_id)->update(['status' => 'pending']);
    }
}

final class WithholdFirstPostPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.withholding');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->stage(StageDefinition::make('withholding.project')
            ->for(ForumPlugin::CREATE_TOPIC)->in(Phase::Project)
            ->effects(Effects::Db)->handledBy(WithholdFirstPost::class));
    }
}

final class ForumIntegrationEventsContractTest extends ForumEventTestCase
{
    #[DataProvider('families')]
    public function test_changed_noop_and_receipt_replay_have_exact_versioned_schema_and_no_private_fields(string $name): void
    {
        $this->prepare($name);
        $before = count($this->facts($name));
        $this->perform($name);
        $facts = $this->facts($name);
        expect($facts)->toHaveCount($before + 1);
        $event = $facts[array_key_last($facts)];
        $family = app(EventFamilyRegistry::class)->requireWire('chatom.forum.'.$name);
        expect($event['type'])->toBe('chatom.forum.'.$name)
            ->and($event['dataschema'])->toBe('urn:chatom:event:chatom.forum.'.$name.':1')
            ->and($event['chatomspace'])->toBe('forum')
            ->and($event['specversion'])->toBe('1.0')
            ->and($event['id'])->toMatch('/^[0-9a-f-]{14}7[0-9a-f-]{21}$/')
            ->and($event['time'])->toMatch('/Z$/');
        ContractSchema::assertFile(dirname(__DIR__, 2).'/resources/contracts/events/'.$family->schema.'.json', $event['data']);
        $schema = dirname(__DIR__, 2).'/resources/contracts/events/'.$family->schema.'.json';
        expect(fn () => ContractSchema::assertFile($schema, [...$event['data'], 'viewer' => ['my_vote' => 1]]))
            ->toThrow(RuntimeException::class);
        $missing = $event['data'];
        unset($missing[array_key_first($missing)]);
        expect(fn () => ContractSchema::assertFile($schema, $missing))->toThrow(RuntimeException::class);
        foreach (['body', 'html', 'note', 'reason', 'viewer', 'voter', 'my_vote'] as $key) {
            expect($event['data'])->not->toHaveKey($key);
        }

        if ($family->shared()) {
            expect($event)->not->toHaveKey('chatomactor');
        }

        if (in_array($name, ['topic.created', 'post.hidden', 'post.restored'], true)) {
            expect($event['chatomrevision'])->toBeGreaterThanOrEqual(1);
        } else {
            expect($event)->not->toHaveKey('chatomrevision');
        }

        if (in_array($name, ['post.hidden', 'post.restored', 'flag.resolved'], true)) {
            expect(fn () => $this->perform($name))->toThrow(ValidationException::class);
        } else {
            $this->perform($name);
        }
        expect($this->facts($name))->toBe($facts);

        if (function_exists('chatomConformanceProof')) {
            $dataFields = array_keys($event['data']);
            sort($dataFields, SORT_STRING);
            chatomConformanceProof('packages/forum/tests/Contract/ForumIntegrationEventsContractTest.php::test_changed_noop_and_receipt_replay_have_exact_versioned_schema_and_no_private_fields', 'forum-event-schema/v1', [
                'type' => $event['type'], 'dataschema' => $event['dataschema'], 'specversion' => $event['specversion'], 'space' => $event['chatomspace'],
                'data_fields' => $dataFields, 'replay_fact_count' => count($this->facts($name)) - $before,
                'outcome' => count($this->facts($name)) === $before + 1 ? 'accepted' : 'rejected', 'diagnostic' => '',
            ], $this->dataName());
        }
    }

    public function test_reopening_a_resolved_flag_is_a_new_fact_but_refreshing_an_open_flag_is_not(): void
    {
        $this->prepare('flag.resolved');
        expect($this->facts('flag.created')[0]['data']['reopened'])->toBeFalse();
        $this->perform('flag.resolved');
        $this->perform('flag.created');
        expect($this->facts('flag.created'))->toHaveCount(2)
            ->and($this->facts('flag.created')[1]['data']['reopened'])->toBeTrue()
            ->and(ForumFlag::query()->first()->resolved_at)->toBeNull();
        $this->perform('flag.created');
        expect($this->facts('flag.created'))->toHaveCount(2);
    }

    public function test_hiding_a_previously_withheld_post_and_restoring_pending_create_no_shared_facts(): void
    {
        $this->prepare('post.hidden');
        ForumMessage::query()->whereKey($this->topic->first_message_id)->update(['status' => 'pending']);
        $this->perform('post.hidden');
        $this->perform('post.restored');
        expect($this->facts('post.hidden'))->toBe([])->and($this->facts('post.restored'))->toBe([])
            ->and($this->rows()->whereIn('event', ['message.hidden', 'message.restored'])->count())->toBe(0)
            ->and($this->message()->status->value)->toBe('pending');
    }

    public function test_restore_emits_the_actual_visible_status_and_resource_revision(): void
    {
        $this->prepare('post.hidden');
        ForumMessage::query()->whereKey($this->topic->first_message_id)->update(['status' => 'read']);
        $this->perform('post.hidden');
        $this->perform('post.restored');
        $event = $this->facts('post.restored')[0];
        expect($event['data']['status'])->toBe('read')
            ->and($event['data']['revision'])->toBe($this->message()->revision)
            ->and($event['chatomrevision'])->toBe($event['data']['revision']);
    }

    public function test_a_first_post_withheld_before_record_does_not_publish_topic_creation(): void
    {
        ChatomConfig::resetFixtures(app());
        Plugins::add(app(), WithholdFirstPostPlugin::class);
        $this->topic = $this->createTopic('withheld');
        expect($this->message()->status->value)->toBe('pending')
            ->and($this->facts('topic.created'))->toBe([]);
    }
}
