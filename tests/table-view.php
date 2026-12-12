<?php
spl_autoload_register(fn($c)=>require_once __DIR__.'/../core/'.$c.'.php');
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$table="| ID | Name | Group |\n| --- | --- | --- |\n| 001 | A | X |\n| 002 | B | Y |";
$raw="---\ntitle: Test\n---\nBefore\n:::table data\n".$table."\n:::\nAfter";
$view=['order'=>[2,0,1],'hidden'=>[1],'sort'=>0,'group'=>2,'direction'=>'desc'];
$saved=TableViewDocument::replace($raw,$table,$view);
check(str_contains($saved,$table)&&str_contains($saved,'Before')&&str_contains($saved,'After'),'All data preserved');
check(substr_count(TableViewDocument::replace($saved,$table,$view),'<!--runewiki-table-view')===1,'Settings replace existing comment');
$html=(new Parser())->toHtml($saved);check(str_contains($html,'data-table-view=')&&str_contains($html,'&quot;hidden&quot;:[1]'),'Settings reach view');
foreach([array_replace($view,['hidden'=>[0,1,2]]),array_replace($view,['order'=>[0,0,2]]),array_replace($view,['group'=>99])] as $bad){try{TableViewDocument::replace($raw,$table,$bad);throw new LogicException('Invalid settings');}catch(InvalidArgumentException $expected){}}
try{TableViewDocument::replace($table."\n\n".$table,$table,$view);throw new LogicException('Ambiguous table');}catch(InvalidArgumentException $expected){}
echo "PASS table view settings, data preservation, validation and ambiguity\n";

$data=['columns'=>['Kod','Namn'], 'rows'=>[['001','A|B'],['002','[[sida|Etikett]]']]];
$changed=TableViewDocument::replaceData($raw,$table,$data,[]);
check(str_contains($changed,'Before')&&str_contains($changed,'After')&&str_contains($changed,':::table data'),'Replace preserves surrounding content');
$export=MarkdownTable::extract($changed)[0];check($export['rows']===$data['rows'],'Edited cells roundtrip with pipes and wiki links');
check(substr_count($changed,'<!--runewiki-table-view')===1,'Only current settings remain');
try{TableViewDocument::replaceData($raw,$table,['columns'=>['A'],'rows'=>[["x\n:::" ]]],[]);throw new LogicException('Multiline injection');}catch(InvalidArgumentException $expected){}
echo "PASS cell replacement, Markdown escaping and preserved article\n";

try{TableViewDocument::replaceData($table."\n<ifAuth>\n| private | secret | hidden |\n</ifAuth>",$table,$data,[]);throw new LogicException('Protected row prefix replaced');}catch(InvalidArgumentException $expected){}
echo "PASS protected trailing rows cannot be partially replaced\n";
