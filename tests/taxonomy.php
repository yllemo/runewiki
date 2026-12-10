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
