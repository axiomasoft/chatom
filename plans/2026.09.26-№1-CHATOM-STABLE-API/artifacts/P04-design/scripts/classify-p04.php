<?php

declare(strict_types=1);

/**
 * P04 classification proposal for every non-internal type after P03 (facts/inventory-final.tsv).
 * Read-only; run from the repository root after p04-facts.php:
 *
 *   php <this>   # writes artifacts/P04-design/classification-p04.tsv, prints counts per item/verdict
 *
 * verdict:   api | spi-implement | spi-call | internalize (move under <Module>\Internal\) | replace (new type named in
 *            `target`, old one deleted) | delete
 * item:      owning P04 item; P04.2/P04.4 rows marked `review` are frontier proposals (criteria: research/P04-design.md §5)
 * The first matching rule wins; rule ids are cited in the dossier.
 */

$root = getcwd();
$d = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P04-design';
$rows = array_map(static fn (string $l): array => explode("\t", $l), file($d.'/facts/inventory-final.tsv', FILE_IGNORE_NEW_LINES));
$head = array_shift($rows);
$inv = array_map(static fn (array $r): array => array_combine($head, $r), $rows);

$xpkg = [];
foreach (array_slice(file($d.'/facts/xpkg-final.tsv', FILE_IGNORE_NEW_LINES), 1) as $l) {
    [$importer, $owner, $fqcn, , $files] = explode("\t", $l);
    if ($importer !== $owner && $importer !== 'core') {
        $xpkg[$fqcn][] = "{$importer}:{$files}";
    }
}

