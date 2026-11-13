#!/usr/bin/env bash
# Full client gate. `--after-quality` assumes `pnpm quality:js` just built, linted,
# typechecked and coverage-tested packages/*, and only runs what that script does not:
# the playground build, app and example tests, the wire and AsyncAPI checks, the pack
# check and the size limit.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
after_quality=0
if [[ "${1:-}" == --after-quality ]]; then
  after_quality=1
elif [[ -n "${1:-}" ]]; then
  printf 'Unknown argument: %s\n' "$1" >&2
  exit 2
fi
node --version
pnpm --version
if [[ "$after_quality" == 0 ]]; then
  # All package exports point at dist: build dependencies before consumers/checks.
  pnpm install --frozen-lockfile
fi
pnpm generate:wire --check
node scripts/validate-asyncapi.mjs docs/reference/contracts/asyncapi.json
if [[ "$after_quality" == 0 ]]; then
  pnpm -r --if-present build
  pnpm -r lint
  pnpm typecheck
  pnpm test
  pnpm lint:packages
else
  pnpm --filter ./apps/playground build
  pnpm --filter ./apps/playground --filter ./examples/acme-badge test
fi
node scripts/check-js-pack.mjs
pnpm size
