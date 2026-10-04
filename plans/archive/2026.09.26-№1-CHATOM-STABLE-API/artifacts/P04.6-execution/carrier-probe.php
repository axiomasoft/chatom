<?php

declare(strict_types=1);

// Read-only feasibility probe: no Laravel application, database or disk writes.
require getcwd().'/vendor/autoload.php';

use Chatom\Channels\Data\ChannelView;
use Chatom\Mentions\Data\MentionView;
use Chatom\Messages\Data\MessageView;
use Chatom\Pins\Data\PinView;
use Chatom\Reactions\Data\ReactionView;
use Chatom\Reactions\Internal\Views\ReactionViewMapper;

$result = ['views' => []];
foreach ([PinView::class, MentionView::class, ReactionView::class] as $class) {
    $result['views'][$class] = array_map(
        static fn (ReflectionProperty $property): string => $property->name,
        (new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC),
    );
}

$mapper = new ReactionViewMapper;
$integerSummary = ['👍' => 1];
$arraySummary = ['👍' => ['count' => 1, 'me' => false]];
$result['reaction_summary'] = [
    'source_wire_differs' => $integerSummary !== $arraySummary,
    'mapped_views_equal' => $mapper->summary($integerSummary) == $mapper->summary($arraySummary),
    'nullable_summary_field_present' => property_exists(MessageView::class, 'reactionSummary'),
];
foreach ([MessageView::class => ['extraData'], ChannelView::class => ['settings', 'extraData']] as $class => $fields) {
    foreach ($fields as $field) {
        $result['nullable_wire_fields'][$class.'::'.$field] = (new ReflectionProperty($class, $field))->getType()?->allowsNull();
    }
}

$fixture = json_decode(file_get_contents('tests/Golden/events/reaction.added.json'), true, 512, JSON_THROW_ON_ERROR);
$result['reaction_added_golden_event_id'] = $fixture['event_id'];
$result['conclusion'] = 'P04.2 views/prescribed event payload require a design amendment to preserve existing wire.';
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
