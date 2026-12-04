<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();

/** Prove derived SCORM content against the bytes of the transported package, never by count alone. */
function p6_scorm_derived_content(string $directory, array $candidates, array $modules): array {
    $packages=[];$hascontent=[];
    foreach ($candidates as $file) {
        if (($file['component']??'')!=='mod_scorm') {continue;}
        $id=(int)$file['_source_module_id'];
        if (($file['filearea']??'')==='content') {$hascontent[$id]=true;}
        if (($file['filearea']??'')==='package') {$packages[$id][]=(int)$file['_file_id'];}
    }
    $needed=[];
    foreach ($packages as $id=>$files) {
        if (!isset($hascontent[$id]) && count($files)===1 && ($modules[$id]['modname']??'')==='scorm') {
            $needed[$files[0]]=$id;
        }
    }
    if (!$needed) {return [];}
    $proofs=[];
    foreach (mwt_backup_file_records($directory.'/files.xml') as $node) {
        $fileid=(int)$node->getAttribute('id');
        if (!isset($needed[$fileid])) {continue;}
        $hash=(string)p5_dom_direct_text($node,'contenthash');
        if (!preg_match('/^[a-f0-9]{40}$/D',$hash)) {throw new RuntimeException('SCORM_PACKAGE_SOURCE_INVALID');}
        $path=$directory.'/files/'.substr($hash,0,2).'/'.$hash;
        if (!is_file($path) || sha1_file($path)!==$hash) {throw new RuntimeException('SCORM_PACKAGE_PAYLOAD_INVALID');}
        $zip=new ZipArchive();
        if ($zip->open($path)!==true) {continue;} // External/unsupported package formats remain strict.
        $rows=[];$seen=[];
        try {
            for ($i=0;$i<$zip->numFiles;$i++) {
                $name=$zip->getNameIndex($i);$stat=$zip->statIndex($i);
                if (!is_string($name) || !is_array($stat) || $name==='' || str_contains($name,"\0") ||
                        str_contains($name,'\\') || str_starts_with($name,'/') ||
                        in_array('..',explode('/',$name),true) || in_array('.',explode('/',$name),true) ||
                        isset($seen[$name])) {throw new RuntimeException('SCORM_PACKAGE_MEMBER_UNSAFE');}
                $seen[$name]=true;
                if (str_ends_with($name,'/')) {continue;}
                $stream=$zip->getStream($name);
                if (!is_resource($stream)) {throw new RuntimeException('SCORM_PACKAGE_MEMBER_UNREADABLE');}
                $digest=hash_init('sha1');
                try {$size=hash_update_stream($digest,$stream);} finally {fclose($stream);}
                if ($size===false || $size!==(int)$stat['size']) {throw new RuntimeException('SCORM_PACKAGE_MEMBER_SIZE_CHANGED');}
                $rows[]=['filepath'=>dirname($name)==='.'?'/':'/'.dirname($name).'/',
                    'filename'=>basename($name),'contenthash'=>hash_final($digest),'filesize'=>$size];
            }
        } finally {$zip->close();}
        $proofs[]=['activity_key'=>$modules[$needed[$fileid]]['module_key'],
            'package_contenthash'=>$hash,'members'=>$rows];
    }
    return $proofs;
}

/** Return only exact derived populations, excluding target-only files or altered bytes. */
function p5_proved_scorm_content_keys(array $expected, array $actual): array {
    $result=[];
    $canonical=static function(array $rows): array {
        $keys=[];
        foreach ($rows as $row) {
            foreach (['filepath','filename','contenthash','filesize'] as $field) {
                if (!array_key_exists($field,$row)) {return [];}
            }
            $keys[]=json_encode([(string)$row['filepath'],(string)$row['filename'],
                (string)$row['contenthash'],(int)$row['filesize']],JSON_THROW_ON_ERROR);
        }
        sort($keys,SORT_STRING);return $keys;
    };
    foreach ($expected['derived_scorm_content']??[] as $proof) {
        $key=$proof['activity_key'];$members=$proof['members']??[];
        if (!$members) {continue;}
        $matches=static fn(array $row): bool => ($row['activity_key']??'')===$key &&
            ($row['component']??'')==='mod_scorm' && ($row['filearea']??'')==='content';
        if (array_filter($expected['relations']['files']??[],$matches)) {continue;}
        $target=array_values(array_filter($actual['scorm_content_payloads']??[],
            static fn(array $row): bool => ($row['activity_key']??'')===$key));
        $relations=array_filter($actual['relations']['files']??[],$matches);
        if (count($relations)!==count($members) || count($target)!==count($members) ||
                $canonical($members)!==$canonical($target)) {continue;}
        // Every derived file must also have a readable payload whose hash was proved during inventory collection.
        foreach ($target as $row) {if (($row['payload_verified']??false)!==true) {continue 2;}}
        $result[$key]=true;
    }
    return array_keys($result);
}
