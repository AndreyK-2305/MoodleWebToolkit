<?php
declare(strict_types=1);

/** Prove surviving native aliases against their terminal local payload, not their placeholder hash. */
function p6_native_local_alias_payloads(string $filespath, string $directory, array $needed): array {
    $aliases = [];
    foreach (mwt_backup_file_records($filespath) as $node) {
        $id = (int)$node->getAttribute('id');
        if (!isset($needed[$id]) || p5_dom_direct_text($node,'filename') === '.' ||
                p5_dom_direct_text($node,'repositorytype') !== 'local' ||
                p6_backup_nullish(p5_dom_direct_text($node,'repositoryid'))) { continue; }
        $aliases[$id] = p6_local_alias_logical_key(p5_dom_direct_text($node,'contextid'),p5_dom_direct_text($node,'component'),
            p5_dom_direct_text($node,'filearea'),p5_dom_direct_text($node,'itemid'),p5_dom_direct_text($node,'filepath'),p5_dom_direct_text($node,'filename'));
    }
    if (!$aliases) { return []; }
    $scratch = tempnam(sys_get_temp_dir(),'mwt-native-alias-');
    if ($scratch === false) { throw new RuntimeException('NATIVE_ALIAS_INDEX_FAILED'); }
    $db = null;
    try {
        $db = new PDO('sqlite:'.$scratch,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA cache_size=-4096; PRAGMA temp_store=FILE;
            CREATE TABLE nodes(logicalkey TEXT PRIMARY KEY,kind TEXT NOT NULL,referencekey TEXT,contenthash TEXT,bytes TEXT)');
        $insert = $db->prepare('INSERT INTO nodes VALUES(?,?,?,?,?)');$db->beginTransaction();
        foreach (mwt_backup_file_records($filespath) as $node) {
            if (p5_dom_direct_text($node,'filename') === '.') { continue; }
            $key=p6_local_alias_logical_key(p5_dom_direct_text($node,'contextid'),p5_dom_direct_text($node,'component'),
                p5_dom_direct_text($node,'filearea'),p5_dom_direct_text($node,'itemid'),p5_dom_direct_text($node,'filepath'),p5_dom_direct_text($node,'filename'));
            $repository=p5_dom_direct_text($node,'repositorytype');$reference=null;
            $kind=(!p6_backup_nullish($repository)||!p6_backup_nullish(p5_dom_direct_text($node,'reference'))) ? 'external' : 'regular';
            if ($repository==='local') {
                if (p6_backup_nullish(p5_dom_direct_text($node,'repositoryid'))) { $kind='regular'; }
                else {
                    $kind='local';
                    p6_materialize_local_alias_node('/unused-native-alias-proof',$node,
                        static function(string $target) use (&$reference):bool {$reference=$target;return true;});
                }
            }
            $insert->execute([$key,$kind,$reference,p5_dom_direct_text($node,'contenthash'),p5_dom_direct_text($node,'filesize')]);
        }
        $db->commit();$find=$db->prepare('SELECT * FROM nodes WHERE logicalkey=?');$memo=[];$visiting=[];$payloads=[];
        $resolve=static function(string $key,int $depth=0) use (&$resolve,&$memo,&$visiting,&$payloads,$find,$directory):array {
            if (isset($memo[$key])) { return $memo[$key]; }
            if (isset($visiting[$key]) || $depth>100) { throw new RuntimeException('NATIVE_ALIAS_REFERENCE_CYCLE'); }
            $find->execute([$key]);$row=$find->fetch(PDO::FETCH_ASSOC);$find->closeCursor();
            if (!$row || $row['kind']==='external') { throw new RuntimeException('NATIVE_ALIAS_LOCAL_TARGET_UNAVAILABLE'); }
            $visiting[$key]=true;
            if ($row['kind']==='local') {
                $proof=$resolve((string)$row['referencekey'],$depth+1);
            } else {
                $hash=$row['contenthash'];$size=$row['bytes'];
                if (!preg_match('/^[a-f0-9]{40}$/D',(string)$hash) || !preg_match('/^[0-9]+$/D',(string)$size)) {
                    throw new RuntimeException('NATIVE_ALIAS_TARGET_METADATA_INVALID');
                }
                $path=rtrim($directory,'/\\').'/files/'.substr($hash,0,2).'/'.$hash;
                if (!isset($payloads[$hash])) {
                    if (is_link($path) || !is_file($path) || filesize($path)!==(int)$size || hash_file('sha1',$path)!==$hash) {
                        throw new RuntimeException('NATIVE_ALIAS_TARGET_PAYLOAD_INVALID contenthash='.$hash);
                    }
                    $payloads[$hash]=(int)$size;
                } elseif ($payloads[$hash] !== (int)$size) { throw new RuntimeException('NATIVE_ALIAS_TARGET_SIZE_CONFLICT'); }
                $proof=['target_contenthash'=>$hash,'target_filesize'=>(int)$size,'verification'=>'native_local_reference_to_verified_payload'];
            }
            unset($visiting[$key]);return $memo[$key]=$proof;
        };
        $proofs=[];
        foreach ($aliases as $id=>$key) { $proofs[$id]=$resolve($key); }
        return $proofs;
    } finally {
        if ($db !== null && $db->inTransaction()) { $db->rollBack(); }
        unset($insert,$find,$resolve,$db);
        if (is_file($scratch)) { unlink($scratch); }
    }
}
