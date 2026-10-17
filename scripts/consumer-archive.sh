#!/usr/bin/env bash
# Shared by the packed consumers (scripts/test-consumer-install.sh, scripts/test-laravel-reference-consumer.sh): the one
# way the axiomasoft/chatom archive is built, so every receipt records the same archive hash for the same tree.
# Needs ROOT, ARTIFACTS and PACKAGE_VERSION.

# The archive is built from the files git tracks (and new, not ignored ones) in packages/core, so an ignored
# build product (var/, vendor/, dist/) can never make a profile pass; .gitattributes export-ignore applies.
stage_package_archive() {
  local pkg_path="$1"
  local artifact_basename="$2"
  local staging
  staging="$(mktemp -d)"
  # A tracked file deleted in the working tree is still listed by git: stage what exists.
  (cd "$ROOT" && git ls-files -co --exclude-standard -- "${pkg_path#"$ROOT"/}") | sed "s|^${pkg_path#"$ROOT"/}/||" \
    | while IFS= read -r file; do if [[ -e "${pkg_path}/${file}" ]]; then printf '%s\n' "$file"; fi; done > "${staging}.files"
  rsync -a --files-from="${staging}.files" "$pkg_path/" "$staging/"
  php -r '
    $path = $argv[1];
    $version = $argv[2];
    $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $data["version"] = $version;
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  ' "$staging/composer.json" "$PACKAGE_VERSION"
  # Fixed modes and mtimes: the same tree gives the same archive bytes in any checkout, whatever the umask of the host
  # (644/755 on a CI runner, 664/775 under a group-writable umask); only the executable bit git tracks survives.
  chmod -R u+rwX,go+rX,go-w "$staging"
  # Fixed mtimes: the same tree gives the same archive bytes in any checkout.
  find "$staging" -exec touch -h -t 202001010000 {} +
  mkdir -p "$ARTIFACTS"
  (cd "$staging" && composer archive --format=zip --dir="$ARTIFACTS" --file="${artifact_basename}-${PACKAGE_VERSION}" >/dev/null)
}
