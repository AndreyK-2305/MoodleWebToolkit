<?php
declare(strict_types=1);
define('MOODLE_INTERNAL',true);$CFG=(object)['libdir'=>__DIR__.'/fixtures'];
require_once __DIR__.'/../scripts/phase5-lib.php';require_once __DIR__.'/../scripts/phase6-lib.php';
class SyntheticGroupFile {
    public function __construct(public string $path,public array $record) {}
    public function get_contenthash(): string {return sha1_file($this->path);}
    public function get_filesize(): int {return filesize($this->path);}
}
class SyntheticGroupStorage {
    public array $created=[];
    public function create_file_from_pathname(array $record,string $path): SyntheticGroupFile {
        $this->created[]=$record;return new SyntheticGroupFile($path,$record);
    }
}
$root=sys_get_temp_dir().'/group-attachments-838-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    $payload='Synthetic available group submission';$hash=sha1($payload);
    mkdir($root.'/files/'.substr($hash,0,2),0700,true);
    $path=$root.'/files/'.substr($hash,0,2).'/'.$hash;file_put_contents($path,$payload);
    $dom=new DOMDocument();$dom->loadXML('<file id="17"><contenthash>'.$hash.'</contenthash><filesize>'.strlen($payload).
        '</filesize><component>assignsubmission_file</component><filearea>submission_files</filearea>'.
        '<filepath>/</filepath><filename>group.txt</filename><userid>0</userid></file>');
    $node=$dom->documentElement;$storage=new SyntheticGroupStorage();
    $file=p6_preserve_provisional_group_attachment($storage,$node,71,91,$root);
    if ($file->get_contenthash()!==$hash || $storage->created[0]['contextid']!==71 ||
            $storage->created[0]['itemid']!==91 || $storage->created[0]['userid']!==0) {
        throw new RuntimeException('Available payload or proved submission mapping changed');
    }
    file_put_contents($path,str_repeat('x',strlen($payload)));
    try {p6_preserve_provisional_group_attachment($storage,$node,71,91,$root);throw new LogicException('Wrong payload accepted');}
    catch (RuntimeException $e) {if (!str_contains($e->getMessage(),'SOURCE_PAYLOAD_INVALID')) {throw $e;}}
    unlink($path);
    try {p6_preserve_provisional_group_attachment($storage,$node,71,91,$root);throw new LogicException('Missing payload accepted');}
    catch (RuntimeException $e) {if (!str_contains($e->getMessage(),'SOURCE_PAYLOAD_INVALID')) {throw $e;}}
    if (count($storage->created)!==1) {throw new RuntimeException('A rejected recovery wrote target records');}
    echo "GROUP_ATTACHMENT_RECOVERY_838_OK payload=hash_and_size_proved submission=mapped members_created=0 corrupt_or_missing=blocked\n";
} finally {
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($walk as $entry) {$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}