// [id, regex on final FQCN, verdict, item, target, confidence]
$rules = [
    // P04.3 — errors
    ['E1', '/^Chatom\\\\Errors\\\\Enums\\\\ErrorCode$/', 'api', 'P04.3', 'core codes only; companion codes -> own <Pkg>ErrorCode enums', 'firm'],
    ['E2', '/\\\\Enums\\\\\w+TransitionCode$/', 'internalize', 'P04.3', 'exceptions carry the ErrorCode string; outcome enums are transition internals', 'firm'],
    ['E3', '/\\\\Exceptions\\\\\w+$/', 'api', 'P04.3', 'extends ChatomException(errorCode, category, message, context)', 'firm'],
    // P04.2 — Application API (replaced / reshaped / enums in view and command signatures)
    ['A1', '/^Chatom\\\\Chatom$/', 'api', 'P04.2', 'final readonly accessor of the 10 module interfaces', 'firm'],
    ['A2', '/^Chatom\\\\Facades\\\\Chatom$/', 'api', 'P04.2', '@method static list = module interfaces', 'firm'],
    ['A3', '/^Chatom\\\\Channels\\\\Data\\\\(CreateChannelData|QueryChannelsData)$/', 'replace', 'P04.2', 'Chatom\\Channels\\Data\\{CreateChannel,QueryChannels}', 'firm'],
    ['A4', '/^Chatom\\\\Messages\\\\Data\\\\(SendMessageData|EditMessageData)$/', 'replace', 'P04.2', 'Chatom\\Messages\\Data\\{SendMessage,EditMessage}', 'firm'],
    ['A5', '/^Chatom\\\\Operations\\\\Data\\\\SendMessageResult$/', 'replace', 'P04.2', 'Chatom\\Messages\\Data\\SendMessageResult{message: MessageView, receipt: ReceiptCode}', 'firm'],
    ['A6', '/^Chatom\\\\Actors\\\\ActorIdentity$/', 'replace', 'P04.2', 'Chatom\\Actors\\Data\\ActorRef', 'firm'],
    ['A7', '/^Chatom\\\\Documents\\\\ChatomDocument$/', 'replace', 'P04.2', 'Chatom\\Documents\\Data\\MessageDocument', 'firm'],
    ['A8', '/^Chatom\\\\ReadState\\\\ReadReceiptService$/', 'internalize', 'P04.2', 'Chatom\\ReadState\\Internal\\Services\\ReadReceiptService (behind ReadState interface)', 'firm'],
    ['A9', '/^Chatom\\\\Actors\\\\Contracts\\\\(Actor|ActorProvider)$/', 'spi-implement', 'P04.2', 'ActorProvider redesigned per type (type/kind/resolveMany/fromRequest/recognizes)', 'firm'],
    ['A10', '/^Chatom\\\\Operations\\\\Enums\\\\ReceiptCode$/', 'api', 'P04.2', 'SendMessageResult::$receipt', 'firm'],
    ['A11', '/^Chatom\\\\(Messages\\\\Enums\\\\(MessageType|MessageStatus|DeleteScope)|Members\\\\Enums\\\\MemberRole)$/', 'api', 'P04.2', 'view/command field types', 'firm'],
    ['A12', '/^Chatom\\\\(Channels|Members|Pins|Reactions)\\\\Data\\\\\w+Transition(Context|Result)$|^Chatom\\\\Operations\\\\Data\\\\MessageTransition(Context|Result)$|^Chatom\\\\ReadState\\\\Data\\\\ReadWatermarkAdvanceResult$/', 'internalize', 'P04.2', 'service transition internals (carry models)', 'firm'],
    ['A13', '/^Chatom\\\\Documents\\\\Data\\\\ResolvedExtension$/', 'api', 'P04.2', 'MessageView::$nodes item type (PLAN3.P08.2 may reshape)', 'firm'],
    // P04.6 — domain events on views
    ['V1', '/^Chatom\\\\(Channels|Members|Messages|Pins|Reactions|ReadState|Realtime|Documents)\\\\Events\\\\\w+$/', 'api', 'P04.6', 'payload = views / ids / ActorRef, no models', 'firm'],
    // P04.4 — SPI inventory (implement)
    ['S1', '/^Chatom\\\\(Documents\\\\Contracts\\\\(ExtensionHandler|ExtensionPayload|ProjectsActionState|ProvidesViewerProjection)|Messages\\\\Contracts\\\\(MessagePipe|SearchDriver)|Notifications\\\\Contracts\\\\PushDriver|Outbox\\\\Contracts\\\\(OutboxConsumer|OutboundEventSink)|Realtime\\\\Contracts\\\\(BroadcastDriver|PresenceStore)|Repair\\\\Contracts\\\\ProjectionRebuilder|Storage\\\\Contracts\\\\(StorageDriver|AddressableStorageDriver)|Telemetry\\\\Contracts\\\\SignalRecorder|Audit\\\\Contracts\\\\AuditRecorder|Schema\\\\Contracts\\\\IdStrategy|Attachments\\\\Contracts\\\\AttachmentProbe)$/', 'spi-implement', 'P04.4', 'implemented by companions/apps', 'firm'],
    ['S2', '/^Chatom\\\\Agents\\\\Contracts\\\\(Agent|AgentHandler)$/', 'spi-implement', 'P04.4', 'D31 stub shape on ActorRef/MessageView; implementation PLAN3.P08.9 (+ TriggerPolicy stub)', 'firm'],
    ['S3', '/^Chatom\\\\(Spaces\\\\Models\\\\Concerns\\\\HasChatomSpace|Support\\\\Models\\\\Concerns\\\\HasChatomKey|Http\\\\Resources\\\\Concerns\\\\FormatsTimestamps)$/', 'spi-implement', 'P04.4', 'traits mixed into companion models/resources', 'review'],
    ['S4', '/^Chatom\\\\(Channels\\\\Models\\\\Channel|Messages\\\\Models\\\\Message|Members\\\\Models\\\\ChannelMember|Mentions\\\\Models\\\\Mention|Reactions\\\\Models\\\\Reaction|Pins\\\\Models\\\\Pin|Attachments\\\\Models\\\\Attachment)$/', 'spi-implement', 'P04.4', 'D24 base model for Space::models() (abstract per D24 — variant A), documented columns/relations', 'review'],
    ['S5', '/^Chatom\\\\Spaces\\\\ChatSpaceProvider$/', 'spi-implement', 'P04.4', 'fillMessage(SendMessage)/presentMessage(MessageView) signatures', 'review'],
    ['S6', '/^Chatom\\\\Http\\\\Requests\\\\ChatomFormRequest$/', 'spi-implement', 'P04.4', 'uniform chatom 403/422 body for companion requests', 'review'],
    ['S7', '/^Chatom\\\\Authorization\\\\Policies\\\\ChannelPolicy$/', 'spi-implement', 'P04.4', 'Space::policies() override base', 'review'],
    ['S8', '/^Chatom\\\\Plugins\\\\Legacy\\\\\w+$/', 'spi-implement', 'P04.4', 'P02 seam interfaces; deleted by P05-P08 before rc.1', 'review'],
    // P04.4 — SPI inventory (call)
    ['C1', '/^Chatom\\\\Authorization\\\\SenderAuthorization$/', 'replace', 'P04.4', 'Chatom\\Authorization\\Contracts\\Authorizer (Spi CALL; ActorRef/ChannelId/MemberView)', 'review'],
    ['C2', '/^Chatom\\\\Authorization\\\\Policies\\\\SpacePolicyResolver$/', 'replace', 'P04.4', 'Authorizer::can(actor, ability, channel) (Spi CALL); resolver internalized', 'review'],
    ['C3', '/^Chatom\\\\Spaces\\\\SpaceTransaction$/', 'replace', 'P04.4', 'Chatom\\Spaces\\Contracts\\SpaceTransactions (Spi CALL interface: run/afterCommit/connection/schema)', 'review'],
    ['C4', '/^Chatom\\\\Spaces\\\\SpaceRegistry$/', 'replace', 'P04.4', 'Chatom\\Spaces\\Contracts\\SpaceDefinitions (Spi CALL: get/has/all/default -> Space)', 'review'],
    ['C5', '/^Chatom\\\\Spaces\\\\Space$/', 'spi-call', 'P04.4', 'definition builder; internal accessors (storage(), materialize()) move off the public surface', 'review'],
    ['C6', '/^Chatom\\\\Capabilities\\\\CapabilityRegistry$/', 'replace', 'P04.4', 'Chatom\\Capabilities\\Contracts\\Capabilities (Spi CALL: enabled/requireEnabled(SpaceId, Capability))', 'review'],
    ['C7', '/^Chatom\\\\(Channels\\\\ChannelTypeRegistry|Configuration\\\\Config|Events\\\\EventEnvelope|Events\\\\EventFamilyRegistry|Schema\\\\IdStrategyResolver|Telemetry\\\\Signals|Audit\\\\Audits|Outbox\\\\OutboxRelay|Messages\\\\ViewerProjection|Messages\\\\Http\\\\Resources\\\\MessageResource|Http\\\\Resources\\\\CursorResourceCollection|ChatManager|Plugins\\\\LegacyRegistration)$/', 'spi-call', 'P04.4', 'interim SPI; owner phase replaces (P05 Config, P06 pipeline, P07 schema, PLAN3.P08 registrar, PLAN3.P10 wire)', 'review'],
    ['C8', '/^Chatom\\\\(Audit\\\\(Data\\\\AuditRecord|Enums\\\\AuditAction)|Diagnostics\\\\Data\\\\\w+|Documents\\\\Data\\\\(ExtensionTypeDefinition|LinkCardData)|Notifications\\\\Data\\\\PushNotificationData|Outbox\\\\Data\\\\OutboxRecord|Outbox\\\\Enums\\\\OutboxEvent|Repair\\\\Data\\\\(RepairManifest|RepairScope)|Repair\\\\Enums\\\\RepairOutcome|Telemetry\\\\Enums\\\\\w+|Capabilities\\\\Enums\\\\\w+|Channels\\\\Data\\\\ChannelTypeDefinition|Channels\\\\Enums\\\\ChannelAction|Events\\\\Enums\\\\\w+|Messages\\\\Pipeline\\\\SendContext|Attachments\\\\Data\\\\(AttachmentData|ImageData)|Attachments\\\\Enums\\\\(AttachmentType|MediaState))$/', 'spi-call', 'P04.4', 'types in SPI signatures', 'review'],
    // P04.4 — narrowing (internalize)
    ['I1', '/\\\\Contracts\\\\\w+Repository$|^Chatom\\\\Messages\\\\Contracts\\\\RecoveryReader$|^Chatom\\\\Operations\\\\Contracts\\\\IdempotencyReceiptStore$/', 'internalize', 'P04.4', 'persistence ports; companions use Api (Messages::find/findMany) or SPI read contracts', 'review'],
    ['I2', '/^Chatom\\\\(Operations\\\\Data\\\\Receipt(Completion|Intent|Result)|Outbox\\\\Data\\\\(OutboundIntent|OutboxStageResult)|Spaces\\\\Data\\\\(RestoredScope|ScopeIdentity)|Messages\\\\Data\\\\Recovery(Notice|Request)|Messages\\\\Enums\\\\PositionSource)$/', 'internalize', 'P04.4', 'no external consumer', 'review'],
    ['I3', '/^Chatom\\\\(Operations\\\\Models\\\\IdempotencyReceipt|Outbox\\\\Models\\\\OutboxMessage|Webhooks\\\\Models\\\\\w+|Poll\\\\Models\\\\PollExtension)$/', 'internalize', 'P04.4', 'infrastructure models; leave the Space::models() map', 'review'],
    ['I4', '/^Chatom\\\\(Http\\\\Controllers\\\\Controller|Audit\\\\DatabaseAuditRecorder|Telemetry\\\\NullSignalRecorder|Schema\\\\(AutoIncrementIds|UlidIds|Uuid7Ids|SpaceTablesBuilder)|Spaces\\\\(ScopeResolver|DefaultChatSpace)|Channels\\\\ChannelTypePresets|Documents\\\\ExtensionPresets|Messages\\\\MessageExtensionResolver|Messages\\\\Pipeline\\\\(?!SendContext)\w+)$/', 'internalize', 'P04.4', 'config may reference Internal FQCNs; companions use Illuminate base / SPI', 'review'],
    ['I5', '/^Chatom\\\\(Attachments\\\\Contracts\\\\(AttachmentStoreRepository|FinalizesValidatedAttachments)|Webhooks\\\\Contracts\\\\DnsResolver|Webhooks\\\\Enums\\\\\w+|Forum\\\\\w+\\\\(Data|Enums)\\\\\w+|Attachments\\\\AttachmentsConfig|Webhooks\\\\WebhooksConfig)$/', 'internalize', 'P04.4', 'companion-local; no PHP API for forum in 1.0 (HTTP/wire only)', 'review'],
    ['I6', '/^Chatom\\\\\w+\\\\Legacy\\\\\w+$/', 'internalize', 'P04.4', 'companion seam implementations -> <Pkg>\\Internal\\Legacy\\ (registered by own provider)', 'review'],
    // roots / testing / plugin payloads
    ['R1', '/ServiceProvider$/', 'api', 'P04.4', 'provider FQCN is referenced by bootstrap/providers.php', 'firm'],
    ['R2', '/^Chatom\\\\Forum\\\\ForumSpaceProvider$/', 'api', 'P04.4', 'consumer-registered space provider (config FQCN)', 'review'],
    ['R3', '/^Chatom\\\\\w+\\\\Testing\\\\\w+$/', 'api', 'P04.4', 'test double for applications', 'review'],
    ['R4', '/^Chatom\\\\(Poll\\\\Data\\\\(PollData|PollOption)|VoiceMessage\\\\Data\\\\VoiceMessageData)$/', 'api', 'P04.4', 'node payload DTOs applications build', 'review'],
];

