<?php

declare(strict_types=1);

/**
 * Builds artifacts/P03-design/module-map-p03.csv (normative D21 layout map) from
 * facts/types.tsv + facts/xpkg-imports.tsv + facts/config-refs.tsv. Deterministic;
 * run from the repository root:  php <plan>/artifacts/P03-design/scripts/module-map.php
 *
 * Row format is the one relayout.php (and P02 move-classes.php) reads:
 *   item,action,old_fqcn,new_fqcn,new_package,note
 * action: move (FQCN changes) | keep (already in place) | merge (bridge: references
 * are redirected to new_fqcn and the bridge file is deleted).
 *
 * Placement algorithm (research/P03-design.md §3.2):
 *   1. module  — first matching MODULE_RULES regex on the FQCN relative to the package root;
 *   2. kind    — exception → Exceptions, enum → Enums, interface → Contracts, domain event
 *                → Events, DTO → Data; otherwise a layer (Models, Persistence, Http\…, Jobs,
 *                Console, Policies, Pipeline, Services, …);
 *   3. exposure — a layer type referenced from another package (xpkg-imports.tsv) or from a
 *                package config/stub (config-refs.tsv) is NOT put under Internal: layered
 *                types keep "<Module>\<Layer>\", service-layer types go to the module root.
 *                Otherwise the type goes to "<Module>\Internal\<Layer>\".
 */

$root = getcwd();
$dir = $root.'/plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03-design';
$factsDir = getenv('P03_FACTS_DIR') ?: $dir.'/facts';
$outFile = getenv('P03_MODULE_MAP_OUT') ?: $dir.'/module-map-p03.csv';

