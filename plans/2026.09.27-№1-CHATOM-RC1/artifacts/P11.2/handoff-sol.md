# P11.2 U3 — handoff prompt for sol (baseline `ref`, reproducibility, summary, close)

You continue **P11.2** of plan `2026.09.27-№1-CHATOM-RC1` (`plan.py` = `python3 <Task package root>/scripts/plan.py`, plan changes only through it).
Units **U1** (direct harness + collector) and **U2** (k6 profiles + reader) are implemented, committed (`1974767b`) and accepted. **U3** (baseline `ci`/`ref`,
reproducibility) is yours; everything below that is not code is mechanical. Do not change code under `bench/src`, `bench/k6`, `bench/schema`
or `packages/**`; if a profile is broken, stop and log a `blocker` (see "Stop conditions").

## State when you start

- Docker stand `chatom-bench` is up (built from `1974767b`); the `ci` tier baseline is **done** and verified: `bench/baselines/ci/*.json` + `manifest.json`
  (`php8.4 bench/bin/verify-results.php bench/baselines/ci` → OK). It is committed together with P11.3 (see `git log`).
- The `ref` baseline was **started in the background** by the previous session: `bench/results/baseline-ref/` fills with `<profile>.json` as each profile ends,
  log `bench/results/baseline-ref.log` (the line `BASELINE-REF-EXIT=<n>` marks the end; check `grep -E '^==|ERROR|EXIT' bench/results/baseline-ref.log | tail`).
  Expect 4–5 hours; do not start another run while it is alive (`pgrep -fa "make -C bench baseline"`), the stand is single-tenant.
- Docker needs `sg docker` and a clean `DOCKER_CONFIG` on this host (`~/.docker/config.json` names a missing credential helper): run every docker/make command as
  `DOCKER_CONFIG=<dir with {}> DOCKER_CONTEXT=default sg docker -c "<command>"`; do not edit `~/.docker`.
- PHP tools: `php8.4` (the default `php` is 8.3). Pint may be called bare.

## Steps

1. **Wait for `BASELINE-REF-EXIT=0`.** If it ends non-zero or a profile is missing, run just that profile again:
   `make -C bench direct|run PROFILE=<id> TIER=ref OUT=baseline-ref` (`direct` for `D-*`, `run` for `H-*`; HTTP profiles need `RATE_SCALE=0.1`, as the baseline target passes it).
   A profile that stays `"stable": false` after 5 repetitions is **kept as is** (never rerun to get a nicer number).
2. **Assemble `ref`:** `mkdir -p bench/baselines/ref && cp bench/results/baseline-ref/*.json bench/baselines/ref/ && php8.4 bench/bin/baseline-manifest.php bench/baselines/ref && php8.4 bench/bin/verify-results.php bench/baselines/ref` → must print `OK`.
   (`verify-results` fails on: fewer than 3 repetitions, error rate above 1%, a profiler attached, results at different commits, a missing profile.)
3. **Reproducibility (V4):** re-run the two gate profiles on `ref` into `repro`, then compare with the baseline:
   ```bash
   make -C bench run    PROFILE=H-SEND-MANY TIER=ref REPS=3 RATE_SCALE=0.1 OUT=repro
   make -C bench direct PROFILE=D-HOT-SEND  TIER=ref REPS=3 OUT=repro
   php8.4 bench/bin/compare.php --gate=repro --base=bench/baselines/ref/H-SEND-MANY.json --head=bench/results/repro/H-SEND-MANY.json
   php8.4 bench/bin/compare.php --gate=repro --base=bench/baselines/ref/D-HOT-SEND.json  --head=bench/results/repro/D-HOT-SEND.json
   ```
   Both must exit 0 (|Δ median p95| ≤ 15%). If one fails, run it once more; a second failure → blocker (do not widen the gate, do not change the profile).
4. **Summary:** `php8.4 bench/bin/baseline-summary.php bench/baselines/ci bench/baselines/ref > plans/2026.09.27-№1-CHATOM-RC1/artifacts/P11.2/baseline-summary.md`, then add a short
   "Observations for P11.4 (no verdicts)" section at the top. Seed it from the notes already in the plan log (`plan.py events` for P11.2/P11.1, type `note`/`deviation`) and from the `ref` numbers:
   hot channel throughput ceiling, reaction-storm / poll-vote lock waits (`lock_wait.max_waiting`), unread growth with backlog (`D-UNREAD` per reader), join-storm roster cost,
   relay drain rate by process count, definitions load cached vs uncached, `D-SWEEP` pending rows, the saturation point of the HTTP app. State facts and numbers only.
5. **Checks to record (run once each):**
   - V1 `php8.4 vendor/bin/pest tests/Unit/Bench tests/Integration/Bench`
   - V2 `bash -c 'source scripts/db-test-env.sh && trap db_cleanup EXIT && db_setup && db_use pgsql && PHP84 php vendor/bin/pest tests/Integration/Bench'` (via `sg docker`, see above)
   - V3 `php8.4 bench/bin/verify-results.php bench/baselines/ci && php8.4 bench/bin/verify-results.php bench/baselines/ref`
   - V4 the two `compare.php` commands of step 3
   - V5 `vendor/bin/pint --test bench tests/Unit/Bench tests/Integration/Bench && php8.4 vendor/bin/phpstan analyse --memory-limit=1G && php8.4 vendor/bin/rector process --dry-run`
6. **Close the unit and the item:**
   ```bash
   plan.py unit <plan> P11.2 U3 return --changed bench/baselines --notes "ref baseline, repro, summary"
   plan.py unit <plan> P11.2 U3 accept --notes "V3 V4 V5 green"
   plan.py finish <plan> P11.2 --status done_with_deviations --check V1=0 --check V2=0 --check V3=0 --check V4=0 --check V5=0 \
     --deviation "<copy the P11.2 deviation event: HTTP rates scaled x0.1 (RATE_SCALE), H-LARGE-DOC byte-limited, endpoints seeded inactive, schema v1 optional fields; add anything new>" \
     --notes "ci + ref baselines, repro gate green; findings in artifacts/P11.2/baseline-summary.md"
   ```
   (U1 and U2 are already accepted; if `finish` still refuses, `plan.py unit <plan> P11.2 next` shows what is open.)
7. **Commit** (one scoped commit): `bench/baselines/ref/**`, the plan files `plan.py` changed for P11.2, `artifacts/P11.2/**`. Message: `feat(bench): add P11.2 ref baseline and reproducibility proof`, ending with the attribution line from the session reminder.
   Leave unrelated dirty files (the P11 design material under `plans/`, owner's) alone.
8. Final report: the exact `plan.py next <plan>` line, the stable/unstable profile list, repro deltas.

## Stop conditions (log `plan.py log <plan> P11.2 --type blocker --summary "…"` and stop)

- Docker or the stand is unreachable, or a container is `OOMKilled`/restarting (`docker inspect` → `OOMKilled`).
- A profile fails twice on its own (not on stability): attach the tail of `bench/results/raw/<run>/rep1/stage0/errors.log` (direct) or the k6 output (HTTP).
- `verify-results` reports errors above 1% for a profile: that is a finding, not something to re-roll.
- The repro gate fails twice.

## Do not

- Re-run a profile to improve a number; hand-edit any result JSON; lower `RATE_SCALE`/windows for `ref`; run Excimer (`BENCH_PROFILE`) during baselines;
  start P11.4/P11.5 work; touch `packages/**`, `docs/**`, `.github/**`.
