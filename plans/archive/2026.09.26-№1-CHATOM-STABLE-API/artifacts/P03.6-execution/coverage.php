<?php
$plan='plans/2026.09.26-№1-CHATOM-STABLE-API';
$src=file_get_contents($plan.'/artifacts/P03-design/scripts/rename-terms.php');
$start=strpos($src,'function words(');
eval(substr($src,$start,strpos($src,'function inScope(')-$start));
$rules=loadRules($plan.'/artifacts/P03/rename-rules.csv',null);
$direct=[];foreach($rules as $r){$direct[strtolower($r['from'])]=$r;}
$item=static fn($id)=>str_starts_with($id,'V')?'P03.2':(in_array($id,['C01','S01','S02'],true)?'P03.3':(intval(substr($id,1))>=10 && str_starts_with($id,'G')?'P03.5':'P03.4'));
$out=["surface\told\tnew\trule\titem"];$bad=0;
foreach(array_slice(file($plan.'/artifacts/P00/rename-map-glossary.csv',FILE_IGNORE_NEW_LINES),1) as $line){
[$surface,$old,$new]=str_getcsv($line,',','"','');$current=$old;$ids=[];
if(!isset($direct[strtolower($current)])){
foreach($rules as $r){
if($r['id']!=='S02')continue;
foreach(patterns($r) as $regex=>$to){$translated=preg_replace($regex,addcslashes($to,'\\$'),$current);if($translated!==$current){$ids[]=$r['id'];$current=$translated;}}
}
}
$r=$direct[strtolower($current)]??null;
if($r){
foreach(patterns($r) as $regex=>$to){$translated=preg_replace($regex,$r['match']==='regex'?$to:addcslashes($to,'\\$'),$current);if($translated!==$current){$ids[]=$r['id'];$current=$translated;}}
}
if(!$ids||$current!==$new){$bad++;fwrite(STDERR,"UNCOVERED $surface $old -> $new; actual=$current\n");}
$ids=array_values(array_unique($ids));$items=array_values(array_unique(array_map($item,$ids)));
$out[]=implode("\t",[$surface,$old,$new,implode('+',$ids)?:'-',implode('+',$items)?:'-']);
}
file_put_contents($plan.'/artifacts/P03/rename-coverage.tsv',implode("\n",$out)."\n");
printf("rows=%d uncovered=%d\n",count($out)-1,$bad);exit($bad?1:0);
