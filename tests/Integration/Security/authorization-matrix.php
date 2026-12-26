<?php

declare(strict_types=1);

/**
 * Add every compiled operation and every new mutating Chatom route here, with
 * all eight roles, valid request data, and the channel type's declared policy.
 * PHP/HTTP share rows; realtime and workers have their own applicable contracts.
 * Expectations never come from the observed response. Scenario rows explicitly
 * exercise creator grants and actor identity when existing-channel roles do not apply.
 */
$roles = ['outsider', 'guest', 'member', 'muted', 'removed', 'moderator', 'owner', 'other_space'];
$policy = static fn (array $allowed, string $code = 'action_not_allowed'): array => array_combine(
    $roles, array_map(static fn (string $role): string => in_array($role, $allowed, true) ? 'allow' : 'deny:'.$code, $roles),
);
$active = ['guest', 'member', 'muted', 'moderator', 'owner'];
$writers = ['guest', 'member', 'moderator', 'owner'];
$row = static fn (string $op, array $expect, string $why, array $routes = [], string $space = 'default', array $extra = []): array => [
    'op' => $op, 'entries' => $routes === [] ? ['php'] : ['php', 'http'], 'routes' => $routes,
    'expect' => $expect, 'why' => $why, 'space' => $space, ...$extra,
];
$rows = [];
$rows[] = $row('channel.create', $policy($roles), 'No existing channel: authenticated creator is seated as owner.', ['channels.store']);
$rows[] = $row('channel.create', $policy([], 'action_not_allowed'), 'Forum space scenario: creator role guest lacks CreateTopic for direct channel creation.', ['channels.store'], 'forum', ['scenario' => 'creator-denied']);
$rows[] = $row('channel.open-direct', $policy($roles), 'No existing channel: opening a direct channel seats both actors.');
foreach (['update' => 'channels.update', 'archive' => 'channels.archive', 'unarchive' => 'channels.unarchive', 'delete' => 'channels.destroy'] as $verb => $route) {
    $rows[] = $row('channel.'.$verb, $policy(['owner']), 'Messaging UpdateChannel grant, including archive/delete.', [$route]);
}
foreach (['add' => ['channels.members.store'], 'remove' => ['channels.members.destroy'], 'change-role' => [], 'mute' => [], 'unmute' => []] as $verb => $routes) {
    $rows[] = $row('member.'.$verb, $policy(in_array($verb, ['add', 'change-role'], true) ? ['owner'] : ['moderator', 'owner']), 'Changes another actor: AddMembers, RemoveMembers or MuteMembers grants.', $routes);
}
$send = $policy($writers, 'not_a_member');
$send['muted'] = 'deny:message_rejected';
$rows[] = $row('message.send', $send, 'Messaging SendMessage grant; mute rejects even an active member.', ['messages.store']);
$rows[] = $row('message.edit', $policy(['member', 'moderator', 'owner']), 'Actor owns the message and needs EditOwnMessage.', ['messages.update']);
$rows[] = $row('message.delete', $policy(['member', 'moderator', 'owner']), 'Actor owns the message and needs DeleteOwnMessage.', ['messages.destroy']);
$rows[] = $row('node.act', $policy($writers), 'Real first-party poll vote requires InteractWithExtension.', ['nodes.actions']);
$rows[] = $row('node.act', $policy($writers), 'Receipt replay rechecks the current InteractWithExtension grant without another vote.', ['nodes.actions.replay'], extra: ['scenario' => 'replay', 'entries' => ['http'], 'readonly' => true]);
foreach (['add' => 'pins.store', 'remove' => 'pins.destroy'] as $verb => $route) {
    $expect = $policy(['moderator', 'owner']);
    foreach (['outsider', 'removed', 'other_space'] as $role) {
        $expect[$role] = 'deny:not_a_member';
    }
    $rows[] = $row('pin.'.$verb, $expect, 'PinMessage grant and active membership.', [$route]);
}
foreach (['add' => 'reactions.store', 'remove' => 'reactions.destroy'] as $verb => $route) {
    $rows[] = $row('reaction.'.$verb, $policy($writers, 'reaction_not_allowed'), 'Reactions enabled plus AddReaction grant, not muted.', [$route]);
}
$read = $policy($active, 'not_a_member');
foreach (['outsider', 'removed', 'other_space'] as $role) {
    $read[$role] = ['php' => 'allow', 'http' => 'deny:not_a_member'];
}
$rows[] = $row('read.mark', $read, 'No authorize stage: PHP returns unchanged for absent locked reader; HTTP rejects before entry. Active membership may advance watermark.', ['reads.store'], extra: ['authorize' => false, 'unchanged_roles' => ['php' => ['outsider', 'removed', 'other_space']]]);
$rows[] = $row('forum.create-topic', $policy($roles), 'No existing channel: CreateTopic checks the configured creator role, default member.', ['forum.topics.store'], 'forum');
$rows[] = $row('forum.create-topic', $policy([], 'action_not_allowed'), 'Explicit deployment scenario: creator role guest lacks CreateTopic.', ['forum.topics.store'], 'forum', ['scenario' => 'creator-denied']);
$rows[] = $row('forum.accept-answer', $policy(['member', 'moderator', 'owner']), 'Forum AcceptAnswer grant and membership, not muted.', ['forum.topics.accept'], 'forum');
$rows[] = $row('forum.cast-vote', $policy(['member', 'moderator', 'owner']), 'Forum InteractWithExtension grant; guest only has reactions.', ['forum.messages.vote'], 'forum');
$rows[] = $row('forum.flag-post', $policy($active), 'Flagging needs active membership, including muted members.', ['forum.messages.flag'], 'forum');
foreach (['hide-post' => 'forum.messages.hide', 'restore-post' => 'forum.messages.restore', 'resolve-flag' => 'forum.flags.resolve'] as $verb => $route) {
    $rows[] = $row('forum.'.$verb, $policy(['moderator', 'owner']), 'Forum DeleteAnyMessage grant, not muted.', [$route], 'forum');
}
$rows[] = $row('forum.mark-read', $policy($active), 'Forum read watermark belongs to an active member.', ['forum.topics.read'], 'forum');
$subscriptions = $policy($active, 'validation_failed');
foreach (['outsider', 'removed', 'other_space'] as $role) {
    $subscriptions[$role] = ['php' => 'deny:validation_failed', 'http' => 'deny:validation_failed'];
}
$rows[] = $row('forum.set-subscription', $subscriptions, 'Topic subscriptions need membership: PHP ValidationException, HTTP 422 Problem Details with the same validation_failed code.', ['forum.subscriptions.store', 'forum.subscriptions.update'], 'forum');
$rows[] = $row('forum.delete-subscription', $policy($roles), 'May delete own subscription after leaving the topic.', ['forum.subscriptions.destroy'], 'forum');
$rows[] = $row('forum.delete-subscription', $policy([]), 'Operation actor must equal subscriber even for owner/moderator.', [], 'forum', ['scenario' => 'foreign-subscriber']);
$rows[] = $row('attachments.upload', $policy($writers), 'SendMessage before staging/bytes (default messaging grants guest SendMessage).', ['channels.attachments'], extra: ['kind' => 'extra']);
foreach (['typing.start', 'typing.stop', 'presence.online', 'channels.search'] as $route) {
    $rows[] = $row($route, $policy($active, 'not_a_member'), 'View-only channel route: active member, including muted.', [$route], extra: ['kind' => 'extra', 'entries' => ['http']]);
}
$rows[] = $row('messages.show', $policy($active, 'not_a_member'), 'View-only message read: active member of the message channel, including muted; same read authorization as history.', ['messages.show'], extra: ['kind' => 'extra', 'entries' => ['http']]);
$rows[] = $row('presence.heartbeat', $policy($roles), 'Authenticated actor heartbeat has no channel target.', ['presence.heartbeat'], extra: ['kind' => 'extra', 'entries' => ['http']]);
$rows[] = $row('realtime.channel', $policy($active, 'not_a_member'), 'Host callback contract: membership grants channel subscription; mute affects can(SendMessage), not membership.', extra: ['kind' => 'extra', 'entries' => ['realtime']]);
$rows[] = $row('worker.scope', $policy($active, 'not_a_member'), 'Worker restores scalar scope and rechecks current membership.', extra: ['kind' => 'extra', 'entries' => ['job'], 'readonly' => true]);
$rows[] = $row('worker.agent', $send, 'Queued agent reply checks current SendMessage membership/grant at execution; handler is a trusted host callback.', extra: ['kind' => 'extra', 'entries' => ['job']]);
$rows[] = $row('webhooks.assign-egress-profile', $policy(['owner'], 'authorization_denied'), 'Channel role grants no operator ability; test Gate explicitly grants only designated owner identity.', extra: ['kind' => 'extra']);

