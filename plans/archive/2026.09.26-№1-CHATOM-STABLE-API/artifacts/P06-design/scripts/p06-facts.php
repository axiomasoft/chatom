<?php

// P06 repository facts. Design time: scans the pre-P02 tree and projects each file onto its final FQCN
// (artifacts/P04-design/facts/inventory-final.tsv). Execution time (after P05): --tree=final scans the
// real tree, where the file already has its final name.
//
//   php plans/…/artifacts/P06-design/scripts/p06-facts.php [--tree=final] [--out=DIR]
//
// Writes tx-sites.tsv, outbox-sites.tsv, event-sites.tsv, send-pipes.tsv and prints a JSON summary.

declare(strict_types=1);

$root = getcwd();
$opts = getopt('', ['tree::', 'out::']);
$final = ($opts['tree'] ?? '') === 'final';
$out = $opts['out'] ?? __DIR__.'/../facts';
@mkdir($out, 0777, true);

$inventory = [];
$inv = __DIR__.'/../../P04-design/facts/inventory-final.tsv';
foreach (array_slice(file($inv, FILE_IGNORE_NEW_LINES), 1) as $row) {
    $c = explode("\t", $row);
    $inventory[$c[7]] = $c[0];
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/packages', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = substr($f->getPathname(), strlen($root) + 1);
    if (str_ends_with($p, '.php') && preg_match('#^packages/[^/]+/src/#', $p) === 1) {
        $files[] = $p;
    }
}
sort($files);

// Operation id of a service method (pre-P02 class short name + method). Only mutating commands.
const OPERATIONS = [
    'MessageService::send' => 'message.send', 'MessageService::edit' => 'message.edit', 'MessageService::delete' => 'message.delete',
    'ReactionService::add' => 'reaction.add', 'ReactionService::remove' => 'reaction.remove',
    'PinService::pin' => 'pin.add', 'PinService::unpin' => 'pin.remove',
    'ExtensionActionService::act' => 'node.act', 'ExtensionActionService::apply' => 'node.act',
    'ChannelService::create' => 'channel.create', 'ChannelService::direct' => 'channel.open-direct',
    'ChannelService::update' => 'channel.update', 'ChannelService::archive' => 'channel.archive',
    'ChannelService::unarchive' => 'channel.unarchive', 'ChannelService::delete' => 'channel.delete',
    'ChannelService::channelMutation' => 'channel.update|archive|unarchive|delete',
    'ChannelService::addMember' => 'member.add', 'ChannelService::removeMember' => 'member.remove',
    'ChannelService::updateRole' => 'member.change-role', 'ChannelService::mute' => 'member.mute|unmute',
    'ChannelService::stageMembership' => 'member.*', 'ReadReceiptService::markRead' => 'read.mark',
];

const FINAL_STAGE_OPERATIONS = [
    'PersistMessage' => 'message.send', 'PersistMessageEdit' => 'message.edit', 'PersistMessageDelete' => 'message.delete',
    'PersistReactionAdd' => 'reaction.add', 'PersistReactionRemove' => 'reaction.remove',
    'PersistPin' => 'pin.add', 'PersistUnpin' => 'pin.remove', 'ApplyNodeAction' => 'node.act',
    'ChannelCreation' => 'channel.create|channel.open-direct',
    'ChannelMutations' => 'channel.update|channel.archive|channel.unarchive|channel.delete',
    'MembershipMutations' => 'member.add|member.remove|member.change-role|member.mute|member.unmute',
    'AdvanceReadWatermark' => 'read.mark',
];

$tx = $outbox = $events = [];
foreach ($files as $path) {
    $lines = file($root.'/'.$path, FILE_IGNORE_NEW_LINES);
    $class = pathinfo($path, PATHINFO_FILENAME);
    $finalName = $final ? '(tree=final)' : ($inventory[$path] ?? '?');
    $package = explode('/', $path)[1];
    $method = '-';
    foreach ($lines as $i => $line) {
        if (preg_match('/function\s+(\w+)\s*\(/', $line, $m) === 1) {
            $method = $m[1];
        }
        $n = $i + 1;
        $op = $final ? (FINAL_STAGE_OPERATIONS[$class] ?? '-') : (OPERATIONS["{$class}::{$method}"] ?? '-');
        if (preg_match_all('/(?:PanelTransaction|SpaceTransaction)::(\w+)/', $line, $mm) > 0) {
            foreach ($mm[1] as $call) {
                $tx[] = [$path, $n, $package, $finalName, $method, "static:{$call}", $op, txItem($package, $call, $op)];
            }
        }
        if (preg_match('/->transaction\(|DB::connection\([^)]*\)->transaction|->afterCommit\(|\bSAVEPOINT\b/', $line) === 1 && ! str_contains($line, 'PanelTransaction::')) {
            $kind = str_contains($line, 'SAVEPOINT') ? 'raw-savepoint' : (str_contains($line, 'afterCommit') ? 'afterCommit' : 'transaction');
            $tx[] = [$path, $n, $package, $finalName, $method, $kind, $op, $kind === 'raw-savepoint' ? 'P06.2' : txItem($package, $kind, $op)];
        }
        if (preg_match('/event:\s*WebhookEvent::(\w+)/', $line, $m) === 1) {
            $outbox[] = [$path, $n, $package, $finalName, $method, $m[1], $op];
        }
        $codeLine = ltrim($line);
        if ($final && ! str_starts_with($codeLine, '*') && ! str_starts_with($codeLine, '//') && str_contains($line, 'OutboxIntents::of($context)->add(')) {
            $source = implode(' ', array_slice($lines, $i, 12));
            preg_match('/event:\s*OutboxEvent::(\w+)/', $source, $matches);
            $outbox[] = [$path, $n, $package, $finalName, $method, $matches[1] ?? 'dynamic', $op];
        }
        if (preg_match('/->dispatch\(new\s+(\w+)\(/', $line, $m) === 1) {
            $events[] = [$path, $n, $package, $finalName, $method, $m[1], $op];
        }
        if ($final && ! str_starts_with($codeLine, '*') && ! str_starts_with($codeLine, '//') && str_contains($line, 'PendingEvents::of($context)->add(')) {
            preg_match('/fn\s*\([^)]*\)\s*:\s*([\w|]+)/', $line, $matches);
            $events[] = [$path, $n, $package, $finalName, $method, $matches[1] ?? 'dynamic', $op];
        }
    }
}

