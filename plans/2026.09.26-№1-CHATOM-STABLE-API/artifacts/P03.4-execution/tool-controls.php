<?php
$source = file_get_contents('plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P03-design/scripts/rename-terms.php');
$start = strpos($source, 'function words(');
eval(substr($source, $start, strpos($source, '// ---------------------------------------------------------------------------------------', $start) - $start));
$rule = ['id'=>'G06','match'=>'exact','from'=>'extensions','to'=>'nodes','channels'=>['php'],'scope'=>''];
$exception = ['rule'=>'G06','path'=>'test.php','contains'=>'extensions: dom','from'=>'extensions','to'=>'extensions'];
$original = '$extensions = $this->extensions->all();' . "\n" . 'extensions: dom';
$expected = '$nodes = $this->nodes->all();' . "\n" . 'extensions: dom';
if (rewrite('test.php', $original, [$rule], [$exception]) !== $expected) throw new RuntimeException('reference/preservation failure');
[$masked] = preserveExceptions('test.php', $expected, [$rule], [$exception]);
foreach (patterns($rule) as $regex => $replacement) if (preg_match($regex, $masked)) throw new RuntimeException('preserved exception counted as domain');
$added = $expected."\n".'extensions: unexpected';
[$masked] = preserveExceptions('test.php', $added, [$rule], [$exception]);
if (! preg_match(array_key_first(patterns($rule)), $masked)) throw new RuntimeException('exception suppressed a new domain occurrence');
if (rewrite('other.php', $original, [$rule], [$exception]) === $expected) throw new RuntimeException('exception escaped its file');
echo "Tool controls GREEN: PHP -> references, exact line/file preservation, added-domain negative control.\n";
