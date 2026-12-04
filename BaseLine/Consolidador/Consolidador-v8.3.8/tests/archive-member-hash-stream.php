<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);
$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
require_once __DIR__.'/../scripts/phase5-lib.php';
require_once __DIR__.'/../scripts/phase6-lib.php';
$root=sys_get_temp_dir().'/member-hash-838-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    $stream=fopen($root.'/files.xml','wb');$hash=hash_init('sha256');
    // 48 MiB metadata under a 16 MiB PHP memory limit exercises the original eager-read failure.
    $chunk=str_repeat('x',65536);
    for ($i=0;$i<768;$i++) {fwrite($stream,$chunk);hash_update($hash,$chunk);}fclose($stream);
    $expected=hash_final($hash);
    $zip=new ZipArchive();$zip->open($root.'/source.zip',ZipArchive::CREATE);
    $zip->addFile($root.'/files.xml','files.xml');$zip->close();
    $process=proc_open(['tar','-cf',$root.'/source.tar','-C',$root,'files.xml'],[], $pipes);
    if (!is_resource($process) || proc_close($process)!==0) {throw new RuntimeException('Fixture archive creation failed');}
    foreach (['zip','tar'] as $type) {
        $backup=$root.'/source.'.$type;$index=p6_degradation_archive_index($backup);
        if (p6_degradation_hash_member($backup,$index,'files.xml')!==$expected) {throw new RuntimeException('Wrong streamed hash: '.$type);}
        try {p6_degradation_hash_member($backup,$index,'missing.xml');throw new LogicException('Missing member accepted');}
        catch (RuntimeException $e) {if (!str_starts_with($e->getMessage(),'DEGRADATION_MEMBER_MISSING:')) {throw $e;}}
    }
    echo 'ARCHIVE_MEMBER_STREAM_OK bytes=50331648 formats=zip,tar peak_bytes='.memory_get_peak_usage(true)."\n";
} finally {
    foreach (new FilesystemIterator($root) as $file) {unlink($file->getPathname());}rmdir($root);
}
