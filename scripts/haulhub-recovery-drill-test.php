<?php
declare(strict_types=1);
require __DIR__.'/haulhub-recovery-drill.php';

function rejects(callable $fn): void {
    try { $fn(); } catch (RuntimeException) { return; }
    throw new RuntimeException('Expected rejection.');
}
$id='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$org='bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
$shipment='cccccccc-cccc-4ccc-8ccc-cccccccccccc';
$payload='synthetic backup fixture';
$d=['id'=>$id,'owner_org_id'=>$org,'shipment_id'=>null,'storage_key'=>"$org/$id",'size_bytes'=>strlen($payload),'sha256'=>hash('sha256',$payload)];
$relative=relativeDocument($d);
requireTrue($relative==="haulhub-compliance/$org/$id",'Compliance path mismatch.');
$p=array_replace($d,['shipment_id'=>$shipment,'storage_key'=>"pod/$shipment/$id"]);
requireTrue(relativeDocument($p)==="haulhub-pod/pod/$shipment/$id",'POD path mismatch.');
rejects(fn()=>relativeDocument(array_replace($d,['storage_key'=>'../secret'])));
rejects(fn()=>relativeDocument(array_replace($d,['sha256'=>'invalid'])));
rejects(fn()=>relativeDocument(array_replace($d,['size_bytes'=>0])));
$root=sys_get_temp_dir().'/hh-f4-test-'.bin2hex(random_bytes(8));
try {
    ensureDirectory($root.'/source/'.dirname($relative));
    file_put_contents($root.'/source/'.$relative,$payload);
    copyEvidence($root.'/source',$root.'/backup',[$d]);
    copyEvidence($root.'/backup',$root.'/recovery',[$d]);
    requireTrue(digest($root.'/recovery/'.$relative)===$d['sha256'],'Recovery hash mismatch.');
    rejects(fn()=>copyEvidence($root.'/source',$root.'/backup',[$d]));
    file_put_contents($root.'/backup/'.$relative,str_repeat('x',strlen($payload)));
    rejects(fn()=>verifiedFile($root.'/backup',$relative,$d));
    unlink($root.'/source/'.$relative);
    rejects(fn()=>verifiedFile($root.'/source',$relative,$d));
    requireTrue(!inside($root.'-other/file',$root),'Sibling directory accepted.');
    echo "Recovery helper tests passed: canonical paths, integrity, copies, no overwrite and missing/corrupt evidence.\n";
} finally {
    if (is_dir($root)) {
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { if ($f->isDir()&&!$f->isLink()) rmdir($f->getPathname()); else unlink($f->getPathname()); }
        rmdir($root);
    }
}
