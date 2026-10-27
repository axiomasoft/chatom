<?php

declare(strict_types=1);

require dirname(__DIR__, 3).'/vendor/autoload.php';

use Chatom\Search\Data\SearchProjectionMutation;
use Chatom\Search\Enums\ProjectionMutationKind;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Search\AtomicSearchSink;

$sink = new AtomicSearchSink($argv[1]);
$data = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
echo "ready\n";
while (! is_file($argv[3])) {
    usleep(10000);
}
$result = $sink->apply(new SearchProjectionMutation('test.search', 'race', SpaceId::from('forum'), null,
    $data['generation'], $data['revision'], ProjectionMutationKind::from($data['kind']), $data['document'], 'worker-'.$data['revision']));
echo $result->value."\n";
