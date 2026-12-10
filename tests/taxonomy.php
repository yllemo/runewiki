<?php
spl_autoload_register(fn($c)=>require_once __DIR__.'/../core/'.$c.'.php');
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$body="- Teknik {#tech}\n  - Programvara {#software}\n    - Wiki {#wiki}\n  - Infrastruktur {#infra}\n- Verksamhet {#business}";
$flat=Taxonomy::parse($body);
check(count($flat)===5&&$flat[2]['parentId']==='software'&&$flat[2]['path']===['Teknik','Programvara','Wiki'],'Flat ancestry');
$tree=Taxonomy::tree($flat);check(count($tree)===2&&$tree[0]['children'][0]['children'][0]['id']==='wiki','Tree nesting');
$page=['id'=>'terms','title'=>'Terms','markdown'=>"---\ntaxonomy: true\n---\n:::taxonomi Ämnen\n".$body."\n:::"];
$doc=Taxonomy::document($page,'markdown');check(Taxonomy::parse($doc['taxonomies'][0]['markdown'])===$flat,'Markdown roundtrip');
check(count(Taxonomy::blocks("```md\n".$page['markdown']."\n```"))===0,'Fenced example ignored');
foreach(["  - Jump", "- A {#same}\n- B {#same}","- A\n   - B",'Text'] as $bad){try{Taxonomy::parse($bad);throw new LogicException('Invalid taxonomy accepted');}catch(InvalidArgumentException $expected){}}
$html=(new Parser())->toHtml(":::taxonomi Test\n- <script>oops</script> {#safe}\n:::");
check(str_contains($html,'wiki-taxonomy')&&!str_contains($html,'<script>')&&!str_contains($html,'{#safe}'),'Safe visual rendering without ID syntax');
$hidden=":::taxonomi Test\n- Public\n<ifAuth>\n- Secret\n</ifAuth>\n:::";
check(!str_contains((new Parser())->toHtml($hidden),'Secret'),'Visual ifAuth');
echo "PASS taxonomy tree, flat list, Markdown roundtrip, invalid input, escaping and visibility\n";

$csv=Taxonomy::csv(Taxonomy::document($page,'list'));
check(str_starts_with($csv,"\xEF\xBB\xBFpageId;")&&str_contains($csv,'software;Programvara;tech;1;'),'CSV encoding and parent columns');
$danger=$page;$danger['markdown']=":::taxonomi Test\n- =1+1 {#formula}\n- Hej; värld {#quoted}\n:::";
$csv=Taxonomy::csv(Taxonomy::document($danger,'list'));
check(str_contains($csv,"'=1+1")&&str_contains($csv,'"Hej; värld"'),'CSV formula protection and delimiter quoting');
echo "PASS CSV spreadsheet escaping and columns\n";

check(str_contains($html,'data-export-taxonomy="1"'),'Taxonomy export identifies block');

$rich=['id'=>'rich','title'=>'Rich','markdown'=>":::taxonomi Ämnen | view=cards\n- Teknik {#tech synonyms=\"IT;Teknologi\" description=\"Om teknik\"}\n  - Program {#apps}\n:::"];
$richList=Taxonomy::document($rich,'list');
check($richList['taxonomies'][0]['view']==='cards'&&$richList['taxonomies'][0]['nodes'][0]['synonyms']===['IT','Teknologi'],'View and synonyms exported');
check($richList['taxonomies'][0]['nodes'][0]['description']==='Om teknik','Description exported');
$richMarkdown=Taxonomy::document($rich,'markdown')['taxonomies'][0]['markdown'];
check(Taxonomy::parse($richMarkdown)===$richList['taxonomies'][0]['nodes'],'Rich metadata roundtrip');
check(str_contains(Taxonomy::csv($richList),'description')&&str_contains(Taxonomy::csv($richList),'Om teknik'),'Rich CSV metadata');
foreach(['tree','collapsible','horizontal','cards','table','radial','treemap','icicle'] as $view){
 $rendered=(new Parser())->toHtml(str_replace('view=cards','view='.$view,$rich['markdown']));
 check(str_contains($rendered,'data-taxonomy-view="'.$view.'"')&&str_contains($rendered,'Synonymer: IT, Teknologi')&&!str_contains($rendered,'{#tech'),'View rendering');
}
$attack=(new Parser())->toHtml(":::taxonomi X\n- Safe {#safe description=\"<script>alert(1)</script>\"}\n:::");
check(!str_contains($attack,'<script>')&&str_contains($attack,'&lt;script&gt;'),'Description XSS escaped');
foreach(['- Test {#x unknown="v"}','- Test {#x description="a" description="b"}'] as $bad){try{Taxonomy::parse($bad);throw new LogicException('Invalid metadata accepted');}catch(InvalidArgumentException $expected){}}
echo "PASS taxonomy metadata, view settings, rich export roundtrip and escaping\n";
