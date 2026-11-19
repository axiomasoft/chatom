#!/usr/bin/env bash
# Builds the bench host app from the working tree (path repositories) — measures this checkout, not a release.
set -euo pipefail
cd /var/www
rm -rf html
composer create-project "laravel/laravel:^13.0" html --prefer-dist --no-interaction --no-scripts
cd html

# The packages carry no version of their own; the root composer.json assigns the rc version through path options.
php -r '
$versions = [];
foreach (["/repo/packages/core/composer.json"] as $file) {
    $versions[json_decode(file_get_contents($file), true)["name"]] = "1.0.0";
}
echo json_encode(["type" => "path", "url" => "/repo/packages/core", "options" => ["versions" => $versions]], JSON_UNESCAPED_SLASHES);
' > /tmp/chatom-repository.json
php -r '
$root = json_decode(file_get_contents("/repo/composer.json"), true, flags: JSON_THROW_ON_ERROR);
foreach ($root["repositories"] as $repository) {
    if ($repository["url"] === "../packman/packages/*") {
        $repository["url"] = "/packman/packages/*";
        echo json_encode($repository, JSON_THROW_ON_ERROR);
        break;
    }
}
' > /tmp/packman-repository.json
composer config repositories.packman --json "$(cat /tmp/packman-repository.json)"
composer config repositories.chatom --json "$(cat /tmp/chatom-repository.json)"
composer config minimum-stability dev && composer config prefer-stable true
php -r '$f="composer.json";$j=json_decode(file_get_contents($f),true);$j["autoload"]["psr-4"]["Chatom\\Bench\\"]="/repo/bench/src/";file_put_contents($f,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");'

COMPOSER_ROOT_VERSION=1.0.0 composer require -W --no-interaction \
  axiomasoft/chatom:1.0.0 \
  league/flysystem-aws-s3-v3 opis/json-schema:2.3.0
php -r '$f="bootstrap/providers.php";$s=file_get_contents($f);$s=str_replace("];","    Chatom\\Bench\\Http\\BenchServiceProvider::class,\n];",$s);file_put_contents($f,$s);'
composer dump-autoload -o
