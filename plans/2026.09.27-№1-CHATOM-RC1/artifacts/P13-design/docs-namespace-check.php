<?php
$root=$argv[1]; $map=[];
foreach (glob($root.'/packages/*/composer.json') as $c) { $d=json_decode(file_get_contents($c),true); foreach (($d['autoload']['psr-4']??[]) as $ns=>$dir) $map[rtrim($ns,'\\')]=dirname($c).'/'.rtrim($dir,'/'); }
foreach (array_slice($argv,2) as $sym) { $ok=false; foreach ($map as $ns=>$dir) { if ($sym===$ns || str_starts_with($sym,$ns.'\\')) { $rel=str_replace('\\','/',substr($sym,strlen($ns)+1)); if (is_dir($dir.'/'.$rel)) $ok=true; } } echo ($ok?'NS ':'MISSING ').$sym."\n"; }