/** Core: relative FQCN regex => module ('' = package root, stays where it is). Order matters. */
const CORE_MODULES = [
    '#^(ChatomServiceProvider|Chatom|ChatManager|Facades\\\\Chatom)$#' => '',
    '#^Plugins\\\\#' => 'Plugins',
    '#^(Contracts\\\\(Chatable|UserResolver)|Http\\\\UserResolution\\\\.*|Http\\\\Middleware\\\\ResolveChatomUser|Operations\\\\ActorIdentity)$#' => 'Actors',
    '#^Contracts\\\\(ChatAgent|AgentHandler)$#' => 'Agents',
    '#^(Audit|Contracts\\\\Audit|Data\\\\Audit|Enums\\\\Audit)\\\\#' => 'Audit',
    '#^(Policies\\\\|Services\\\\ChannelTypes\\\\SenderAuthorization$|Exceptions\\\\ActionNotAllowedException$|Jobs\\\\ReauthorizeScopedWork$)#' => 'Authorization',
    '#^(Capabilities|Exceptions\\\\Capabilities)\\\\#' => 'Capabilities',
    '#^(Diagnostics\\\\|Console\\\\Commands\\\\DoctorCommand$)#' => 'Diagnostics',
    '#^(Repair\\\\|Contracts\\\\Repair\\\\|Data\\\\Repair\\\\|Enums\\\\Repair\\\\|Exceptions\\\\RepairRefusedException$|Console\\\\Commands\\\\(RepairCommand|RestoreRehearseCommand)$)#' => 'Repair',
    '#^(Exceptions\\\\ChatomException|Enums\\\\Errors\\\\ErrorCode|Support\\\\ErrorRegistry)$#' => 'Errors',
    '#^Events\\\\(EventEnvelope|EventAudience|EventFamily|EventFamilyRegistry|EventKind|UnknownEventException)$#' => 'Events',
    '#^(Configuration\\\\|Support\\\\Config$|Exceptions\\\\Configuration\\\\(FrozenDefinition|InvalidConfiguration)Exception$)#' => 'Configuration',
    '#^(Panels\\\\|Exceptions\\\\Panels\\\\|Exceptions\\\\Configuration\\\\(UnknownPanelConnection|SharedStorage|StaleScope)Exception$|Exceptions\\\\Storage\\\\MixedConnectionException$|Models\\\\Concerns\\\\HasChatomPanel$|Support\\\\(PanelTransaction|ScopeIdentity|ScopeResolver|ScopeRehydrator|RestoredScope)$|Console\\\\Commands\\\\(MakePanelCommand|PanelMigrationsCommand)$)#' => 'Spaces',
    '#^(Schema\\\\|Contracts\\\\IdStrategy$)#' => 'Schema',
    '#^(Contracts\\\\Drivers\\\\(Addressable)?StorageDriver|Drivers\\\\Storage\\\\NullStorageDriver|Exceptions\\\\Drivers\\\\StorageDriverUnavailableException)$#' => 'Storage',
    '#^(Contracts\\\\Drivers\\\\PushDriver|Drivers\\\\Push\\\\NullPushDriver|Data\\\\Messages\\\\PushNotificationData)$#' => 'Notifications',
    '#^(Contracts\\\\Drivers\\\\BroadcastDriver|Drivers\\\\Broadcast\\\\.*|Contracts\\\\Presence\\\\.*|Drivers\\\\Presence\\\\.*|Events\\\\Presence\\\\.*|Services\\\\Presence\\\\.*)$#' => 'Realtime',
    '#^Outbox\\\\#' => 'Outbox',
    '#^(Telemetry|Contracts\\\\Telemetry|Enums\\\\Telemetry)\\\\#' => 'Telemetry',
    '#^(Enums\\\\Members\\\\ReadMarkTransitionCode|Events\\\\Members\\\\MessagesRead|Services\\\\Members\\\\ReadReceiptService|Http\\\\Controllers\\\\ReadReceiptController|Http\\\\Requests\\\\MarkReadRequest|Operations\\\\ReadWatermarkAdvanceResult)$#' => 'ReadState',
    '#^(Content\\\\|Contracts\\\\Extensions\\\\|Data\\\\Extensions\\\\|Events\\\\Extensions\\\\|Exceptions\\\\Extensions\\\\|Services\\\\Extensions\\\\(ExtensionActionService|ExtensionChildWriter)$|Support\\\\Extension(Presets|Registry|TypeDefinition)$|Operations\\\\ExtensionActionFingerprint$|Http\\\\Controllers\\\\ExtensionActionController$|Http\\\\Requests\\\\ExtensionActionRequest$|Http\\\\Resources\\\\ExtensionResource$|Console\\\\Commands\\\\MakeExtensionCommand$)#' => 'Documents',
    '#^(Reactions\\\\|Models\\\\Reactions\\\\|Contracts\\\\Reactions\\\\|Repositories\\\\Reactions\\\\|Services\\\\Reactions\\\\|Enums\\\\Reactions\\\\|Events\\\\Reactions\\\\|Exceptions\\\\Reactions\\\\|Operations\\\\Reaction|Http\\\\(Controllers|Requests|Resources)\\\\(Add)?Reaction)#' => 'Reactions',
    '#^(Models|Contracts|Repositories|Services|Enums|Events|Exceptions)\\\\Pins\\\\|^Operations\\\\Pin|^Http\\\\(Controllers\\\\PinController|Resources\\\\PinResource)$#' => 'Pins',
    '#^(Models|Contracts|Repositories|Services)\\\\Mentions\\\\|^Http\\\\(Controllers\\\\MentionController|Resources\\\\MentionResource)$#' => 'Mentions',
    '#^(Models\\\\Members\\\\|Enums\\\\Members\\\\|Events\\\\Members\\\\|Exceptions\\\\Members\\\\|Exceptions\\\\NotAMemberException$|Operations\\\\Membership|Http\\\\Requests\\\\AddMemberRequest$|Http\\\\Resources\\\\MemberResource$)#' => 'Members',
    '#^(Models|Contracts|Repositories|Services|Data|Enums|Events|Exceptions)\\\\(Channels|ChannelTypes)\\\\|^Operations\\\\ChannelTransitionResult$|^Http\\\\(Controllers\\\\ChannelController|Requests\\\\(CreateChannel|UpdateChannel|ChannelRevision)Request|Resources\\\\ChannelResource)$|^Support\\\\ChannelType(Definition|Presets|Registry)$#' => 'Channels',
    '#^(Operations\\\\|Contracts\\\\Operations\\\\|Models\\\\Operations\\\\|Enums\\\\Operations\\\\|Exceptions\\\\Operations\\\\|Pipeline\\\\OperationContext$)#' => 'Operations',
    '#^(Models|Contracts|Repositories|Services|Data|Enums|Events|Exceptions)\\\\(Messages|Recovery|Viewer)\\\\|^Services\\\\Extensions\\\\MessageExtensionResolver$|^Actions\\\\Messages\\\\|^Pipeline\\\\|^Http\\\\(Controllers\\\\(MessageController|RecoveryController)|Requests\\\\(Send|Edit|Delete)MessageRequest|Resources\\\\MessageResource)$|^Console\\\\Commands\\\\BackfillMessagePositionsCommand$|^Contracts\\\\Drivers\\\\SearchDriver$|^Drivers\\\\Search\\\\NullSearchDriver$|^Exceptions\\\\RateLimitExceededException$|^Exceptions\\\\Pipeline\\\\|^Contracts\\\\Recovery\\\\#' => 'Messages',
    '#^Http\\\\#' => 'Http',
    '#^Models\\\\Concerns\\\\(HasChatomKey|HasExtraData)$#' => 'Support',
    '#^Console\\\\Commands\\\\(InstallCommand|PruneCommand)$#' => 'Internal',
];

