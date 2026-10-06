# P11.2 U3 — handoff prompt for sol (baseline `ref`, reproducibility, summary, close)

## STATE UPDATE 2026-10-06 (read before everything below)

The `ref` run on the reference host finished (`bench/results/ref-final.status` = DONE, 22 profiles, pinned `6a95240c`, D-*/H-SEND-MANY/D-BOOT/D-SWEEP at `c078839f`; the manifest lists both commits).
Assembled copy: `bench/baselines/ref/` on that host (untracked, **not acceptable yet**): `verify-results` reports 6 problems, all in two profiles:

- **H-HOT-SEND** (closed ladder 100/500/1000 VUs on the hot channel): ~90–100% k6 timeouts (60 s) at every level; abandoned requests keep running server-side. Owner decision needed: lower the ladder (e.g. 100/200/400) or accept it as a documented ceiling profile without the 1% rule. Do not decide alone.
- **H-HISTORY** (open 30 req/s at `RATE_SCALE=0.1`): 100% timeouts in two independent runs, the second on a quiet stand. Sequential requests are 70–120 ms; 16 parallel requests all hang >60 s; PG shows ~30 active CPU-bound `chatom_messages` history statements while `EXPLAIN ANALYZE` of the same shape is 3 ms. A product/stand finding for P11.4, not a stand-queue artefact. Owner decision: lower this profile's rate/VU model or record it as a ceiling finding.

Everything else is valid (the four profiles that first failed behind H-HOT-SEND were rerun and have 0 errors). Do not rerun anything to improve numbers; the owner's budget of extra runs on the previous machine is used up.
The new session on the other machine: get the owner's decision first, then follow the steps below; raw/summary files for `ref` stay on the reference host (`bench/results/baseline-ref/*.json`, 22 files).


You continue **P11.2** of plan `2026.09.27-№1-CHATOM-RC1` (`plan.py` = `python3 <Task package root>/scripts/plan.py`, plan changes only through it).
Units **U1** (direct harness + collector) and **U2** (k6 profiles + reader) are implemented, committed (`1974767b`) and accepted. **U3** (baseline `ci`/`ref`,
reproducibility) is yours; everything below that is not code is mechanical. Do not change code under `bench/src`, `bench/k6`, `bench/schema`
or `packages/**`; if a profile is broken, stop and log a `blocker` (see "Stop conditions").

## Where things run (read first)

The `ref` tier is tied to the **reference host** (D26 §8: 32 vCPU Xeon E5-2683 v4, 31 GiB; recorded in every result). The `ref` baseline was started on the owner's
machine `vostrikov` (that host), in the background, and its raw output lives only there (`bench/results/` is git-ignored). Two ways to finish, the owner picks:

- **A (default): results come from the reference host.** When `bench/results/baseline-ref.log` there ends with `BASELINE-REF-EXIT=0`, copy the **summaries only** to your machine:
  `scp -r vostrikov-host:<repo>/bench/results/baseline-ref/ bench/results/baseline-ref/` (22 JSON files, a few hundred KB; leave `bench/results/raw/` behind). Then do steps 2–8 below on
  your machine; step 3 (repro) needs a live stand on the reference host, so ask the owner to run the two repro commands there and copy `bench/results/repro/*.json` over, or run them over ssh.
- **B: re-run everything on your own machine.** Only if the owner says so: `compare.php`/`verify-results` do not check the host, but the manifest then records a different host class and
  the numbers are **not comparable** with the `ci` baseline taken on the reference host. Log that as a `deviation` and say it in the final report.

Your machine needs Docker Engine + compose v2 (user in the `docker` group), PHP 8.4 with `pcntl` and `pdo_pgsql`, Composer, Python 3, `make`. First run: `composer install`,
`make -C bench up` (builds the stand image, ~2–3 minutes).

The `ref` run on the owner's machine is **pinned to commit `c078839f56cb5ed83fc049d170f6175a06607e6c`** (`make … BENCH_COMMIT=<sha> BENCH_DIRTY=0`), so later plan-only commits do not split the
baseline across commits; its driver script is `bench/results/run-baseline-ref.sh` there (git-ignored). On your machine pin the same way if you run anything for the baseline
(`make -C bench baseline TIER=ref REPS=3 BENCH_COMMIT=$(git rev-parse HEAD) BENCH_DIRTY=0` after checking `git status` is clean outside `plans/`).

