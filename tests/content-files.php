<?php
spl_autoload_register(fn($c)=>require_once __DIR__.'/../core/'.$c.'.php');
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$root=sys_get_temp_dir().'/wiki-files-'.bin2hex(random_bytes(6));mkdir($root.'/content',0775,true);
try {
 $files=new ContentFiles($root,fn($ns)=>$ns!=='private',new History($root.'/data/history',true));
 $files->mkdir('empty/nested');check(in_array('empty/nested',$files->folders(),true),'Empty folders listed');
 try{$files->mkdir('../outside');throw new LogicException('Unsafe folder accepted');}catch(RuntimeException $expected){}
 $raw="---\ntitle: 'Raw'\n---\n# Original\n";
 $a=$files->write('upload','test.md',$raw,'');check($a['raw']===$raw,'Exact raw upload');
 $b=$files->write('save','test.md',$raw.'Extra',$a['revision']);check($b['raw']===$raw.'Extra','Raw save');
 foreach([fn()=>$files->write('save','test.md','Lost',$a['revision']),fn()=>$files->write('upload','test.md','Overwrite',''),fn()=>$files->read('../secret.md'),fn()=>$files->write('upload','bad.php','Code',''),fn()=>$files->write('upload','private/secret.md','Private','')] as $action){try{$action();throw new LogicException('Unsafe action accepted');}catch(RuntimeException $expected){}}
 $c=$files->write('move','test.md','',$b['revision'],'docs/renamed.md');check(!is_file($root.'/content/test.md')&&$c['raw']===$b['raw'],'Move preserves bytes');
 check($files->listing()===['docs/renamed.md'],'List confined Markdown');
 $deleted=$files->write('delete','docs/renamed.md','',$c['revision']);check($deleted['deleted']&&!is_file($root.'/content/docs/renamed.md'),'Explicit delete');
 $empty=$files->write('upload','empty.md','# Before','');
 try{$files->write('delete','empty.md','','stale');throw new LogicException('Stale delete accepted');}catch(RuntimeException $expected){}
 check(is_file($root.'/content/empty.md'),'Stale delete leaves file');
 check($files->write('save','empty.md','  ',$empty['revision'])['deleted'],'Empty save deletes');
 check(count((new History($root.'/data/history',true))->revisions(new PageId('empty')))===1,'Deletion history');
 check(!is_dir($root.'/content/docs'),'Last deletion removes namespace');
 $files->write('upload','remove/sub/a.md','# A','');
 $files->write('upload','remove/b.md','# B','');
 $result=$files->write('delete_folder','remove','','');
 check($result['count']===2&&!is_dir($root.'/content/remove'),'Recursive namespace deletion');
 check(count((new History($root.'/data/history',true))->revisions(new PageId('remove:sub:a')))===1,'Namespace history preserved');
 foreach(['','../outside','private'] as $name){try{$files->write('delete_folder',$name,'','');throw new LogicException('Unsafe namespace deletion');}catch(RuntimeException $expected){}}
 $files->write('upload','mixed/a.md','# Keep','');file_put_contents($root.'/content/mixed/keep.txt','Keep');
 try{$files->write('delete_folder','mixed','','');throw new LogicException('Non-Markdown deleted');}catch(RuntimeException $expected){}
 check(is_file($root.'/content/mixed/a.md')&&is_file($root.'/content/mixed/keep.txt'),'Preflight preserves mixed contents');
 $files->write('delete_folder','empty','','');check(!is_dir($root.'/content/empty'),'Empty subtree removed');
 $moving=$files->write('upload','moving/nested/a.md','# Move','');
 $files->write('move','moving/nested/a.md','',$moving['revision'],'moved.md');
 check(!is_dir($root.'/content/moving')&&is_dir($root.'/content'),'Move prunes empty parents but preserves root');
 $files->write('upload','article/a.md','# Article','');
 (new PageLoader($root.'/content'))->delete(new PageId('article:a'));
 check(!is_dir($root.'/content/article'),'Article deletion prunes empty parents');
 echo "PASS content files: raw roundtrip, move, stale writes, overwrite, extension, traversal, permissions\n";
}finally{ $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root); }