/** Forum: first segment after the layer names the sub-module; listed singletons go to the package root. */
const FORUM_SUBMODULES = ['Moderation', 'ReadState', 'Subscriptions', 'Topics', 'Votes', 'Ranking', 'Search', 'Taxonomy'];

/** Bridges deleted by P03.1 (D21): old bridge FQCN => the pilot class it extends. */
const BRIDGES = [
    'Chatom\Models\Reactions\Reaction' => 'Chatom\Reactions\Reaction',
    'Chatom\Events\Reactions\ReactionAdded' => 'Chatom\Reactions\ReactionAdded',
    'Chatom\Events\Reactions\ReactionRemoved' => 'Chatom\Reactions\ReactionRemoved',
    'Chatom\Services\Reactions\ReactionService' => 'Chatom\Reactions\ReactionService',
    'Chatom\Repositories\Reactions\EloquentReactionRepository' => 'Chatom\Reactions\EloquentReactionRepository',
    'Chatom\Http\Controllers\ReactionController' => 'Chatom\Reactions\Http\ReactionController',
    'Chatom\Http\Requests\AddReactionRequest' => 'Chatom\Reactions\Http\AddReactionRequest',
    'Chatom\Http\Resources\ReactionResource' => 'Chatom\Reactions\Http\ReactionResource',
];

/** D23: package voice becomes voice-message (directory, Composer/npm name, namespace). */
const PACKAGE_RENAMES = ['voice' => ['voice-message', 'Chatom\\Voice\\', 'Chatom\\VoiceMessage\\']];

/** D23 short-name renames applied together with the voice-message namespace move. */
const CLASS_RENAMES = [
    'VoiceServiceProvider' => 'VoiceMessageServiceProvider',
    'VoiceData' => 'VoiceMessageData',
];

/** Classes an application names in its own config per docs/concepts/panels.md and docs/features/forum.md. */
const CONSUMER_REGISTERED = [
    'Chatom\\Panels\\ChatPanelProvider',
    'Chatom\\Panels\\DefaultChatPanel',
    'Chatom\\Forum\\Panels\\ForumPanelProvider',
];

/** Kind/layer for a relative FQCN (without package root). Returns [publicKind|null, layer]. */
function classify(string $rel, array $t): array
{
    $short = substr($rel, (int) strrpos('\\'.$rel, '\\'));
    if ($t['exception'] === 'yes') {
        return ['Exceptions', ''];
    }
    if ($t['kind'] === 'enum') {
        return ['Enums', ''];
    }
    if ($t['kind'] === 'interface') {
        return ['Contracts', ''];
    }
    if (preg_match('#(^|\\\\)Events\\\\(Channels|Members|Messages|Pins|Presence|Reactions|Extensions)\\\\#', $rel) || preg_match('#^Reactions\\\\Reaction(Added|Removed)$#', $rel)) {
        return ['Events', ''];
    }
    if (preg_match('#(^|\\\\)Data\\\\#', $rel)
        || preg_match('#^Operations\\\\.*(Result|Context)$#', $rel)
        || preg_match('#^Outbox\\\\(OutboundIntent|OutboxRecord|OutboxStageResult)$#', $rel)
        || preg_match('#Definition$#', $rel)
        || preg_match('#^(Diagnostics\\\\(DoctorFinding|DoctorReport|CapabilityDiagnostic)|Support\\\\(ScopeIdentity|RestoredScope)|Operations\\\\(ReceiptIntent|ReceiptCompletion))$#', $rel)) {
        return ['Data', ''];
    }
    $layers = [
        '#(^|\\\\)Models\\\\Concerns\\\\#' => 'Models\\Concerns',
        '#(^|\\\\)Models\\\\#' => 'Models',
        '#^Reactions\\\\Reaction$#' => 'Models',
        '#^Outbox\\\\Outbox(Event|Message)$#' => 'Models',
        '#(^|\\\\)Repositories\\\\|EloquentReactionRepository$|^Operations\\\\ConnectionOperationReceiptStore$#' => 'Persistence',
        '#(^|\\\\)Http\\\\(Controllers|Requests|Resources|Middleware|Contract|Concerns|UserResolution)\\\\(Concerns\\\\)?#' => 'Http',
        '#^Reactions\\\\Http\\\\#' => 'Http',
        '#(^|\\\\)Jobs\\\\#' => 'Jobs',
        '#(^|\\\\)Console\\\\(Commands\\\\)?|(^|\\\\)Commands\\\\#' => 'Console',
        '#(^|\\\\)Policies\\\\#' => 'Policies',
        '#(^|\\\\)Pipeline\\\\#' => 'Pipeline',
        '#(^|\\\\)Actions\\\\#' => 'Actions',
        '#(^|\\\\)Listeners\\\\#' => 'Listeners',
        '#(^|\\\\)Schema\\\\#' => 'Schema',
        '#(^|\\\\)Drivers\\\\|(Cache|Redis)PresenceStore$#' => 'Drivers',
        '#(^|\\\\)Probes\\\\#' => 'Probes',
        '#(^|\\\\)Handlers\\\\#' => 'Handlers',
        '#(^|\\\\)Repair\\\\#' => 'Repair',
    ];
    foreach ($layers as $re => $layer) {
        if (preg_match($re, $rel)) {
            if ($layer === 'Http') {
                return [null, 'Http\\'.httpSub($rel)];
            }

            return [null, $layer];
        }
    }

    return [null, 'Services'];
}