// Visibility before ability: over HTTP an actor who may not see the target channel — no seat, a left seat, or a
// seat only in another space — gets the 404 of a missing resource; a visible channel whose action it lacks keeps 403.
// The PHP entry points keep their domain exceptions. Routes without a channel target keep their own expectations.
$messageAddressed = ['messages.update', 'messages.destroy', 'messages.show', 'reactions.store', 'reactions.destroy', 'pins.store', 'pins.destroy', 'nodes.actions', 'nodes.actions.replay',
    'forum.messages.vote', 'forum.messages.flag', 'forum.messages.hide', 'forum.messages.restore', 'forum.flags.resolve'];
$untargeted = ['channels.store', 'forum.topics.store', 'presence.heartbeat', 'forum.subscriptions.store', 'forum.subscriptions.update', 'forum.subscriptions.destroy'];

foreach ($rows as $index => $current) {
    $routes = array_values(array_diff($current['routes'], $untargeted));

    if ($routes === [] || ! in_array('http', $current['entries'], true) || in_array($current['scenario'] ?? null, ['creator-denied'], true)) {
        continue;
    }

    $code = in_array($routes[0], $messageAddressed, true) ? 'message_not_found' : 'channel_not_found';

    foreach (['outsider', 'removed', 'other_space'] as $role) {
        $value = $current['expect'][$role];
        $rows[$index]['expect'][$role] = [
            'php' => is_array($value) ? $value['php'] : $value,
            'http' => 'deny:'.$code,
        ];
    }

    // The restore fixture's post is hidden: over HTTP only a moderator of its channel sees it, any other seat gets the
    // 404 of a missing post.
    if ($current['op'] === 'forum.restore-post') {
        foreach (['guest', 'member', 'muted'] as $role) {
            $rows[$index]['expect'][$role] = ['php' => $current['expect'][$role], 'http' => 'deny:message_not_found'];
        }
    }
}

return $rows;