function txItem(string $package, string $call, string $op): string
{
    if ($op !== '-') {
        return $op === 'message.send' ? 'P06.3' : 'P06.4';
    }

    return match ($call) {
        'connection', 'schema', 'assertDeclared', 'assertSame' => 'P06.2',
        default => 'P06.2',
    };
}

// Send pipes → stages (normative mapping; research/P06-design.md §3.4).
$pipes = [
    ['ValidateContent', 'core', 'core.resolve-document + core.validate-content', 'prepare + validate', 'P06.3'],
    ['NormalizeContent', 'core', 'core.validate-length', 'validate', 'P06.3'],
    ['ParseMentions', 'core', 'core.parse-mentions', 'validate', 'P06.3'],
    ['AuthorizeSender', 'core', 'core.authorize-sender + core.reauthorize-sender', 'authorize + reauthorize', 'P06.3'],
    ['ValidateAttachments', 'attachments', 'attachments.validate', 'validate', 'P06.3'],
    ['ApplyContentFilters', 'core', 'core.content-filters', 'validate', 'P06.3'],
    ['EnforceRateLimit', 'core', 'core.rate-limit (terminal)', 'validate', 'P06.3'],
    ['(lockChannelForSend in SendMessagePipeline)', 'core', 'core.lock-channel', 'lock', 'P06.3'],
    ['PersistMessage', 'core', 'core.persist-message', 'persist', 'P06.3'],
    ['PersistMentions', 'core', 'core.persist-mentions', 'project', 'P06.3'],
    ['PersistAttachments', 'attachments', 'attachments.persist', 'project', 'P06.3'],
    ['AttachExtensions', 'core', 'core.attach-nodes', 'project', 'P06.3'],
    ['TriggerWebhooks / RecordOutboxEvent', 'core', 'core.record-outbox', 'record', 'P06.3'],
    ['(MessageSent dispatch in MessageService)', 'core', 'core.dispatch-events', 'after_commit', 'P06.3'],
    ['BroadcastMessage', 'broadcasting', 'broadcasting.publish', 'after_commit', 'P06.5'],
    ['NotifyOfflineMembers', 'core', 'core.notify-offline', 'after_commit', 'P06.5'],
    ['ContentLimitsPipe (forum_topic extra_pipes)', 'forum', 'forum.content-limits', 'validate', 'P06.3'],
];

$write = static function (string $name, array $header, array $rows) use ($out): void {
    $fh = fopen("{$out}/{$name}", 'w');
    fwrite($fh, implode("\t", $header)."\n");
    foreach ($rows as $r) {
        fwrite($fh, implode("\t", $r)."\n");
    }
    fclose($fh);
};
$write('tx-sites.tsv', ['file', 'line', 'package', 'final_fqcn', 'method', 'kind', 'operation', 'item'], $tx);
$write('outbox-sites.tsv', ['file', 'line', 'package', 'final_fqcn', 'method', 'webhook_event', 'operation'], $outbox);
$write('event-sites.tsv', ['file', 'line', 'package', 'final_fqcn', 'method', 'event', 'operation'], $events);
$write('send-pipes.tsv', ['pipe', 'target_package', 'stage', 'phase', 'item'], $pipes);

$count = static function (array $rows, int $col): array {
    $c = [];
    foreach ($rows as $r) {
        $c[$r[$col]] = ($c[$r[$col]] ?? 0) + 1;
    }
    ksort($c);

    return $c;
};
echo json_encode([
    'tree' => $final ? 'final' : 'pre-P02 (projected)',
    'tx_sites' => count($tx),
    'tx_by_kind' => $count($tx, 5),
    'tx_by_item' => $count($tx, 7),
    'tx_by_package' => $count($tx, 2),
    'outbox_sites' => count($outbox),
    'outbox_by_operation' => $count($outbox, 6),
    'event_sites' => count($events),
    'events_by_operation' => $count($events, 6),
    'send_pipes' => count($pipes),
    'unprojected_files' => $final ? 0 : count(array_filter($tx, static fn (array $r): bool => $r[3] === '?')),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
