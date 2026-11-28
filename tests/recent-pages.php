<?php
spl_autoload_register(fn($c)=>require_once __DIR__.'/../core/'.$c.'.php');
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$dir=sys_get_temp_dir().'/recent-'.bin2hex(random_bytes(5));mkdir($dir);
try {
 file_put_contents($dir.'/old.md',"---\nupdated: 2026-01-01\n---\n# Old");
 file_put_contents($dir.'/new.md',"---\nupdated: 2026-10-01T12:00:00Z\n---\n# New");
 file_put_contents($dir.'/secret.md',"---\nrequire_login: true\nupdated: 2026-11-01\n---\n# Secret");
 file_put_contents($dir.'/denied.md',"# Denied");
 $pages=new PageLoader($dir,fn($id)=>$id->id()!=='denied');
 $parser=new Parser([], $pages);
 $html=$parser->toHtml("Intro\n{{recent#1}}");
 check(str_contains($html,'href="/new"')&&!str_contains($html,'href="/old"'),'Sorted and limited');
 check(!str_contains($html,'<time')&&!str_contains($html,'2026-10-01'),'Recent list shows links without dates');
 check(!str_contains($html,'Secret')&&!str_contains($html,'Denied'),'Protected pages excluded before limit');
 check(str_contains($parser->toHtml('{{recent}}'),'href="/old"'),'Default count');
 check(!str_contains($parser->toHtml("```text\n{{recent#1}}\n```"),'wiki-recent'),'Code examples stay literal');
 $member=new Parser([], $pages, null, null, fn()=>true);
 check(str_contains($member->toHtml('{{recent#1}}'),'Secret'),'Member sees protected page');
 file_put_contents($dir.'/old.md',"---\ntags: [Projekt]\nupdated: 2026-01-01\n---\n# Old");
 file_put_contents($dir.'/new.md',"---\ntags: [annat]\nupdated: 2026-10-01\n---\n# New");
 file_put_contents($dir.'/secret.md',"---\nrequire_login: true\ntags: [projekt]\nupdated: 2026-11-01\n---\n# Secret");
 $tagHtml=$parser->toHtml("Intro\n{{tag-[projekt]#1}}");
 check(str_contains($tagHtml,'href="/old"')&&!str_contains($tagHtml,'href="/new"')&&!str_contains($tagHtml,'Secret'),'Tags filter before limit and honor permissions');
 check(str_contains($member->toHtml('{{tag-[PROJEKT]#1}}'),'Secret'),'Tag matching is case insensitive and ordered');
 check(!str_contains($parser->toHtml('{{tag-[pro]}}'),'href="/old"'),'Exact tag match');
 check(!str_contains($parser->toHtml("```md\n{{tag-[projekt]#1}}\n```"),'wiki-tag-pages'),'Tag examples stay literal');
 check(!str_contains($parser->toHtml('{{tag-[<script>]}}'),'<script>'),'Tag label escaped');
 foreach (['{{recent#1|noheading}}','{{recent|noheading}}'] as $command) {
  $withoutHeading=$parser->toHtml("Intro\n".$command);
  check(!str_contains($withoutHeading,'<h2>')&&str_contains($withoutHeading,'href="/new"'),'Noheading hides only heading');
 }
 check(str_contains($parser->toHtml('{{recent#1}}'),'<h2>Senast ändrat</h2>'),'Default heading remains');
 foreach (['recent', 'tag-[projekt]'] as $macro) {
  $default=$parser->toHtml('{{'.$macro.'}}');
  check(str_contains($default,'wiki-page-list--list')&&str_contains($default,'<ul>'),'Default is bullet list');
  foreach (['list','numbered','compact','cards'] as $style) {
   $styled=$parser->toHtml("Intro\n{{".$macro.'#10|'.$style.'|noheading}}');
   check(str_contains($styled,'wiki-page-list--'.$style),'Selected layout renders');
   check(str_contains($styled,$style==='numbered'?'<ol>':'<ul>'),'Correct list element');
   check(!str_contains($styled,'<h2>')&&!str_contains($styled,'Secret'),'Heading hidden and private pages excluded');
   check(str_contains($parser->toHtml('{{'.$macro.'|noheading|'.$style.'}}'),'wiki-page-list--'.$style),'Flags work in either order');
   check(!str_contains($parser->toHtml("```md\n{{".$macro.'|'.$style."}}\n```"),'wiki-recent'),'Styled code examples stay literal');
  }
 }
 check(str_contains($parser->toHtml('{{recent|cards}}'),'href="/old"'),'Layout without count preserves default count');
 echo "PASS recent pages order, count, authorization and literal code\n";
}finally{foreach(glob($dir.'/*.md') as $path)unlink($path);rmdir($dir);}
