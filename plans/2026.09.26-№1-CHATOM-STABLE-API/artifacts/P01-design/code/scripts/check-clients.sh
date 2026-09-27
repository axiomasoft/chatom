#!/usr/bin/env bash
set -euo pipefail
cd "$(git rev-parse --show-toplevel)/clients"
node --version
npm --version
# All package exports point at dist: build dependencies before consumers/checks.
npm install --no-audit --no-fund
for workspace in client vue poll voice forum react widget playground; do
  npm run build --workspace="$workspace" --if-present
done
npm run typecheck
npm test
