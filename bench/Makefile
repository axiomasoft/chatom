COMPOSE := docker compose -f $(CURDIR)/compose.yaml
TIER ?= ci
REPS ?= 3
PROFILE ?=
.PHONY: help up down ps seed doctor run direct baseline explain
help: ## list targets
	@grep -E '^[a-z-]+:.*##' $(MAKEFILE_LIST) | sed 's/:.*##/ —/'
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
# The targets below call commands that arrive with P11.2 (collector, direct runner, k6 profiles).
run: ## HTTP profile via k6, REPS repetitions
	for i in $$(seq $(REPS)); do \
	  $(COMPOSE) exec -T app php artisan bench:snapshot begin $(PROFILE) --tier=$(TIER) --rep=$$i && \
	  $(COMPOSE) run --rm k6 run --quiet --out json=/results/$(PROFILE)-$$i.ndjson /k6/profiles/$(PROFILE).js && \
	  $(COMPOSE) exec -T app php artisan bench:snapshot end $(PROFILE) --tier=$(TIER) --rep=$$i --k6=/repo/bench/results/$(PROFILE)-$$i.ndjson || exit 1; \
	done
	$(COMPOSE) exec -T app php artisan bench:summarize $(PROFILE) --tier=$(TIER)
direct: ## direct profile inside the app container
	$(COMPOSE) exec -T app php artisan bench:direct $(PROFILE) --tier=$(TIER) --reps=$(REPS)
baseline: ## every profile of D26 §5 for the tier
	$(COMPOSE) exec -T app php artisan bench:baseline --tier=$(TIER) --reps=$(REPS)
explain: ## natural-choice EXPLAIN of the plan catalog
	$(COMPOSE) exec -T app php artisan bench:explain --tier=$(TIER)