$out = ["final_fqcn\tpackage\tzone\tkind\tverdict\titem\trule\tconfidence\ttarget\tforeign_importers"];
$count = [];
$unmatched = [];
foreach ($inv as $t) {
    if ($t['zone'] === 'internal') {
        continue;
    }
    $hit = null;
    foreach ($rules as $r) {
        if (preg_match($r[1], $t['final_fqcn']) === 1) {
            $hit = $r;

            break;
        }
    }
    if ($hit === null) {
        $unmatched[] = $t['final_fqcn'];

        continue;
    }
    [$id, , $verdict, $item, $target, $conf] = $hit;
    $out[] = implode("\t", [$t['final_fqcn'], $t['package'], $t['zone'], $t['kind'], $verdict, $item, $id, $conf, $target, implode(',', $xpkg[$t['final_fqcn']] ?? [])]);
    $count["{$item} {$verdict}"] = ($count["{$item} {$verdict}"] ?? 0) + 1;
}
file_put_contents($d.'/classification-p04.tsv', implode("\n", $out)."\n");
ksort($count);
foreach ($count as $k => $n) {
    fwrite(STDOUT, "{$k}\t{$n}\n");
}
fwrite(STDOUT, 'rows='.(count($out) - 1).' unmatched='.count($unmatched)."\n");
foreach ($unmatched as $u) {
    fwrite(STDERR, "UNMATCHED {$u}\n");
}
exit($unmatched === [] ? 0 : 1);
