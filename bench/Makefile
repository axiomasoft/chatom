COMPOSE := docker compose -f $(CURDIR)/compose.yaml
TIER ?= ci
REPS ?= 3
PROFILE ?=
OUT ?= runs
# Arrival rates of the HTTP profiles are multiplied by RATE_SCALE (1 = the design rates in k6/lib/config.js).
RATE_SCALE ?= 1
BASELINE_RATE_SCALE ?= 0.1
HOST_CONFIG ?= $(CURDIR)/host.local.json
HOST_ID ?= $(shell hostname -s | tr '[:upper:]' '[:lower:]' | tr -cd 'a-z0-9._-')
HOST_LABEL ?= $(HOST_ID)
RUN := $(shell date +%s)
# Optional shorter windows (seconds), for smoke runs; the defaults of the tier apply when unset.
WINDOW := $(if $(WARMUP),-e WARMUP=$(WARMUP)) $(if $(DURATION),-e DURATION=$(DURATION))

# The commit under measurement travels into the app container with every exec (the image has no .git).
BENCH_COMMIT := $(shell git -C $(CURDIR) rev-parse HEAD 2>/dev/null)
BENCH_DIRTY := $(shell test -z "$$(git -C $(CURDIR)/.. status --porcelain -- . ':(exclude)plans' ':(exclude)bench/baselines' 2>/dev/null)" && echo 0 || echo 1)
EXEC := $(COMPOSE) exec -T -e BENCH_COMMIT=$(BENCH_COMMIT) -e BENCH_DIRTY=$(BENCH_DIRTY) -e TIER=$(TIER) -e RATE_SCALE=$(RATE_SCALE) $(WINDOW)

# Services a profile must stop while it runs (bench/profiles.json `stops`), e.g. the relay loop for D-RELAY.
STOPS = $(shell python3 -c "import json;print(' '.join(next((p.get('stops', []) for p in json.load(open('$(CURDIR)/profiles.json'))['profiles'] if p['id'] == '$(PROFILE)'), [])))")

.PHONY: help up down ps seed doctor quiesce run direct baseline explain host-init host-check baseline-local verify-local repro-local
help: ## list targets
	@grep -E '^[a-z-]+:.*##' $(MAKEFILE_LIST) | sed 's/:.*##/ —/'
host-init: ## create the ignored host.local.json for this machine
	php $(CURDIR)/bin/host-profile.php init $(HOST_CONFIG) $(HOST_ID) "$(HOST_LABEL)"
host-check: ## validate host.local.json against this machine
	php $(CURDIR)/bin/host-profile.php check $(HOST_CONFIG)
up: ## start the stand
	mkdir -p $(CURDIR)/results $(CURDIR)/k6/out && chmod 0777 $(CURDIR)/results $(CURDIR)/k6/out
	$(COMPOSE) up -d --build --wait
down: ## stop and drop volumes
	$(COMPOSE) down -v
ps: ## service status
	$(COMPOSE) ps
seed: ## migrate:fresh + deterministic dataset
	$(COMPOSE) exec -T app php artisan bench:seed $(TIER)
doctor: ## chatom:doctor of both spaces (JSON, fails when a space is not ok)
	$(COMPOSE) exec -T app php artisan chatom:doctor --format=json
	$(COMPOSE) exec -T app php artisan chatom:doctor --space=bench_b --format=json
quiesce: ## wait until PostgreSQL runs no statement (the backlog of a previous profile has drained)
	@ok=0; for i in $$(seq 1 150); do \
	  n=$$($(COMPOSE) exec -T pg psql -U bench -d chatom_bench -Atc "select count(*) from pg_stat_activity where datname = 'chatom_bench' and state <> 'idle' and pid <> pg_backend_pid()"); \
	  if [ "$$n" = 0 ]; then ok=$$((ok+1)); if [ $$ok -ge 3 ]; then exit 0; fi; else ok=0; fi; sleep 2; \
	done; echo "the stand did not quiesce" >&2; exit 1
direct: quiesce ## direct profile inside the app container (OUT=<dir below bench/results>)
	@set -u; stops="$(STOPS)"; \
	if [ -n "$$stops" ]; then $(COMPOSE) stop $$stops; fi; \
	rc=0; $(EXEC) app php artisan bench:direct $(PROFILE) --tier=$(TIER) --reps=$(REPS) --out=$(OUT) || rc=$$?; \
	if [ -n "$$stops" ]; then $(COMPOSE) start $$stops; fi; \
	exit $$rc
