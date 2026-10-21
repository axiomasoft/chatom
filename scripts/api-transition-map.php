<?php

declare(strict_types=1);
use Chatom\Tests\Arch\Support\OwnersCatalogue;

/*
 * One-off generator of tests/Fixtures/Api: the transition map of the supported PHP surface from baseline 1f3dd861 to
 * the 1.0 candidate, and (with --baseline) the baseline php-api.json manifests. It reads the type-level target map
 * the plan keeps outside the repository runtime, so neither composer scripts nor CI call it: CI reads the fixture.
 *
 *   php scripts/api-transition-map.php <target-map.json> [--baseline]
 *
 * Type rows come from the target map (actions of phases P1/P2/P3 on a supported side). The rest is written here, each
 * line with its basis: change rows that alter behavior but no signature ("semantic"), member rows of kept types,
 * marker corrections and types added by later plan decisions, and the config/command rows of the platform section.
 * Hand-written type names are relative to the Chatom\ root (fqcn() prefixes them), so the repository's lexical
 * zone scan does not read them as imports of the packages they name.
 */

const BASELINE = '1f3dd861695256b3d096b12661f030639df44f3b';
const SUPPORTED = ['Api', 'SpiC', 'SpiI'];

/** Change rows whose signature stays; the change is behavior or a docblock, proven by the named tests. */
const SEMANTIC = [
    'Agents\Triggers\MentionTrigger' => 'structured mention set instead of a body regex (F16; tests/Feature/Agents)',
    'Attachments\AttachmentsServiceProvider' => 'registered via Plugins::add (D5; tests/Arch/PackageProviderLifecycleTest)',
    'Documents\Data\MessageDocument' => 'mention attrs actorType/actorId, legacy userId read as user (F19; document format, not a signature)',
    'Forum\ForumPlugin' => 'no requires (PluginManifest shape changed, the plugin class did not)',
    'Forum\ForumServiceProvider' => 'registered via Plugins::add (D5)',
    'Forum\ForumSpaceProvider' => 'no attachment model and no attachments feature default (D10)',
    'Operations\Pipeline\OperationContext' => 'replaceCommand() refuses actor/space/target/channel type changes (F10)',
    'Outbox\OutboxWriter' => 'completeLocked() is @internal (docblock; the manifest lists public members regardless)',
    'Poll\PollServiceProvider' => 'registered via Plugins::add (D5)',
    'VoiceMessage\Exceptions\MediaProbeUnavailableException' => 'message names Chatom\Storage\Contracts\MediaProbe',
    'VoiceMessage\VoiceMessagePlugin' => 'no requires; declares mediaProbe(MediaKind::Voice, ...)',
    'VoiceMessage\VoiceMessageServiceProvider' => 'registered via Plugins::add; no AttachmentProbe binding',
    'Webhooks\WebhooksServiceProvider' => "registered via Plugins::add; 'enabled' key retired (D9)",
];

/** Marker of the 1.0 type where a plan decision corrected the target map. */
const MARKERS = [
    'Messages\Contracts\RejectionReason' => ['Api', 'D28: MessageRejectedException [Api]::reason() exposes it (R5)'],
    'VoiceMessage\Testing\FakeMediaProbe' => ['SpiI', 'D28: implements MediaProbe [SpiI], returns MediaProbeResult [SpiC] (R5)'],
];

