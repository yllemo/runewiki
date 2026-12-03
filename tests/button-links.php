<?php
spl_autoload_register(fn($c)=>require_once __DIR__.'/../core/'.$c.'.php');
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$p=new Parser([]);
foreach(['blue','green','red','purple','gray'] as $color){
 $html=$p->toHtml('{{button:https://example.com?a=1&b=2|Öppna|'.$color.'}}');
 check(str_contains($html,'wiki-button--'.$color)&&str_contains($html,'target="_blank"')&&str_contains($html,'rel="noopener noreferrer"'),'Color and safe new tab');
}
check(str_contains($p->toHtml('{{button:/team/start|Team}}'),'wiki-button--blue'),'Internal URL and default color');
foreach(['javascript:alert(1)','data:text/html,test','//evil.example','/\\evil.example'] as $url)check(!str_contains($p->toHtml('{{button:'.$url.'|Test}}'),'<a '),'Unsafe URL rejected');
check(str_contains($p->toHtml('{{button:/test|<script>alert(1)</script>}}'),'&lt;script&gt;'),'Escaped label');
check(!str_contains($p->toHtml("```\n{{button:/test|Test}}\n```"),'class="wiki-button'),'Fenced code literal');
check(!str_contains($p->toHtml('`{{button:/test|Test}}`'),'class="wiki-button'),'Inline code literal');
check(!str_contains($p->toHtml('{{button:/test|Test|invalid}}'),'<a '),'Unknown color literal');
echo "PASS button palette, new tab, internal paths, URL safety, escaping and literal code\n";
