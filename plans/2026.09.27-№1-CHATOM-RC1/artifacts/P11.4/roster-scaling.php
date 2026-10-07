<?php

declare(strict_types=1);

// Supplemental same-host H2 probe: one worker, 3 repetitions, 100 real transitions per repetition.
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
Chatom\Bench\Guard\DisposableDatabase::assertSafe(config('database.connections.'.config('database.default')));
$tier = Chatom\Bench\Dataset\Tier::from('ci');
$layout = new Chatom\Bench\Dataset\Layout($tier);
$rows = [];
foreach ([2000, 10000] as $roster) {
    for ($rep = 1; $rep <= 3; $rep++) {
        $db->beginTransaction();
        try {
            if ($roster === 10000) {
                $db->statement("INSERT INTO chatom_members (id,channel_id,user_type,user_id,channel_role,revision,joined_at,notifications,created_at,updated_at) SELECT md5('p11-roster-'||s)::uuid, ?, 'user', 'profile-roster-'||s, 'member', 1, now(), true, now(), now() FROM generate_series(1,8000) s", [$layout->channelId(Chatom\Bench\Dataset\Names::ROSTER_CHANNEL)]);
            }
            $profile = new Chatom\Bench\Direct\Profiles\JoinStorm($tier, $layout);
            $profile->boot(0, $profile->stages()[0]->withWorkers(1));
            $samples = [];
            for ($i = 0; $i < 120; $i++) {
                $start = hrtime(true);
                $profile->iteration(0);
                if ($i >= 20) {
                    $samples[] = (hrtime(true) - $start) / 1e6;
                }
            }
            sort($samples);
            $rows[] = ['roster' => $roster, 'rep' => $rep, 'ops' => count($samples), 'p50_ms' => $samples[49], 'p95_ms' => $samples[94]];
        } finally {
            $db->rollBack();
        }
    }
}
echo json_encode(['host' => Chatom\Bench\Results\Environment::collect($db, 1)['host'], 'profiler' => null, 'base_tier' => 'ci', 'supplemental_roster_cardinalities' => [2000, 10000], 'workers' => 1, 'repetitions' => $rows], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