function httpSub(string $rel): string
{
    foreach (['Controllers', 'Requests', 'Resources', 'Middleware'] as $sub) {
        if (str_contains($rel, 'Http\\'.$sub.'\\') || str_ends_with(preg_replace('#\\\\[^\\\\]+$#', '', $rel), $sub)) {
            return str_contains($rel, $sub.'\\Concerns\\') ? $sub.'\\Concerns' : $sub;
        }
    }
    if (str_contains($rel, 'Http\\Contract\\')) {
        return 'Contract';
    }
    if (str_contains($rel, 'Http\\Concerns\\')) {
        return 'Concerns';
    }
    if (str_contains($rel, 'UserResolution\\')) {
        return 'Resolvers';
    }
    if (preg_match('#Controller$#', $rel)) {
        return 'Controllers';
    }
    if (preg_match('#Request$#', $rel)) {
        return 'Requests';
    }

    return 'Resources';
}

// ---- inputs -------------------------------------------------------------------------
$types = [];
foreach (array_slice(file($factsDir.'/types.tsv', FILE_IGNORE_NEW_LINES), 1) as $line) {
    $c = explode("\t", $line);
    $types[$c[1]] = ['pkg' => $c[0], 'fqcn' => $c[1], 'kind' => $c[2], 'flags' => $c[3], 'extends' => $c[4], 'exception' => $c[5]];
}
// Exposure: companion → other package references (core never imports a companion after P02),
// FQCNs named by the owning package's config/stubs (models: by any config), imports of the
// consumer reference apps (examples/**), CONSUMER_REGISTERED.
$exposed = array_fill_keys(CONSUMER_REGISTERED, true);
foreach (array_slice(file($factsDir.'/xpkg-imports.tsv', FILE_IGNORE_NEW_LINES), 1) as $line) {
    [$importer, , $fq] = explode("\t", $line);
    if ($importer !== 'core') {
        $exposed[$fq] = true;
    }
}
foreach (array_slice(file($factsDir.'/config-refs.tsv', FILE_IGNORE_NEW_LINES), 1) as $line) {
    [$file, $fq] = explode("\t", $line);
    $fq = BRIDGES[$fq] ?? $fq; // a bridge named by config/examples exposes its pilot class
    if (str_starts_with($file, 'examples/')) {
        $exposed[$fq] = true;
        continue;
    }
    // Model overrides follow their section into the owning package's config (P02.3/P02.4, D-P02-11).
    if (isset($types[$fq]) && (explode('/', $file)[1] === $types[$fq]['pkg'] || str_contains($fq, '\\Models\\'))) {
        $exposed[$fq] = true;
    }
}