## Sync and sanity (any machine)

```bash
git pull --ff-only origin main            # brings plan state, code (1974767b), ci baseline, this file
composer install
php8.4 bench/bin/verify-results.php bench/baselines/ci     # → OK: bench/baselines/ci
php8.4 vendor/bin/pest tests/Unit/Bench                    # → all green
python3 <Task package root>/scripts/plan.py next 2026.09.27-№1-CHATOM-RC1   # → run-items … P11.2 (U3 is the open unit)
python3 <Task package root>/scripts/plan.py start 2026.09.27-№1-CHATOM-RC1 P11.2 --actor <provider>/<model>/<effort> --session auto   # resumes the item under your identity
```

## State when you start

- Docker stand `chatom-bench` is up (built from `1974767b`); the `ci` tier baseline is **done** and verified: `bench/baselines/ci/*.json` + `manifest.json`
  (`php8.4 bench/bin/verify-results.php bench/baselines/ci` → OK). It is committed together with P11.3 (see `git log`).
- The `ref` baseline was **started in the background** by the previous session: `bench/results/baseline-ref/` fills with `<profile>.json` as each profile ends,
  log `bench/results/baseline-ref.log` (the line `BASELINE-REF-EXIT=<n>` marks the end; check `grep -E '^==|ERROR|EXIT' bench/results/baseline-ref.log | tail`).
  Expect 4–5 hours; do not start another run while it is alive (`pgrep -fa "make -C bench baseline"`), the stand is single-tenant.
- On the owner's machine Docker needs `sg docker` and a clean `DOCKER_CONFIG` (`~/.docker/config.json` names a missing credential helper): run docker/make there as
  `DOCKER_CONFIG=<dir with {}> DOCKER_CONTEXT=default sg docker -c "<command>"`; do not edit `~/.docker`. On your machine plain `docker` is expected to work.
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

## Command chain (copy-paste, A path; `<plan>` = `2026.09.27-№1-CHATOM-RC1`, `plan.py` = `python3 <Task package root>/scripts/plan.py`)

```bash
git pull --ff-only origin main && composer install
php8.4 bench/bin/verify-results.php bench/baselines/ci
# ... bench/results/baseline-ref/*.json copied from the reference host (step "Where things run") ...
mkdir -p bench/baselines/ref && cp bench/results/baseline-ref/*.json bench/baselines/ref/
php8.4 bench/bin/baseline-manifest.php bench/baselines/ref && php8.4 bench/bin/verify-results.php bench/baselines/ref
# repro files bench/results/repro/{H-SEND-MANY,D-HOT-SEND}.json from the reference host:
php8.4 bench/bin/compare.php --gate=repro --base=bench/baselines/ref/H-SEND-MANY.json --head=bench/results/repro/H-SEND-MANY.json
php8.4 bench/bin/compare.php --gate=repro --base=bench/baselines/ref/D-HOT-SEND.json  --head=bench/results/repro/D-HOT-SEND.json
php8.4 bench/bin/baseline-summary.php bench/baselines/ci bench/baselines/ref > plans/<plan>/artifacts/P11.2/baseline-summary.md   # then add the observations section
php8.4 vendor/bin/pest tests/Unit/Bench tests/Integration/Bench
vendor/bin/pint --test bench tests/Unit/Bench tests/Integration/Bench && php8.4 vendor/bin/phpstan analyse --memory-limit=1G && php8.4 vendor/bin/rector process --dry-run
plan.py unit <plan> P11.2 U3 dispatch --agent <your provider/model/effort> ; plan.py unit <plan> P11.2 U3 return --changed bench/baselines --notes "ref baseline, repro, summary"
plan.py unit <plan> P11.2 U3 accept --notes "V3 V4 V5 green"
plan.py finish <plan> P11.2 --status done_with_deviations --check V1=0 --check V2=0 --check V3=0 --check V4=0 --check V5=0 --deviation "<see step 6>" --notes "ci + ref baselines, repro green"
git add bench/baselines/ref plans && git commit -m "feat(bench): add P11.2 ref baseline and reproducibility proof" && git push origin main
```

If `plan.py unit … dispatch` refuses with `UNIT_SELF … requires the item executor`, the unit is in `self` mode and your identity differs from the recorded executor (it compares the session too):
run `plan.py set <plan> P11.2/U3 --json '{"mode":"either"}'` first (this is what was done for U1/U2) and log it as a note.
