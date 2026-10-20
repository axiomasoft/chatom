<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Forum\ForumPlugin;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\Plugins;
use Chatom\Poll\PollPlugin;
use Chatom\Tests\Fixtures\Plugins\GraphSnapshot;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

pest()->group('database-free');

/**
 * @param  list<class-string>  $plugins
 * @return list<list<class-string>>
 */
function pluginRegistrationPermutations(array $plugins): array
{
    if ($plugins === []) {
        return [[]];
    }
    $permutations = [];
    foreach ($plugins as $index => $plugin) {
        $remaining = $plugins;
        array_splice($remaining, $index, 1);
        foreach (pluginRegistrationPermutations($remaining) as $tail) {
            $permutations[] = [$plugin, ...$tail];
        }
    }

    return $permutations;
}

it('compiles an identical serialized graph for all 24 plugin registration orders', function (): void {
    $plugins = [BroadcastingPlugin::class, AttachmentsPlugin::class, PollPlugin::class, ForumPlugin::class];
    $orders = pluginRegistrationPermutations($plugins);
    $expected = (new PluginGraphCompiler)->compile($plugins);

    expect($orders)->toHaveCount(24)
        ->and(array_unique(array_map(serialize(...), $orders)))->toHaveCount(24);

    $previous = Container::getInstance();

    try {
        foreach ($orders as $order) {
            $application = new Application;
            foreach ($order as $plugin) {
                Plugins::add($application, $plugin);
            }
            $registered = Plugins::registered($application);
            $graph = (new PluginGraphCompiler)->compile($registered);

            expect($registered)->toBe($order)
                ->and($graph->order)->toBe(['chatom.attachments', 'chatom.broadcasting', 'chatom.forum', 'chatom.poll'])
                ->and(serialize($graph))->toBe(serialize($expected), implode(', ', $order))
                ->and(GraphSnapshot::encode($graph))->toBe(GraphSnapshot::encode($expected), implode(', ', $order));
        }
    } finally {
        Container::setInstance($previous);
    }
});
