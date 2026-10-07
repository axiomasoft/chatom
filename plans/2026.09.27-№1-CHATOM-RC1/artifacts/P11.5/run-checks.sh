#!/usr/bin/env bash
set -euo pipefail
composer test:perf-envelope
composer test:docs-claims
composer check