$studly = static fn (string $pkg): string => str_replace(' ', '', ucwords(str_replace('-', ' ', $pkg)));
$rows = [];
$targets = [];
foreach ($types as $fqcn => $t) {
    $pkg = $t['pkg'];
    $rootNs = $pkg === 'core' ? 'Chatom\\' : 'Chatom\\'.$studly($pkg).'\\';
    $rel = substr($fqcn, strlen($rootNs));
    $short = substr($fqcn, (int) strrpos($fqcn, '\\') + 1);
    $note = '';

    if (isset(BRIDGES[$fqcn])) {
        $rows[$fqcn] = ['P03.1', 'merge', $fqcn, '@'.BRIDGES[$fqcn], $pkg, 'D21 bridge removed; references redirected to the pilot class'];
        continue;
    }

    if ($pkg === 'core') {
        $module = null;
        foreach (CORE_MODULES as $re => $m) {
            if (preg_match($re, $rel)) {
                $module = $m;
                break;
            }
        }
        if ($module === null) {
            fwrite(STDERR, "NO MODULE RULE: {$fqcn}\n");
            exit(1);
        }
        $item = 'P03.1';
    } else {
        $item = 'P03.2';
        $module = '';
        if ($pkg === 'forum') {
            $parts = explode('\\', $rel);
            foreach ($parts as $p) {
                if (in_array($p, FORUM_SUBMODULES, true) && count($parts) > 2) {
                    $module = $p;
                    break;
                }
            }
        }
    }

    if ($module === '' && ($pkg === 'core' ? ! str_contains($rel, '\\') || str_starts_with($rel, 'Facades\\') : ! str_contains($rel, '\\'))) {
        $new = $fqcn; // package-root types (providers, facade, *Config, companion root classes) stay
        if ($pkg !== 'core' && preg_match('#(Cache|Redis)PresenceStore$|^BroadcastDomainEvents$#', $rel) && ! isset($exposed[$fqcn])) {
            [, $layer] = classify($rel, $t);
            $new = $rootNs.'Internal\\'.$layer.'\\'.$short;
        }
    } elseif ($module === 'Plugins' || preg_match('#(^|\\\\)(Legacy|Testing)\\\\#', $rel)) {
        $new = $fqcn; // P02 seams (removed P04–PLAN3.P08) and test helpers keep their FQCN (D-P03-06)
    } elseif ($module === 'Internal') {
        [, $layer] = classify($rel, $t);
        $new = $rootNs.'Internal\\'.$layer.'\\'.$short;
    } else {
        [$kind, $layer] = classify($rel, $t);
        // A layer named like its module collapses (Http\Http\Controllers → Http\Controllers,
        // Schema\Internal\Schema\X → Schema\Internal\Services\X).
        if ($module !== '' && ($layer === $module || str_starts_with($layer, $module.'\\'))) {
            $layer = $layer === $module ? 'Services' : substr($layer, strlen($module) + 1);
        }
        $base = $rootNs.($module === '' ? '' : $module.'\\');
        if ($kind !== null) {
            $new = $base.$kind.'\\'.$short;
        } elseif (isset($exposed[$fqcn])) {
            $new = $layer === 'Services' ? $base.$short : $base.$layer.'\\'.$short;
            $note = 'exposed (public until P04.4 verdict)';
        } else {
            $new = $base.'Internal\\'.$layer.'\\'.$short;
        }
    }
    $action = $new === $fqcn ? 'keep' : 'move';
    if (isset(PACKAGE_RENAMES[$pkg])) {
        [$toPkg, $fromNs, $toNs] = PACKAGE_RENAMES[$pkg];
        $new = $toNs.substr($new, strlen($fromNs));
        $short = substr($new, (int) strrpos($new, '\\') + 1);
        if (isset(CLASS_RENAMES[$short])) {
            $new = substr($new, 0, (int) strrpos($new, '\\') + 1).CLASS_RENAMES[$short];
            $action = 'move+rename';
        } else {
            $action = 'move';
        }
        $pkg = $toPkg;
        $note = trim($note.' D23 voice -> voice-message');
    }
    $rows[$fqcn] = [$item, $action, $fqcn, $new, $pkg, $note];
}

// merge targets resolve through the pilot's own row
foreach ($rows as $fqcn => $r) {
    if ($r[1] === 'merge') {
        $rows[$fqcn][3] = $rows[substr($r[3], 1)][3];
    }
}
foreach ($rows as $r) {
    if ($r[1] !== 'merge') {
        if (isset($targets[$r[3]])) {
            fwrite(STDERR, "COLLISION {$r[3]} <- {$targets[$r[3]]} + {$r[2]}\n");
            exit(1);
        }
        $targets[$r[3]] = $r[2];
    }
}
ksort($rows);
$fh = fopen($outFile, 'w');
fwrite($fh, "item,action,old_fqcn,new_fqcn,new_package,note\n");
foreach ($rows as $r) {
    fputcsv($fh, $r, ',', '"', '');
}
fclose($fh);
$count = array_count_values(array_map(static fn (array $r): string => $r[0].' '.$r[1], $rows));
ksort($count);
foreach ($count as $k => $n) {
    fwrite(STDOUT, "{$k}: {$n}\n");
}
