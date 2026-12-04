<?php
declare(strict_types=1);

/** Missing local aliases warn only if neither their own bytes nor a surviving reference chain is available. */
function p6_local_alias_missing_payload_ids(callable $records, array $members): array {
    $todo = [];
    foreach ($records() as $node) {
        if (!$node instanceof DOMElement || trim((string)p5_dom_direct_text($node, 'repositorytype')) !== 'local' ||
                p5_dom_direct_text($node, 'filename') === '.') { continue; }
        $hash = strtolower((string)p5_dom_direct_text($node, 'contenthash'));
        if (preg_match('/^[a-f0-9]{40}$/D', $hash) && isset($members['files/'.substr($hash,0,2).'/'.$hash])) { continue; }
        $id = (int)$node->getAttribute('id');
        if ($id < 1) { throw new RuntimeException('LOCAL_ALIAS_FILE_ID_INVALID'); }
        $todo[$id] = ['key' => p6_local_alias_logical_key(p5_dom_direct_text($node,'contextid'),
            p5_dom_direct_text($node,'component'),p5_dom_direct_text($node,'filearea'),p5_dom_direct_text($node,'itemid'),
            p5_dom_direct_text($node,'filepath'),p5_dom_direct_text($node,'filename')), 'hash' => $hash];
    }
    if (!$todo) { return []; }
    $scratch = tempnam(sys_get_temp_dir(), 'mwt-alias-presence-');
    if ($scratch === false) { throw new RuntimeException('LOCAL_ALIAS_PRESENCE_INDEX_FAILED'); }
    $db = null;
    try {
        $db = new PDO('sqlite:'.$scratch,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA cache_size=-4096; PRAGMA temp_store=FILE; CREATE TABLE nodes(logicalkey TEXT PRIMARY KEY, kind TEXT NOT NULL, referencekey TEXT, payload INTEGER NOT NULL)');
        $insert = $db->prepare('INSERT INTO nodes VALUES(?,?,?,?)'); $db->beginTransaction();
        foreach ($records() as $node) {
            if (!$node instanceof DOMElement) { continue; }
            $key = p6_local_alias_logical_key(p5_dom_direct_text($node,'contextid'),p5_dom_direct_text($node,'component'),
                p5_dom_direct_text($node,'filearea'),p5_dom_direct_text($node,'itemid'),p5_dom_direct_text($node,'filepath'),p5_dom_direct_text($node,'filename'));
            $hash = strtolower((string)p5_dom_direct_text($node,'contenthash')); $reference = null;
            $repository = trim((string)p5_dom_direct_text($node,'repositorytype'));
            $kind = (!p6_backup_nullish($repository) || !p6_backup_nullish(p5_dom_direct_text($node,'reference'))) ? 'remote' : 'regular';
            if ($repository === 'local') {
                if (p6_backup_nullish(p5_dom_direct_text($node,'repositoryid'))) { $kind = 'regular'; }
                else {
                    $kind = 'local';
                    // The existing CLI parser validates the packed reference, without modifying the node.
                    p6_materialize_local_alias_node('/unused-alias-presence-probe', $node,
                        static function(string $target) use (&$reference): bool { $reference = $target; return true; });
                }
            }
            $present = p5_dom_direct_text($node,'filename') !== '.' && preg_match('/^[a-f0-9]{40}$/D',$hash) &&
                isset($members['files/'.substr($hash,0,2).'/'.$hash]);
            $insert->execute([$key,$kind,$reference,$present?1:0]);
        }
        $db->commit();$find=$db->prepare('SELECT * FROM nodes WHERE logicalkey=?');$memo=[];$visiting=[];
        $available = static function(string $key, int $depth = 0) use (&$available,&$memo,&$visiting,$find): bool {
            if (array_key_exists($key,$memo)) { return $memo[$key]; }
            if (isset($visiting[$key]) || $depth > 100) { return false; }
            $find->execute([$key]);$row=$find->fetch(PDO::FETCH_ASSOC);$find->closeCursor();
            if (!$row) { return $memo[$key]=false; }
            if ((int)$row['payload']===1 || $row['kind']==='remote') { return $memo[$key]=true; }
            $visiting[$key]=true;
            $result=$row['kind']==='local' && is_string($row['referencekey']) && $available($row['referencekey'],$depth+1);
            unset($visiting[$key]);return $memo[$key]=$result;
        };
        $missing=[];
        foreach ($todo as $id=>$row) {
            if (!$available($row['key'])) {
                if (!preg_match('/^[a-f0-9]{40}$/D',$row['hash'])) { throw new RuntimeException('LOCAL_ALIAS_CONTENTHASH_INVALID file_id='.$id); }
                $missing[$id]=true;
            }
        }
        return $missing;
    } finally {
        if ($db !== null && $db->inTransaction()) { $db->rollBack(); }
        unset($insert,$find,$available,$db);
        if (is_file($scratch)) { unlink($scratch); }
    }
}
