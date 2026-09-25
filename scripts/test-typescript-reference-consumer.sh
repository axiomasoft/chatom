#!/usr/bin/env bash
# Packed TypeScript + forum consumers (P11.3). Installs only npm-pack tarballs.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CLIENTS="${ROOT}/clients"
ARTIFACTS="${ROOT}/var/npm-pack"
RECEIPTS="${ROOT}/tests/Consumers/TypeScript/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
SCENARIO="${ROOT}/examples/typescript-chat/scenarios.mjs"

log() { printf '[ts-consumer] %s\n' "$*"; }
die() { log "ERROR: $*"; exit 1; }

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || die "missing command: $1"
}

pack_workspace() {
  mkdir -p "$ARTIFACTS"
  (
    cd "$CLIENTS"
    if [[ ! -d node_modules ]]; then
      if [[ -f package-lock.json ]]; then
        npm ci
      else
        npm install
      fi
    fi
    npm run build --workspace=@chatom/client
    npm run build --workspace=@chatom/vue || true
    (
      cd "${CLIENTS}/forum"
      npx tsup
      npm run build:vue || log "forum vue subpath skipped (optional ESM-only)"
    )
  )
  (
    cd "${CLIENTS}/client"
    npm pack --pack-destination "$ARTIFACTS"
  )
  (
    cd "${CLIENTS}/forum"
    npm pack --pack-destination "$ARTIFACTS"
  )
}

assert_tarball() {
  local tgz="$1"
  local dist_entry="$2"
  local listing
  listing="$(tar -tzf "$tgz")"
  printf '%s\n' "$listing" | grep -F -- "$dist_entry" >/dev/null \
    || die "${tgz} missing ${dist_entry}"
  if printf '%s\n' "$listing" | grep -E '^package/src/' >/dev/null; then
    die "${tgz} contains src/; packed proof must be dist exports"
  fi
}

main() {
  require_cmd npm
  require_cmd node
  require_cmd tar
  [[ -f "$SCENARIO" ]] || die "missing ${SCENARIO}"

  mkdir -p "$WORK_ROOT" "$RECEIPTS"
  pack_workspace

  local client_tgz forum_tgz
  client_tgz="$(ls -1 "${ARTIFACTS}"/chatom-client-*.tgz | tail -n1)"
  forum_tgz="$(ls -1 "${ARTIFACTS}"/chatom-forum-*.tgz | tail -n1)"
  [[ -f "$client_tgz" ]] || die "missing client tarball"
  [[ -f "$forum_tgz" ]] || die "missing forum tarball"
  assert_tarball "$client_tgz" "package/dist/index.js"
  assert_tarball "$client_tgz" "package/dist/index.cjs"
  assert_tarball "$forum_tgz" "package/dist/index.js"
  assert_tarball "$forum_tgz" "package/dist/index.cjs"

  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/typescript-chat.XXXXXX")"
  log "disposable consumer ${app_dir}"

  (
    cd "$app_dir"
    npm init -y >/dev/null
    npm install "$client_tgz" "$forum_tgz"
    node -e "const p=require.resolve('@chatom/client'); if (p.includes('/clients/client/')) process.exit(1);"
    cp "$SCENARIO" ./scenarios.mjs
    node ./scenarios.mjs > "${app_dir}/report.json"
    node --input-type=commonjs -e "const c=require('@chatom/client'); if (typeof c.ChatomClient !== 'function') process.exit(1);"
    node --input-type=commonjs -e "const f=require('@chatom/forum'); if (typeof f.ForumClient !== 'function') process.exit(1);"
  )

  php -r '
    $app = $argv[1];
    $artifacts = $argv[2];
    $outDir = $argv[3];
    $report = json_decode(file_get_contents($app."/report.json"), true, 512, JSON_THROW_ON_ERROR);
    $hashes = [];
    foreach (glob($artifacts."/*.tgz") ?: [] as $tgz) {
      $hashes[basename($tgz)] = hash_file("sha256", $tgz);
    }
    $receipt = [
      "row_id" => "typescript-forum-npm-pack",
      "status" => "green",
      "expect" => "green",
      "observed_at" => gmdate("c"),
      "node" => trim((string) shell_exec("node -v")),
      "npm" => trim((string) shell_exec("npm -v")),
      "command" => "scripts/test-typescript-reference-consumer.sh",
      "artifact_sha256" => $hashes,
      "report" => $report,
    ];
    $out = rtrim($outDir, "/")."/typescript-forum-npm-pack.json";
    file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    fwrite(STDOUT, "receipt: {$out}\n");
  ' "$app_dir" "$ARTIFACTS" "$RECEIPTS"

  log "done"
}

main "$@"
