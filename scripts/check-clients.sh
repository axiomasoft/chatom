#!/usr/bin/env bash
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
node --version
pnpm --version
# All package exports point at dist: build dependencies before consumers/checks.
pnpm install --frozen-lockfile
pnpm generate:wire --check
node scripts/validate-asyncapi.mjs docs/reference/contracts/asyncapi.json
pnpm -r --if-present build
pnpm typecheck
pnpm test
