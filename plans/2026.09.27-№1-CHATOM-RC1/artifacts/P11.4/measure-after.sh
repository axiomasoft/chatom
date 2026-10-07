#!/usr/bin/env bash
set -euo pipefail
art='plans/2026.09.27-№1-CHATOM-RC1/artifacts/P11.4'
docker compose -f bench/compose.yaml exec -T pg psql -U bench -d chatom_bench -c 'EXPLAIN SELECT * FROM chatom_messages WHERE channel_id = (SELECT id FROM chatom_channels LIMIT 1) ORDER BY position DESC LIMIT 50' > "$art/checks/history-explain.log"
docker compose -f bench/compose.yaml exec -T pg psql -U bench -d chatom_bench -c 'DROP INDEX chatom_messages_channel_created_at_idx'
trap 'docker compose -f bench/compose.yaml exec -T pg psql -U bench -d chatom_bench -c "CREATE INDEX IF NOT EXISTS chatom_messages_channel_created_at_idx ON chatom_messages(channel_id,created_at)"' EXIT
docker compose -f bench/compose.yaml exec -T app php artisan bench:direct D-SEND-MANY --tier=ci --reps=3 --warmup=1 --duration=5 --out=P11.4-without-time-index > "$art/checks/without-time-index.log"
docker compose -f bench/compose.yaml exec -T pg psql -U bench -d chatom_bench -c 'CREATE INDEX chatom_messages_channel_created_at_idx ON chatom_messages(channel_id,created_at)'
trap - EXIT
docker compose -f bench/compose.yaml cp packages/core/src/Channels/Internal/Persistence/EloquentChannelRepository.php app:/repo/packages/core/src/Channels/Internal/Persistence/EloquentChannelRepository.php
docker compose -f bench/compose.yaml cp packages/core/src/Reactions/Internal/Persistence/EloquentReactionRepository.php app:/repo/packages/core/src/Reactions/Internal/Persistence/EloquentReactionRepository.php
for p in D-UNREAD D-REACTION-STORM; do
 docker compose -f bench/compose.yaml exec -T -e BENCH_COMMIT=be3ca2c3204c7636595ce88438a829a6f0c620fc -e BENCH_DIRTY=1 app php artisan bench:direct "$p" --tier=ci --reps=3 --warmup=1 --duration=5 --out=P11.4-after > "$art/checks/after-$p.log"
done
