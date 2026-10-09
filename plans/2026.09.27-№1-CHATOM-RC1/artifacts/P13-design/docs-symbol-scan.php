<?php
require $argv[1].'/vendor/autoload.php';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1].'/docs', FilesystemIterator::SKIP_DOTS));
$miss = [];
foreach ($it as $f) {
  $p = $f->getPathname();
  if ($f->getExtension() !== 'md' || str_contains($p, 'node_modules') || str_contains($p, '/reference/public-api.md') || str_contains($p, 'exports.md')) continue;
  preg_match_all('/(?<![\\\\\w])\\\\?(Chatom(?:\\\\{1,2}[A-Z][A-Za-z0-9_]*)+)/', file_get_contents($p), $m);
  foreach (array_unique($m[1]) as $c) { $c = str_replace('\\\\', '\\', $c);
    if (!class_exists($c) && !interface_exists($c) && !trait_exists($c) && !enum_exists($c)) {
      $ns = false; foreach (get_declared_classes() as $_) {} $miss[substr($p, strlen($argv[1])+1)][] = $c; }
  }
}
foreach ($miss as $p => $cs) echo $p, ': ', implode(' ', array_unique($cs)), "\n";