/** Supported types added by plan decisions after the target map was drawn. */
const EXTRA_TYPES = [
    ['baseline' => null, 'target' => 'Plugins\Contracts\GraphView', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Plugins\Testing\PluginTesting', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Documents\Testing\NodeRegistryView', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Documents\Testing\DocumentTesting', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2: bounded document testing port; nodes(array $definitions): NodeRegistryView uses the retained registry; shipped extensionsFixture name and signature remain as recorded in tests/Fixtures/Api/testing-boundary-signatures.json'],
    ['baseline' => null, 'target' => 'Spaces\Testing\SpaceRegistryView', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Spaces\Testing\SpaceTesting', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Agents\Testing\AgentJob', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Agents\Testing\AgentJobs', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Schema\Testing\SchemaTesting', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P3', 'basis' => 'D33 revision2'],
    ['baseline' => null, 'target' => 'Spaces\Concerns\CapturesTenantContext', 'marker' => null, 'target_marker' => 'SpiI', 'action' => 'new', 'phase' => 'P2', 'basis' => 'D27'],
    ['baseline' => null, 'target' => 'Events\Contracts\EventEnvelopeFactory', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P2', 'basis' => 'D10'],
    ['baseline' => null, 'target' => 'Operations\Pipeline\CoreStages', 'marker' => null, 'target_marker' => 'SpiC', 'action' => 'new', 'phase' => 'P2', 'basis' => 'D9'],
];

/** Member changes of kept types: [type, member key, added|removed|changed, basis]. */
const MEMBERS = [
    ['Configuration\Testing\ChatomConfig', 'methods.actorProviders', 'added', 'D33 revision2: bounded fixture codec, reset, section compilation and compiled actor providers'],
    ['Configuration\Testing\ChatomConfig', 'methods.compileFixture', 'added', 'D33 revision2: bounded fixture codec, reset, section compilation and compiled actor providers'],
    ['Configuration\Testing\ChatomConfig', 'methods.decodeFixture', 'added', 'D33 revision2: bounded fixture codec, reset, section compilation and compiled actor providers'],
    ['Configuration\Testing\ChatomConfig', 'methods.encodeFixture', 'added', 'D33 revision2: bounded fixture codec, reset, section compilation and compiled actor providers'],
    ['Configuration\Testing\ChatomConfig', 'methods.resetFixtures', 'added', 'D33 revision2: bounded fixture codec, reset, section compilation and compiled actor providers'],
    ['Testkit\Contracts\PluginContractTestCase', 'methods.graph', 'changed', 'D33 revision2: compatible GraphView implemented by the retained concrete graph; tests/Fixtures/Api/testing-boundary-signatures.json'],
    ['Actors\Data\ActorRef', 'constants.TYPE_PATTERN', 'added', 'D28 (P2.13 actor type grammar)'],
    ['Agents\Contracts\AgentTrigger', 'methods.invocationKey', 'added', 'D12: stable handler invocation key'],
    ['Agents\Contracts\AgentTrigger', 'methods.withInvocation', 'added', 'D12: bind invocation before dispatch'],
    ['ChatomServiceProvider', 'constants.CONFIG_SECTIONS', 'changed', 'D28 (D15 Tenancy/Http sections); P3.4 BroadcastingSection (D9)'],
    ['Configuration\Data\RouteSettings', 'methods.__construct', 'changed', 'P3.4 (D8): endpoints = chatom.route.endpoints groups; REST opt-out chatom.route.enabled (D11)'],
    ['Configuration\Data\RouteSettings', 'properties.enabled', 'added', 'D11: REST opt-out chatom.route.enabled'],
    ['Configuration\Data\RouteSettings', 'properties.endpoints', 'added', 'P3.4 (D8): chatom.route.endpoints'],
    ['Errors\Enums\ErrorCode', 'cases.RepairScanUnsupported', 'added', 'D28 (D7 bounded scan)'],
    ['Http\Concerns\ResolvesChatomHttp', 'methods.mayView', 'added', 'D28 (D7 uniform 404)'],
    ['Http\Concerns\ResolvesChatomHttp', 'methods.viewableChannelIds', 'added', 'D28 (D7 uniform 404)'],
    ['Http\Concerns\ResolvesChatomHttp', 'methods.visibleChannelOrFail', 'added', 'D28 (D7 uniform 404)'],
    ['Http\Concerns\ResolvesChatomHttp', 'methods.visibleMessageOrFail', 'added', 'D28 (D7 uniform 404)'],
    ['Http\Concerns\ResolvesChatomHttp', 'methods.visibleOrFail', 'added', 'D28 (D7 uniform 404)'],
    ['Messages\Contracts\MessagePipeData', 'methods.parentId', 'added', 'D19: parent id of the send command before Persist'],
    ['Messages\Data\MessageView', 'methods.__construct', 'changed', 'upgrade-map#members (attachments) + #rest-events (thread_root_id)'],
    ['Messages\Data\MessageView', 'properties.attachments', 'added', 'upgrade-map#members: MessageView::$attachments via MessageFileSource'],
    ['Messages\Data\MessageView', 'properties.threadRoot', 'added', 'upgrade-map#rest-events: thread_root_id in view'],
    ['Outbox\Enums\OutboxEvent', 'cases.MessageHidden', 'added', 'D22'],
    ['Outbox\Enums\OutboxEvent', 'cases.MessageRestored', 'added', 'D22'],
    ['Schema\Data\SchemaSpace', 'methods.__construct', 'changed', 'upgrade-map#schema-data: SchemaSpace::feature() (D13)'],
    ['Schema\Data\SchemaSpace', 'methods.feature', 'added', 'upgrade-map#schema-data: SchemaSpace::feature() (D13)'],
    ['Schema\Data\SchemaSpace', 'properties.features', 'added', 'upgrade-map#schema-data: SchemaSpace::feature() (D13)'],
    ['Schema\Exceptions\SchemaStateException', 'methods.componentUnavailable', 'added', 'D13 (stabilization T08)'],
    ['Telemetry\Enums\ProjectionCode', 'cases.ThreadRoot', 'added', 'D16'],
    ['Testkit\Contracts\HandlerContractTestCase', 'methods.unauthorizedCallerCanViewChannel', 'added', 'D28 (R7)'],
    ['Testkit\PackageTestCase', 'methods.tearDownInteractsWithMigrations', 'added', 'D35 (test-run-modes: keep the SQLite in-memory schema between RefreshDatabase tests)'],
    ['Testkit\Scenarios\AgentScenario', 'methods.a_text_mention_triggers_only_by_explicit_opt_in_and_only_as_a_whole_token', 'added', 'D28 (D7 structured trigger)'],
    ['Testkit\Scenarios\AgentScenario', 'methods.an_unmentioned_bot_stays_silent_and_a_mention_is_an_actor_ref_not_an_id_or_text', 'added', 'D28 (D7 structured trigger)'],
    ['Testkit\Scenarios\AgentScenario', 'methods.an_unmentioned_bot_stays_silent_and_typed_ids_do_not_prefix_match', 'removed', 'D28 (D7 structured trigger)'],
    ['Testkit\Scenarios\AgentScenario', 'methods.mention', 'added', 'D28 (D7 structured trigger)'],
];

/** Platform (config/commands/routes/providers) changes: [package, key, added|removed|changed, basis]. */
const PLATFORM = [
    ['core', 'command:chatom:relay', 'added', 'upgrade-map#config-cli: chatom:relay moves to core (D12)'],
    ['broadcasting', 'config:chatom-broadcasting.max_payload_bytes', 'removed', 'upgrade-map#config-cli: chatom.broadcasting.max_payload_bytes (D9, P3.4)'],
    ['core', 'config:chatom.broadcasting.max_payload_bytes', 'added', 'upgrade-map#config-cli (D9, P3.4)'],
    ['broadcasting', 'composer', 'removed', 'upgrade-map#config-cli: axiomasoft/chatom-broadcasting retires into axiomasoft/chatom (P3.4, F20)'],
    ['broadcasting', 'providers', 'removed', 'type-map#retired: BroadcastingServiceProvider (P3.4, F20)'],
    ['broadcasting', 'publishTags', 'removed', 'identities#resources: chatom-broadcasting-config retired (D9, P3.4)'],
    ['core', 'config:chatom.http.space_selector', 'added', 'D15 (contracts#tenancy)'],
    ['core', 'config:chatom.route.enabled', 'added', 'D11: REST opt-out, default true, env CHATOM_ROUTES'],
    ['core', 'config:chatom.route.endpoints', 'added', 'upgrade-map#config-cli: presence/typing/search routes by chatom.route.endpoints (D8, P3.4)'],
    ['core', 'route:GET channels/{channel}/online', 'added', 'identities#routes: endpoint group presence (D8, P3.4)'],
    ['core', 'route:GET channels/{channel}/search', 'added', 'identities#routes: endpoint group search (D8, P3.4)'],
    ['core', 'route:POST channels/{channel}/typing/start', 'added', 'identities#routes: endpoint group typing (D8, P3.4)'],
    ['core', 'route:POST channels/{channel}/typing/stop', 'added', 'identities#routes: endpoint group typing (D8, P3.4)'],
    ['core', 'route:POST presence/heartbeat', 'added', 'identities#routes: endpoint group presence (D8, P3.4)'],
    ['presence', 'composer', 'removed', 'upgrade-map#config-cli: axiomasoft/chatom-presence retires into axiomasoft/chatom (P3.4, F20)'],
    ['presence', 'providers', 'removed', 'type-map#retired: PresenceServiceProvider (P3.4, F20)'],
    ['presence', 'route:GET channels/{channel}/online', 'removed', 'moves to core, endpoint group presence (P3.4)'],
    ['presence', 'route:POST channels/{channel}/typing/start', 'removed', 'moves to core, endpoint group typing (P3.4)'],
    ['presence', 'route:POST channels/{channel}/typing/stop', 'removed', 'moves to core, endpoint group typing (P3.4)'],
    ['presence', 'route:POST presence/heartbeat', 'removed', 'moves to core, endpoint group presence (P3.4)'],
    ['search', 'composer', 'removed', 'upgrade-map#config-cli: axiomasoft/chatom-search retires into axiomasoft/chatom (P3.4, F20)'],
    ['search', 'providers', 'removed', 'type-map#retired: SearchServiceProvider (P3.4, F20)'],
    ['search', 'route:GET channels/{channel}/search', 'removed', 'moves to core, endpoint group search (P3.4)'],
    ['core', 'config:chatom.tenancy.context', 'added', 'D15 (contracts#tenancy)'],
    ['forum', 'config:chatom-forum.features', 'added', 'D9/D10'],
    ['forum', 'config:chatom-forum.models', 'added', 'D9/D10'],
    ['webhooks', 'command:chatom:redrive', 'removed', 'upgrade-map#config-cli: chatom:webhooks:redrive'],
    ['webhooks', 'command:chatom:relay', 'removed', 'upgrade-map#config-cli: chatom:relay (core) + chatom:webhooks:retry'],
    ['webhooks', 'command:chatom:webhooks:redrive', 'added', 'upgrade-map#config-cli'],
    ['webhooks', 'command:chatom:webhooks:retry', 'added', 'upgrade-map#config-cli'],
    ['webhooks', 'command:chatom:webhooks:register', 'added', 'identities#commands: chatom:webhooks:{register,list,show,rotate,disable} (new P3), D34'],
    ['webhooks', 'command:chatom:webhooks:list', 'added', 'identities#commands: chatom:webhooks:{register,list,show,rotate,disable} (new P3), D34'],
    ['webhooks', 'command:chatom:webhooks:show', 'added', 'identities#commands: chatom:webhooks:{register,list,show,rotate,disable} (new P3), D34'],
    ['webhooks', 'command:chatom:webhooks:rotate', 'added', 'identities#commands: chatom:webhooks:{register,list,show,rotate,disable} (new P3), D34'],
    ['webhooks', 'command:chatom:webhooks:disable', 'added', 'identities#commands: chatom:webhooks:{register,list,show,rotate,disable} (new P3), D34'],
    ['webhooks', 'config:chatom-webhooks.enabled', 'removed', 'upgrade-map#config-cli (D9)'],
    ['webhooks', 'config:chatom-webhooks.max_redirects', 'changed', 'upgrade-map#rest-events: redirects off by default (P1)'],
];

/** Surfaces outside php-api.json: each wire/config/CLI/Composer/npm upgrade-map row of P1–P3 with the check that proves it. */
const SURFACES = [
    ['rest', 'invisible private resource 403 -> 404; visible forbidden action stays 403', 'P1', 'vendor/bin/pest tests/Integration/Security'],
    ['rest', 'thread_root_id in message view/resource/schema/TS', 'P2', 'vendor/bin/pest tests/Golden && pnpm quality:js'],
    ['rest', 'member targeting ActorRef {type,id}; shorthand = default actor type', 'P2', 'vendor/bin/pest tests/Integration/Http/MemberEndpointsTest.php'],
    ['rest', 'unknown body fields of presence heartbeat/typing/forum flag resolve -> 422', 'P2', 'vendor/bin/pest tests/Integration/Http/StrictBodyTest.php'],
    ['rest', 'module error codes in owner schemas, composed by the generator', 'P2', 'composer test:error-codes'],
    ['rest', 'message.attachments = core FileReference[] (type,url,size_bytes,name,meta + index)', 'P2', 'composer test:contracts'],
    ['events', 'realtime chatom.space.{space}.channel.{id} outside default; chatom.tenant.{tenant}. prefix', 'P2', 'vendor/bin/pest tests/Integration/Realtime && pnpm quality:js'],
    ['events', 'message.hidden / message.restored shared families (D22)', 'P2', 'vendor/bin/pest tests/Golden tests/Integration/Contracts'],
    ['events', 'webhook 3xx: redirects off; opt-in same-origin 307/308 only', 'P1', 'vendor/bin/pest packages/webhooks/tests'],
    ['js', 'mention click callback (actor: ActorRef)', 'P2', 'pnpm quality:js'],
    ['js', 'channelName(channelId, space?, tenant?), userChannelName(actor, tenant?); tenant option/attribute', 'P2', 'pnpm quality:js'],
    ['js', 'UserId aliases -> ActorRef', 'P2', 'pnpm quality:js'],
    ['composer', 'Install optional packages separately: axiomasoft/chatom-{attachments,poll,voice-message,webhooks,forum}; axiomasoft/chatom-broadcasting, axiomasoft/chatom-presence, axiomasoft/chatom-search and axiomasoft/chatom-full retire into core', 'P3', 'vendor/bin/pest tests/Integration/PackageLayoutTest.php && bash scripts/test-consumer-install.sh'],
    ['config', 'Broadcasting/Presence/Search ServiceProvider lines leave bootstrap/providers.php', 'P3', 'vendor/bin/pest tests/Arch/ProviderRegistrationTest.php tests/Integration/PackageLayoutTest.php'],
    ['rest', 'presence/typing/search routes load by chatom.route.endpoints (names and URIs unchanged)', 'P3', 'scripts/t sqlite -p core --filter=EndpointGroup'],
    ['rest', 'json-schema $id of the presence endpoints urn:chatom:schema:presence:* -> urn:chatom:schema:core:* (bodies unchanged, D35)', 'P3', 'composer test:contracts'],
    ['config', 'config/chatom-broadcasting.php -> chatom.broadcasting.max_payload_bytes (env unchanged)', 'P3', 'composer test:config-schema'],
    ['cli', 'chatom:repair + --scan --limit --cursor (fixed cap, D32)', 'P3', 'vendor/bin/pest tests/Integration/Repair/RepairScanTest.php'],
    ['cli', 'removing a module with a non-empty queue: drain it first; a job of an inactive module ends without effect (D13)', 'P3', 'scripts/t all tests/Integration/Extraction/PackageExtractionRehearsalTest.php'],
    ['js', '@axiomasoft/chatom/attachments/{vue,react} -> @axiomasoft/chatom-attachments/{vue,react}; CSS -> @axiomasoft/chatom-attachments/{vue,react}/style.css', 'P3', 'pnpm quality:js && node scripts/check-js-pack.mjs'],
    ['js', '@axiomasoft/chatom/poll/* -> @axiomasoft/chatom-poll/*', 'P3', 'pnpm quality:js && node scripts/check-js-pack.mjs'],
    ['js', '@axiomasoft/chatom/voice-message/* -> @axiomasoft/chatom-voice-message/*', 'P3', 'pnpm quality:js && node scripts/check-js-pack.mjs'],
    ['js', '@axiomasoft/chatom/forum (/vue, /vue/style.css) -> @axiomasoft/chatom-forum (/vue, /vue/style.css)', 'P3', 'pnpm quality:js && node scripts/check-js-pack.mjs'],
    ['js', 'client.attachments.upload() -> createAttachmentsClient(client) from @axiomasoft/chatom-attachments', 'P3', 'pnpm quality:js'],
    ['js', 'Vue useAttachments (core ./vue) -> @axiomasoft/chatom-attachments/vue', 'P3', 'pnpm quality:js'],
    ['composer', '`composer require axiomasoft/chatom:^1.0` installs core; package versions evolve independently after the shared 1.0.0 start', 'P3', 'vendor/bin/pest tests/Arch/PublishedManifestTest.php'],
    ['composer', '`composer require axiomasoft/chatom-attachments:^1.0` installs attachments; package versions evolve independently after the shared 1.0.0 start', 'P3', 'vendor/bin/pest tests/Arch/PublishedManifestTest.php'],
    ['composer', '`composer require axiomasoft/chatom-poll:^1.0` installs poll; package versions evolve independently after the shared 1.0.0 start', 'P3', 'vendor/bin/pest tests/Arch/PublishedManifestTest.php'],
    ['composer', '`composer require axiomasoft/chatom-voice-message:^1.0` installs voice-message; package versions evolve independently after the shared 1.0.0 start', 'P3', 'vendor/bin/pest tests/Arch/PublishedManifestTest.php'],
    ['composer', '`composer require axiomasoft/chatom-webhooks:^1.0` installs webhooks; package versions evolve independently after the shared 1.0.0 start', 'P3', 'vendor/bin/pest tests/Arch/PublishedManifestTest.php'],
    ['composer', '`composer require axiomasoft/chatom-forum:^1.0` installs forum; package versions evolve independently after the shared 1.0.0 start', 'P3', 'vendor/bin/pest tests/Arch/PublishedManifestTest.php'],
    ['composer', '`composer require --dev axiomasoft/chatom-testkit:^1.0` installs testkit; package versions evolve independently after the shared 1.0.0 start', 'P3', 'vendor/bin/pest tests/Arch/PublishedManifestTest.php'],
    ['js', '`pnpm add @axiomasoft/chatom@^1.0.0` installs core, Vue, React and widget; add `@axiomasoft/chatom-attachments@^1.0.0`, `@axiomasoft/chatom-poll@^1.0.0`, `@axiomasoft/chatom-voice-message@^1.0.0` or `@axiomasoft/chatom-forum@^1.0.0` for the features used. Testing: `pnpm add -D @axiomasoft/chatom-testkit@^1.0.0`. Companion packages peer on core `^1.0.0`; PHP webhooks has no npm package', 'P3', 'node scripts/check-js-pack.mjs'],
    ['config', 'Remove `chatom.modules` and calls to `Plugins::module()`; installed package providers call `Plugins::add()`. Disable discovery with `extra.laravel.dont-discover` or disable a plugin with `chatom.plugins.disabled`', 'P3', 'vendor/bin/pest tests/Arch/PackageProviderLifecycleTest.php'],
    ['cli', 'Remove `--modules` from `php artisan chatom:install`; install each optional Composer package explicitly, then run `php artisan chatom:schema:sync` and `php artisan migrate`', 'P3', 'vendor/bin/pest tests/Arch/FrozenIdentitiesTest.php'],
    ['spi', '`EventEnvelopeFactory` builds core event envelopes for packages; use `CoreStages` anchors with `StageDefinition::before()` / `after()` instead of core pipeline implementation classes', 'P3', 'vendor/bin/pest tests/Arch/ApiTransitionMapTest.php'],
    ['spi', '`AgentTrigger::withInvocation()` binds the stable handler invocation key before dispatch; `MessagePipeData::parentId()` exposes the parent id before Persist (null for a top-level message)', 'P3', 'vendor/bin/pest tests/Arch/ApiTransitionMapTest.php'],
    ['config', '`chatom.route.enabled` (`CHATOM_ROUTES`, default true) disables REST routes for headless hosts while domain operations and commands remain available', 'P3', 'vendor/bin/pest tests/Arch/ApiTransitionMapTest.php'],
    ['schema', 'The schema registry records applied steps, space, connection and tables. Run `chatom:schema:sync` then migrate to adopt existing installations. Removing a package preserves its tables; `chatom:schema:status` reports them as `unregistered`. Drain its queues before removing it', 'P3', 'scripts/t sqlite tests/Integration/Extraction/PackageExtractionRehearsalTest.php'],
    ['config', 'Enabling attachments requires a registered `MessageFileSource` (the attachments package or a custom provider); compilation otherwise reports `CAP-FILES-002` with wire error code `invalid_configuration`', 'P3', 'vendor/bin/pest tests/Arch/ApiTransitionMapTest.php'],
];

function fqcn(string $relative): string
{
    return 'Chatom\\'.$relative;
}

$args = array_slice($argv, 1);
$source = $args[0] ?? '';

if (! is_file($source)) {
    fwrite(STDERR, "usage: php scripts/api-transition-map.php <target-map.json> [--baseline]\n");
    exit(2);
}

require dirname(__DIR__).'/vendor/autoload.php';

$root = dirname(__DIR__);
$out = $root.'/tests/Fixtures/Api';
$map = json_decode((string) file_get_contents($source), true, 512, JSON_THROW_ON_ERROR);

if (($map['baseline'] ?? null) !== BASELINE) {
    fwrite(STDERR, 'target map baseline is not '.BASELINE."\n");
    exit(1);
}

if (in_array('--baseline', $args, true)) {
    @mkdir($out.'/baseline-'.substr(BASELINE, 0, 8), 0755, true);
    exec('git -C '.escapeshellarg($root).' ls-tree -r --name-only '.BASELINE.' packages', $paths);

    foreach ($paths as $path) {
        if (preg_match('#^packages/([^/]+)/resources/contracts/php-api\.json$#', $path, $match) === 1) {
            $json = shell_exec('git -C '.escapeshellarg($root).' show '.BASELINE.':'.escapeshellarg($path));
            file_put_contents($out.'/baseline-'.substr(BASELINE, 0, 8).'/'.$match[1].'.json', (string) $json);
        }
    }
}

$types = [];

foreach ($map['types'] as $row) {
    $supported = in_array($row['marker'] ?? null, SUPPORTED, true) || in_array($row['target_marker'] ?? null, SUPPORTED, true);

    if (! $supported || ! in_array($row['phase'] ?? null, ['P1', 'P2', 'P3'], true) || in_array($row['action'], ['keep', 'relocate'], true)) {
        continue;
    }

    $target = ($row['target'] ?? '') === '' ? null : $row['target'];
    $relative = $target === null ? null : substr($target, strlen('Chatom\\'));
    [$marker, $basis] = MARKERS[$relative] ?? [$row['target_marker'] ?? null, 'type-map'];
    $semantic = SEMANTIC[substr((string) $row['fqcn'], strlen('Chatom\\'))] ?? null;
    $types[] = [
        'baseline' => ($row['fqcn'] ?? '') === '' ? null : $row['fqcn'],
        'target' => $target,
        'marker' => $row['marker'] ?? null,
        'target_marker' => in_array($marker, SUPPORTED, true) ? $marker : 'internal',
        'action' => $row['action'],
        'phase' => $row['phase'],
        'surface' => $row['action'] === 'change' ? ($semantic !== null ? 'semantic' : 'members') : null,
        'basis' => $row['action'] === 'change' && $semantic !== null ? $basis.'; '.$semantic : $basis,
    ];
}

foreach (EXTRA_TYPES as $row) {
    $types[] = [...$row, 'target' => fqcn($row['target']), 'surface' => null];
}

// The candidate surface of every type a row reshapes or introduces, and the new value of each platform row, so a later
// member, parent or default change of those is a map change too, not a free pass.
$head = $platform = [];

$manifests = array_filter(array_map(
    static fn (string $resources): string => $resources.'/contracts/php-api.json',
    OwnersCatalogue::fromRoot($root)->directories('resources'),
), is_file(...));

foreach ($manifests as $file) {
    $manifest = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

    foreach ($manifest['types'] as $fqcn => $type) {
        $head[$fqcn] = $type + ['package' => $manifest['package']];
    }
    $platform[$manifest['package']] = $manifest['platform'] ?? [];
}

foreach ($types as &$row) {
    $pinned = $row['action'] === 'change' ? $row['surface'] === 'members' : in_array($row['target_marker'], SUPPORTED, true);
    $row['target_sha256'] = $pinned && isset($head[$row['target']]) ? hash('sha256', json_encode($head[$row['target']], JSON_THROW_ON_ERROR)) : null;
}
unset($row);

/** The value of one platform line as ApiTransitionMapTest reads it ("config:<key>", "command:<name>", "route:<method> <uri>" or a section name). */
function platformValue(array $platform, string $key): ?string
{
    if (! str_contains($key, ':')) {
        return array_key_exists($key, $platform) ? json_encode($platform[$key], JSON_THROW_ON_ERROR) : null;
    }

    [$section, $name] = explode(':', $key, 2);

    if ($section === 'config') {
        return array_key_exists($name, $platform['config'] ?? []) ? json_encode($platform['config'][$name], JSON_THROW_ON_ERROR) : null;
    }

    if ($section === 'route') {
        foreach ($platform['routes'] ?? [] as $route) {
            if ($name === $route['method'].' '.$route['uri']) {
                return $route['name'] ?? '';
            }
        }

        return null;
    }

    foreach ($platform['commands'] ?? [] as $command) {
        if ($command['name'] === $name) {
            return $command['signature'];
        }
    }

    return null;
}

usort($types, static fn (array $a, array $b): int => [$a['baseline'] ?? $a['target'], $a['target']] <=> [$b['baseline'] ?? $b['target'], $b['target']]);
$fixture = [
    'schema' => 'chatom.api-transition-map/1',
    'baseline' => BASELINE,
    'source' => ['target_map_sha256' => hash_file('sha256', $source), 'decisions' => ['D8', 'D9', 'D10', 'D11', 'D13', 'D15', 'D16', 'D22', 'D27', 'D28', 'D33', 'D34', 'D35']],
    'types' => $types,
    'members' => array_map(static fn (array $m): array => ['type' => fqcn($m[0]), 'member' => $m[1], 'change' => $m[2], 'basis' => $m[3]], MEMBERS),
    'platform' => array_map(static fn (array $p): array => [
        'package' => $p[0], 'key' => $p[1], 'change' => $p[2], 'to' => platformValue($platform[$p[0]] ?? [], $p[1]), 'basis' => $p[3],
    ], PLATFORM),
    'surfaces' => array_map(static fn (array $s): array => ['surface' => $s[0], 'row' => $s[1], 'phase' => $s[2], 'verify' => $s[3]], SURFACES),
];
@mkdir($out, 0755, true);
file_put_contents($out.'/transition-map.json', json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
echo 'transition-map.json: '.count($types).' type rows, '.count(MEMBERS).' member rows, '.count(PLATFORM).' platform rows, '.count(SURFACES)." wire rows\n";
