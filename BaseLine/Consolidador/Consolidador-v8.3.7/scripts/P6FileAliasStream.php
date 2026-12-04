<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();
require_once __DIR__ . '/BackupFileXml.php';

/** Store only local aliases and the reference keys they need, never all files. */
function p6_materialize_local_aliases_stream(string $directory): array {
    $directory = rtrim($directory,'/\\');
    $path = $directory . '/files.xml';
    if (!is_readable($path)) { throw new RuntimeException('LOCAL_ALIAS_MATERIALIZATION_FILES_XML_MISSING'); }
    $scratch = null;
    $auditTemporary = null;
    $db = null;
    $materialized = [];
    $count = 0;
    $evidence = null;
    try {
        $ordinal = 0;
        foreach (mwt_backup_file_records($path) as $node) {
            $ordinal++;
            if (trim((string)p5_dom_direct_text($node,'repositorytype')) !== 'local' ||
                    p6_backup_nullish(p5_dom_direct_text($node,'repositoryid'))) { continue; }
            if ($db === null) {
                $scratch = tempnam($directory,'.alias-index-');
                if ($scratch === false) { throw new RuntimeException('LOCAL_ALIAS_INDEX_WRITE_FAILED'); }
                $db = new PDO('sqlite:' . $scratch,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
                $db->exec('PRAGMA cache_size=-4096; PRAGMA temp_store=FILE;
                    CREATE TABLE aliases(seq INTEGER PRIMARY KEY,xml TEXT NOT NULL,original TEXT NOT NULL);
                    CREATE TABLE refs(logicalkey TEXT PRIMARY KEY,present INTEGER NOT NULL);
                    CREATE TABLE changes(seq INTEGER PRIMARY KEY,xml TEXT NOT NULL,original TEXT NOT NULL)');
                $db->beginTransaction();
                $insertAlias = $db->prepare('INSERT INTO aliases VALUES(?,?,?)');
                $insertRef = $db->prepare('INSERT OR IGNORE INTO refs VALUES(?,0)');
            }
            // This first pass validates/collects packed references without
            // changing a node. Presence is proved by a complete second pass.
            p6_materialize_local_alias_node($directory,$node,
                static function(string $key) use ($insertRef): bool { $insertRef->execute([$key]); return true; });
            $canonical = $node->C14N();
            $insertAlias->execute([$ordinal,$node->ownerDocument->saveXML($node),hash('sha256',$canonical)]);
        }
        if ($db === null) { return ['materialized_count'=>0,'materialized'=>[],'files_xml_changed'=>false]; }
        $db->commit();
        $markPresent = $db->prepare('UPDATE refs SET present=1 WHERE logicalkey=?');
        $db->beginTransaction();
        foreach (mwt_backup_file_records($path) as $node) {
            $key = p6_local_alias_logical_key(p5_dom_direct_text($node,'contextid'),p5_dom_direct_text($node,'component'),
                p5_dom_direct_text($node,'filearea'),p5_dom_direct_text($node,'itemid'),
                p5_dom_direct_text($node,'filepath'),p5_dom_direct_text($node,'filename'));
            $markPresent->execute([$key]);
        }
        $db->commit();
        $present = $db->prepare('SELECT present FROM refs WHERE logicalkey=?');
        $change = $db->prepare('INSERT INTO changes VALUES(?,?,?)');
        $auditTemporary = tempnam($directory,'.alias-evidence-');
        $output = fopen($auditTemporary,'wb');
        if ($output === false) { throw new RuntimeException('LOCAL_ALIAS_AUDIT_WRITE_FAILED'); }
        try {
            $db->beginTransaction();
            foreach ($db->query('SELECT * FROM aliases ORDER BY seq') as $row) {
                $dom = new DOMDocument();
                if (!$dom->loadXML($row['xml'],LIBXML_NONET)) { throw new RuntimeException('LOCAL_ALIAS_INDEX_INVALID'); }
                $node = $dom->documentElement;
                $result = p6_materialize_local_alias_node($directory,$node,
                    static function(string $key) use ($present): bool {
                        $present->execute([$key]); $found = (int)$present->fetchColumn() === 1; $present->closeCursor(); return $found;
                    });
                if ($result === null) { continue; }
                $count++;
                if ($count <= 10000) { $materialized[] = $result; }
                $line = json_encode($result,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($output,$line) !== strlen($line)) { throw new RuntimeException('LOCAL_ALIAS_AUDIT_WRITE_FAILED'); }
                $change->execute([$row['seq'],$dom->saveXML($node),$row['original']]);
            }
            $db->commit();
            fflush($output);
        } finally { fclose($output); }
        if ($count > 10000) {
            global $CFG;
            if (empty($CFG->dataroot)) { throw new RuntimeException('LOCAL_ALIAS_AUDIT_DATAROOT_MISSING'); }
            $root = $CFG->dataroot . '/mwt-file-alias-audits';
            if (is_link($root) || (!is_dir($root) && !mkdir($root,0770,true))) { throw new RuntimeException('LOCAL_ALIAS_AUDIT_UNSAFE'); }
            $sourceHash = hash_file('sha256',$path);
            $final = $root . '/' . $sourceHash . '.jsonl';
            $stage = tempnam($root,'.aliases-');
            if (!copy($auditTemporary,$stage)) { throw new RuntimeException('LOCAL_ALIAS_AUDIT_WRITE_FAILED'); }
            $hash = hash_file('sha256',$auditTemporary);
            if (hash_file('sha256',$stage) !== $hash || is_link($final) ||
                    (is_file($final) && hash_file('sha256',$final) !== $hash)) { throw new RuntimeException('LOCAL_ALIAS_AUDIT_CHANGED'); }
            if (!rename($stage,$final)) { throw new RuntimeException('LOCAL_ALIAS_AUDIT_WRITE_FAILED'); }
            chmod($final,0640);
            $evidence = ['file'=>$final,'sha256'=>$hash,'bytes'=>filesize($final),'records'=>$count,'source_files_sha256'=>$sourceHash];
            $materialized = [];
        }
        if ($count > 0) {
            $changes = $db->query('SELECT * FROM changes ORDER BY seq');
            $next = $changes->fetch(PDO::FETCH_ASSOC);
            $rewritten = 0;
            mwt_backup_file_transform($path,static function(DOMElement $node,int $ordinal) use ($changes,&$next,&$rewritten): DOMElement {
                if ($next === false || (int)$next['seq'] !== $ordinal) { return $node; }
                if (hash('sha256',$node->C14N()) !== $next['original']) { throw new RuntimeException('LOCAL_ALIAS_SOURCE_CHANGED'); }
                $dom = new DOMDocument();
                if (!$dom->loadXML($next['xml'],LIBXML_NONET)) { throw new RuntimeException('LOCAL_ALIAS_INDEX_INVALID'); }
                $rewritten++; $next = $changes->fetch(PDO::FETCH_ASSOC);
                return $dom->documentElement;
            },static function() use (&$next,&$rewritten,$count): void {
                if ($next !== false || $rewritten !== $count) { throw new RuntimeException('LOCAL_ALIAS_MATERIALIZATION_WRITE_FAILED'); }
            });
        }
        return ['materialized_count'=>$count,'materialized'=>$materialized,'files_xml_changed'=>$count>0,
            'materialized_inline_complete'=>$count<=10000,'materialization_evidence'=>$evidence];
    } finally {
        if ($db !== null && $db->inTransaction()) { $db->rollBack(); }
        unset($db);
        if ($scratch !== null && is_file($scratch)) { unlink($scratch); }
        if ($auditTemporary !== null && is_file($auditTemporary)) { unlink($auditTemporary); }
    }
}
