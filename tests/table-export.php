<?php
spl_autoload_register(fn($c)=>require_once __DIR__.'/../core/'.$c.'.php');
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$md=":::table produkter\n| ID | Namn | Pris |\n| --- | --- | ---: |\n| 001 | A\\|B | 250 |\n| 002 | `x|y` | =1+1 |\n:::\n\n| A | A |\n| --- | --- |\n| [[page|Label]] | Hej; värld |";
$page=['id'=>'test','title'=>'Test','markdown'=>$md];
$tables=MarkdownTable::extract($md);
check(count($tables)===2&&$tables[0]['name']==='produkter'&&$tables[1]['name']===null,'Named and unnamed discovery');
$doc=MarkdownTable::document($page,'produkter');
check($doc===MarkdownTable::document($page,'1'),'Name and index select same table');
check($doc['table']['rows'][0]===['001','A|B','250']&&$doc['table']['rows'][1][1]==='`x|y`','Pipes and text preserved');
check(MarkdownTable::document($page,'2')['table']['columns']===['A','A'],'Duplicate headers preserved positionally');
$csv=MarkdownTable::csv($doc);check(str_starts_with($csv,"\xEF\xBB\xBFID;")&&str_contains($csv,"'=1+1"),'CSV encoding and formula protection');
check(MarkdownTable::document($page,'missing')===null,'Missing selector');
check(MarkdownTable::extract("```md\n".$md."\n```")===[],'Fenced examples ignored');
check(MarkdownTable::extract('<!-- '.$md.' -->')===[],'Comments ignored');
foreach([$md."\n".$md,":::table bad name\n:::" ,":::table test\nText\n:::",":::table test\n| A | B |\n| --- | --- |"] as $bad){try{MarkdownTable::extract($bad);throw new LogicException('Invalid block accepted');}catch(InvalidArgumentException $expected){}}
$html=(new Parser())->toHtml($md);check(str_contains($html,'wiki-named-table')&&substr_count($html,'<table>')===2&&!str_contains($html,':::table'),'Named table renders normally');
echo "PASS table extraction, selectors, cell parsing, CSV, validation and rendering\n";

check(str_contains($html,'data-export-table="produkter"')&&str_contains($html,'data-export-table="2"'),'Export controls identify named and numbered tables');
