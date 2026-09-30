<?php

declare(strict_types=1);

// Reviewer-owned pure proof: delivered provider + projected schema converter, no application/DB.
$repo = dirname(__DIR__, 4);
require $repo.'/vendor/autoload.php';
$design = dirname(__DIR__).'/P07-design/code/packages/core/src/Schema/';
spl_autoload_register(static function (string $class) use ($design): void {
    $prefix = 'Chatom\\Schema\\';
    if (str_starts_with($class, $prefix)) {
        $file = $design.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);

$sections = new Chatom\Configuration\Internal\Services\CompiledSections([
    Chatom\Forum\Internal\Settings\ForumSettings::class => new Chatom\Forum\Internal\Settings\ForumSettings(
        'forum', null, 'forum_topic', 'owner', ['discussion'], 'discussion',
    ),
    Chatom\Configuration\Data\IdStrategySettings::class => new Chatom\Configuration\Data\IdStrategySettings('uuid7', []),
], [], []);
$space = (new Chatom\Forum\ForumSpaceProvider)->resolve($sections);
[$projected, $problems] = Chatom\Schema\Internal\Services\SchemaSpaces::from([$space], []);
if ($space->tablePrefixValue() !== null || $projected !== [] || $problems !== [
    'space [forum]: a space with its own tables needs tablePrefix(); tables() only overrides single tables',
]) {
    throw new LogicException('Unexpected live provider/projection shape.');
}
echo json_encode([
    'delivered_forum_prefix' => $space->tablePrefixValue(),
    'unconditional_P07_1_projection' => $problems,
    'boundary' => 'no application boot, DB, product edit or future product suite',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