run: quiesce ## HTTP profile via k6, REPS repetitions (two more when the p95 is not stable, at most five)
	@set -e; i=1; max=$(REPS); \
	while true; do \
	  while [ $$i -le $$max ]; do \
	    $(EXEC) app php artisan bench:snapshot begin $(PROFILE) --tier=$(TIER) --rep=$$i; \
	    $(COMPOSE) run --rm -e TIER=$(TIER) -e RATE_SCALE=$(RATE_SCALE) $(WINDOW) -e RUN=$(RUN)-$$i k6 run --quiet --out json=/results/$(PROFILE)-$(TIER)-rep$$i.ndjson.gz /k6/profiles/$(PROFILE).js; \
	    $(EXEC) app php artisan bench:snapshot end $(PROFILE) --tier=$(TIER) --rep=$$i --k6=/repo/bench/results/$(PROFILE)-$(TIER)-rep$$i.ndjson.gz; \
	    i=$$((i+1)); \
	  done; \
	  rc=0; $(EXEC) app php artisan bench:summarize $(PROFILE) --tier=$(TIER) --out=$(OUT) || rc=$$?; \
	  if [ $$rc -eq 3 ] && [ $$max -lt 5 ]; then max=$$((max+2)); if [ $$max -gt 5 ]; then max=5; fi; continue; fi; \
	  exit $$rc; \
	done
baseline: ## every profile of profiles.json for the tier, summaries in bench/results/baseline-<tier>
	@set -e; for p in $$(python3 -c "import json;print(' '.join(p['id'] + ':' + p['driver'] for p in json.load(open('$(CURDIR)/profiles.json'))['profiles']))"); do \
	  id=$${p%%:*}; driver=$${p##*:}; \
	  echo "== $$id ($$driver, tier $(TIER))"; \
	  if [ "$$driver" = direct ]; then target=direct; else target=run; fi; \
	  $(MAKE) $$target PROFILE=$$id OUT=baseline-$(TIER) RATE_SCALE=$(BASELINE_RATE_SCALE); \
	done
baseline-local: ## run and assemble this machine's ignored baseline
	php $(CURDIR)/bin/host-profile.php check $(HOST_CONFIG)
	$(MAKE) baseline TIER=$(TIER) REPS=$(REPS) BASELINE_RATE_SCALE=$(BASELINE_RATE_SCALE)
	@baseline_dir="$$(php $(CURDIR)/bin/host-profile.php baseline-dir $(HOST_CONFIG) $(TIER))"; \
	  mkdir -p "$$baseline_dir"; \
	  cp $(CURDIR)/results/baseline-$(TIER)/*.json "$$baseline_dir/"; \
	  BENCH_HOST_CONFIG=$(HOST_CONFIG) php $(CURDIR)/bin/baseline-manifest.php "$$baseline_dir"; \
	  BENCH_HOST_CONFIG=$(HOST_CONFIG) php $(CURDIR)/bin/verify-results.php "$$baseline_dir"
verify-local: ## verify this machine's ignored baseline
	@baseline_dir="$$(php $(CURDIR)/bin/host-profile.php baseline-dir $(HOST_CONFIG) $(TIER))"; \
	  BENCH_HOST_CONFIG=$(HOST_CONFIG) php $(CURDIR)/bin/verify-results.php "$$baseline_dir"
repro-local: ## re-run the two repro gates against this machine's baseline
	php $(CURDIR)/bin/host-profile.php check $(HOST_CONFIG)
	$(MAKE) run PROFILE=H-SEND-MANY TIER=ref REPS=3 RATE_SCALE=$(BASELINE_RATE_SCALE) OUT=repro-local
	$(MAKE) direct PROFILE=D-HOT-SEND TIER=ref REPS=3 OUT=repro-local
	@set -e; baseline_dir="$$(php $(CURDIR)/bin/host-profile.php baseline-dir $(HOST_CONFIG) ref)"; \
	  php $(CURDIR)/bin/compare.php --gate=repro --host-config=$(HOST_CONFIG) --base="$$baseline_dir/H-SEND-MANY.json" --head=$(CURDIR)/results/repro-local/H-SEND-MANY.json; \
	  php $(CURDIR)/bin/compare.php --gate=repro --host-config=$(HOST_CONFIG) --base="$$baseline_dir/D-HOT-SEND.json" --head=$(CURDIR)/results/repro-local/D-HOT-SEND.json
explain: ## natural-choice EXPLAIN of the owner queries
	$(COMPOSE) exec -T app php artisan bench:explain --tier=$(TIER)
