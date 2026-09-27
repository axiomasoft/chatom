#!/bin/bash
set -euo pipefail
cd "$1/clients"
node --version
npm --version
test -z "$(find . -maxdepth 2 -type d -name dist -print -quit)"
npm install --no-audit --no-fund
for workspace in client vue poll voice forum react widget playground; do
  npm run build --workspace="$workspace" --if-present
done
npm run typecheck
npm test
