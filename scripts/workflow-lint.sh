#!/usr/bin/env bash
# Workflow security lint: zizmor over .github/workflows (template injection, unpinned actions, excessive permissions).
# Fetches the pinned zizmor wheel from PyPI, verifies its sha256 and runs the binary it contains (Linux x86_64).
# ZIZMOR_BIN points at an already installed zizmor of the same version and skips the download.
set -euo pipefail

ZIZMOR_VERSION="1.31.1"
ZIZMOR_WHEEL_URL="https://files.pythonhosted.org/packages/7c/f7/ee2c8eedc7bf07f443a41aa12f828c7846fd17bab184c22403afd0cbb137/zizmor-1.31.1-py3-none-manylinux_2_28_x86_64.whl"
ZIZMOR_WHEEL_SHA256="58e878eb2dbd2c6183c105e1ac28c14f7dd1eca44a783f1fe2a69647d012c410"

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
bin="${ZIZMOR_BIN:-}"

if [[ -z "$bin" ]]; then
    [[ "$(uname -s)-$(uname -m)" == Linux-x86_64 ]] || { echo "workflow-lint: set ZIZMOR_BIN (zizmor $ZIZMOR_VERSION); the pinned wheel is Linux x86_64" >&2; exit 2; }
    tmp="$(mktemp -d)"
    trap 'rm -rf "$tmp"' EXIT
    curl --fail --silent --show-error --location --output "$tmp/zizmor.whl" "$ZIZMOR_WHEEL_URL"
    echo "$ZIZMOR_WHEEL_SHA256  $tmp/zizmor.whl" | sha256sum --check --quiet
    python3 -I -c 'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])' "$tmp/zizmor.whl" "$tmp/wheel"
    bin="$(find "$tmp/wheel" -type f -name zizmor -path '*scripts*' | head -n 1)"
    [[ -n "$bin" ]] || { echo "workflow-lint: no zizmor binary in the wheel" >&2; exit 2; }
    chmod +x "$bin"
fi

cd "$root"
"$bin" --offline --min-severity=medium .github/workflows
