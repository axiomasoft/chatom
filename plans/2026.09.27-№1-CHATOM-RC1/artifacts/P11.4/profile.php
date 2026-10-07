<?php

declare(strict_types=1);

// Run only in the disposable compose app, separately from timed measurements:
// BENCH_PROFILE=1 php profile.php D-BOOT|D-REACTION-STORM|D-POLL-VOTE|H-LARGE-DOC wall|cpu
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (getenv('BENCH_PROFILE') !== '1' || ! extension_loaded('excimer')) {
    throw new RuntimeException('Profiling requires BENCH_PROFILE=1 and Excimer.');
}
Chatom\Bench\Guard\DisposableDatabase::assertSafe(config('database.connections.'.config('database.default')));
$id = $argv[1];
$mode = $argv[2] ?? 'wall';
$db = Illuminate\Support\Facades\DB::connection();
if ($id === 'D-REACTION-STORM') {
    $db->beginTransaction();
    $storm = (new Chatom\Bench\Dataset\Layout(Chatom\Bench\Dataset\Tier::from('ci')))->stormMessageId();
    $db->statement("INSERT INTO chatom_reactions (id,message_id,user_type,user_id,emoji,created_at) SELECT md5('p11-profile-'||s)::uuid, ?, 'user', 'profile-'||s, '👍', now() FROM generate_series(1,95000) s", [$storm]);
    $summary = app(Chatom\Reactions\Internal\Contracts\ReactionRepository::class)->summaryFor($storm);
    Chatom\Messages\Models\Message::query()->whereKey($storm)->update(['reaction_summary' => $summary]);
}
$tier = Chatom\Bench\Dataset\Tier::from('ci');
$layout = new Chatom\Bench\Dataset\Layout($tier);
$profiler = new ExcimerProfiler;
$profiler->setPeriod(0.001);
$profiler->setEventType($mode === 'cpu' ? EXCIMER_CPU : EXCIMER_REAL);
$out = '/repo/bench/results/P11.4-profiles';
if (! is_dir($out)) {
    mkdir($out, 0777, true);
}
if ($id === 'H-LARGE-DOC') {
    $chain = ['type' => 'text', 'text' => 'deep'];
    for ($i = 0; $i < 60; $i++) {
        $chain = ['type' => 'link', 'attrs' => ['href' => 'https://example.test/'], 'content' => [$chain]];
    }
    $content = [['type' => 'paragraph', 'content' => [$chain]]];
    while (strlen(json_encode($content)) < 62000) {
        $content[] = ['type' => 'paragraph', 'content' => array_fill(0, 40, ['type' => 'text', 'text' => 'x'])];
    }
    $inputs = json_decode(file_get_contents('/repo/bench/results/inputs-ci.json'), true, flags: JSON_THROW_ON_ERROR);
    $channel = ['id' => $inputs['channels'][4], 'sender' => $inputs['senders'][4]];
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $profiler->start();
    for ($i = 0; $i < 8; $i++) {
        $request = Illuminate\Http\Request::create('/api/v1/chatom/channels/'.$channel['id'].'/messages', 'POST', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_BENCH_ACTOR' => $channel['sender'],
        ], content: json_encode(['content' => ['type' => 'doc', 'content' => $content], 'client_message_id' => 'profile-'.bin2hex(random_bytes(8))]));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        if ($response->getStatusCode() !== 201) {
            throw new RuntimeException($response->getContent());
        }
    }
} else {
    $profile = Chatom\Bench\Direct\ProfileCatalog::load()->make($id, $tier, $layout);
    $stage = $profile->stages()[0]->withWorkers(1);
    $profile->prepare($stage);
    $profile->boot(0, $stage);
    $profiler->start();
    for ($i = 0; $i < ($id === 'D-BOOT' ? 300 : 100); $i++) {
        $profile->iteration(0);
    }
}
$profiler->stop();
$log = $profiler->getLog();
file_put_contents($out.'/'.$id.'-'.$mode.'.speedscope.json', json_encode($log->getSpeedscopeData(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
file_put_contents($out.'/'.$id.'-'.$mode.'.functions.json', json_encode($log->aggregateByFunction(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
if (isset($profile, $stage)) {
    $profile->finish($stage);
}
if ($db->transactionLevel() > 0) { $db->rollBack(); }
echo $id.' '.$mode.' samples='.$log->getEventCount().PHP_EOL;
