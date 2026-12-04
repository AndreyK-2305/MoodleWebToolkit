<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();
require_once __DIR__ . '/QuestionXmlStream.php';

function p6_stream_id_lookup(PDO $db, string $table): callable {
    if (!in_array($table, ['questions', 'entries'], true)) { throw new LogicException('Invalid scratch table'); }
    $query = $db->prepare('SELECT 1 FROM ' . $table . ' WHERE id=?');
    return static function(string $id) use ($query): bool {
        if (!ctype_digit($id) || (string)(int)$id !== $id) { return false; }
        $query->execute([(int)$id]);
        $found = $query->fetchColumn() !== false;
        $query->closeCursor();
        return $found;
    };
}

/** Expand one question, never an entire category or question-bank entry. */
function p6_stream_question_node(XMLReader $reader): DOMElement {
    return mwt_xml_record_node($reader);
}

function p6_stream_question_digest($digest, DOMElement $node): void {
    $canonical = $node->C14N();
    if ($canonical === false) { p6_legacy_random_block('questions_scan_failed'); }
    hash_update($digest, strlen($canonical) . ':' . $canonical);
}

function p6_stream_collect_random(string $path, PDO $db): array {
    $reader = mwt_question_xml_open($path);
    $insertQuestion = $db->prepare('INSERT INTO questions VALUES(?,?,?)');
    $insertEntry = $db->prepare('INSERT INTO entries VALUES(?,?,?,?)');
    $insertStamp = $db->prepare('INSERT OR IGNORE INTO stamps VALUES(?,?)');
    $insertSemantic = $db->prepare('INSERT OR IGNORE INTO stamp_semantics VALUES(?,?)');
    $category = null;
    $entry = null;
    $nonrandom = 0;
    $digest = hash_init('sha256');
    try {
        $more = $reader->read();
        while ($more) {
            mwt_question_xml_safe_token($reader);
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->depth === 0 && $reader->name !== 'question_categories') {
                    p6_legacy_random_block('questions_scan_failed');
                }
                if ($reader->name === 'question_category' && $reader->depth === 1) {
                    $category = p6_legacy_random_positive_id($reader->getAttribute('id'), 'question_category.id');
                } else if ($reader->name === 'question_bank_entry') {
                    if ($category === null || $reader->depth !== 3 || $entry !== null) {
                        p6_legacy_random_block('missing_question_bank_entry');
                    }
                    $entry = ['id'=>$reader->getAttribute('id'), 'random'=>0, 'nonrandom'=>0, 'include'=>null];
                    if ($reader->isEmptyElement) { $entry = null; }
                } else if ($reader->name === 'question') {
                    $node = p6_stream_question_node($reader);
                    $type = p6_legacy_random_direct_text($node, 'qtype');
                    foreach ($node->getElementsByTagName('question') as $nested) {
                        if ($type === 'random' || p6_legacy_random_direct_text($nested,'qtype') === 'random') {
                            p6_legacy_random_block('mixed_question_bank_entry');
                        }
                    }
                    if ($type === 'random') {
                        if ($category === null || $entry === null) { p6_legacy_random_block('missing_question_bank_entry'); }
                        $id = p6_legacy_random_positive_id($node->getAttribute('id'), 'question.id');
                        $entryid = p6_legacy_random_positive_id($entry['id'], 'question_bank_entry.id');
                        $stamp = p6_legacy_random_direct_text($node, 'stamp');
                        if ($stamp === null || trim($stamp) === '') { p6_legacy_random_block('missing_random_stamp', 'question_id=' . $id); }
                        $include = p6_legacy_random_direct_text($node, 'questiontext');
                        if (!in_array($include, ['0','1'], true)) { p6_legacy_random_block('legacy_random_semantics_invalid', 'question_id=' . $id); }
                        if ($entry['include'] !== null && $entry['include'] !== $include) { p6_legacy_random_block('mixed_question_bank_entry'); }
                        $entry['include'] = $include;
                        $entry['random']++;
                        try { $insertQuestion->execute([$id,$entryid,$stamp]); }
                        catch (PDOException $error) {
                            if ($error->getCode() !== '23000') { throw $error; }
                            p6_legacy_random_block('duplicate_question_id', (string)$id);
                        }
                        $semantic = $category . '|' . $include;
                        $insertStamp->execute([$stamp,$semantic]);
                        $insertSemantic->execute([$stamp,$semantic]);
                    } else {
                        if ($entry !== null) { $entry['nonrandom']++; }
                        $nonrandom++;
                        p6_stream_question_digest($digest, $node);
                    }
                    unset($node);
                    $more = $reader->next();
                    continue;
                }
            } else if ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->name === 'question_bank_entry' && $reader->depth === 3 && $entry !== null) {
                    if ($entry['random'] > 0) {
                        if ($entry['nonrandom'] > 0) { p6_legacy_random_block('mixed_question_bank_entry'); }
                        $id = p6_legacy_random_positive_id($entry['id'], 'question_bank_entry.id');
                        try { $insertEntry->execute([$id,$category,(int)$entry['include'],$entry['random']]); }
                        catch (PDOException $error) {
                            if ($error->getCode() !== '23000') { throw $error; }
                            p6_legacy_random_block('duplicate_entry_id', (string)$id);
                        }
                    }
                    $entry = null;
                } else if ($reader->name === 'question_category' && $reader->depth === 1) {
                    $category = null;
                }
            }
            $more = $reader->read();
        }
        mwt_question_xml_check_errors();
        if ($db->query('SELECT 1 FROM questions q WHERE NOT EXISTS(SELECT 1 FROM entries e WHERE e.id=q.entryid) LIMIT 1')->fetchColumn()) {
            p6_legacy_random_block('missing_question_bank_entry');
        }
        return ['nonrandom_count'=>$nonrandom, 'nonrandom_sha256'=>hash_final($digest)];
    } finally { $reader->close(); }
}

/** Copy XML tokens, omitting only entries already covered by the semantic proof. */
function p6_stream_filter_random(string $source, string $temporary, PDO $db): void {
    $contains = p6_stream_id_lookup($db, 'entries');
    $reader = mwt_question_xml_open($source);
    $writer = new XMLWriter();
    if (!$writer->openUri($temporary)) { throw new RuntimeException('QUESTION_XML_WRITE_FAILED'); }
    $writer->startDocument('1.0', 'UTF-8');
    $parents = [];
    try {
        $more = $reader->read();
        while ($more) {
            mwt_question_xml_safe_token($reader);
            switch ($reader->nodeType) {
                case XMLReader::ELEMENT:
                    $parents[$reader->depth] = $reader->name;
                    if ($reader->name === 'question_bank_entry' && $contains((string)$reader->getAttribute('id'))) {
                        $more = $reader->next();
                        continue 2;
                    }
                    $writer->startElement($reader->name);
                    if ($reader->moveToFirstAttribute()) {
                        do { $writer->writeAttribute($reader->name, $reader->value); } while ($reader->moveToNextAttribute());
                        $reader->moveToElement();
                    }
                    if ($reader->isEmptyElement) { $writer->endElement(); }
                    break;
                case XMLReader::END_ELEMENT: $writer->fullEndElement(); break;
                case XMLReader::TEXT: $writer->text($reader->value); break;
                case XMLReader::CDATA: $writer->writeCdata($reader->value); break;
                case XMLReader::WHITESPACE:
                case XMLReader::SIGNIFICANT_WHITESPACE:
                    // Removed entries must not merge megabytes of indentation into one parser-limited text node.
                    // Only inter-entry formatting is omitted; all academic question subtrees remain unchanged.
                    if ($reader->depth !== 3 || ($parents[2] ?? '') !== 'question_bank_entries') {
                        $writer->writeRaw($reader->value);
                    }
                    break;
                case XMLReader::COMMENT: $writer->writeComment($reader->value); break;
                case XMLReader::PI: $writer->writePi($reader->name,$reader->value); break;
            }
            $more = $reader->read();
        }
        mwt_question_xml_check_errors();
        $writer->endDocument();
        $writer->flush();
    } finally { $reader->close(); unset($writer); }
}

function p6_stream_verify_questions(string $path, PDO $db, array $before): void {
    $question = p6_stream_id_lookup($db, 'questions');
    $entry = p6_stream_id_lookup($db, 'entries');
    $reader = mwt_question_xml_open($path);
    $count = 0;
    $digest = hash_init('sha256');
    try {
        $more = $reader->read();
        while ($more) {
            mwt_question_xml_safe_token($reader);
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'question_bank_entry' &&
                    $entry((string)$reader->getAttribute('id'))) { p6_legacy_random_block('post_normalization_entry_present'); }
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'question') {
                if ($question((string)$reader->getAttribute('id'))) { p6_legacy_random_block('post_normalization_question_present'); }
                $node = p6_stream_question_node($reader);
                p6_stream_question_digest($digest,$node);
                $count++;
                unset($node);
                $more = $reader->next();
                continue;
            }
            $more = $reader->read();
        }
        mwt_question_xml_check_errors();
        if ($count !== $before['nonrandom_count'] || hash_final($digest) !== $before['nonrandom_sha256']) {
            p6_legacy_random_block('nonrandom_question_content_changed');
        }
    } finally { $reader->close(); }
}

function p6_stream_identifier_audit(PDO $db, string $sourceHash, array $counts): array {
    global $CFG;
    $inline = [];
    foreach (['questions'=>'id','entries'=>'id','stamps'=>'stamp'] as $table=>$column) {
        $inline[$table] = $counts[$table] <= 10000
            ? $db->query('SELECT ' . $column . ' FROM ' . $table . ' ORDER BY ' . $column)->fetchAll(PDO::FETCH_COLUMN) : [];
    }
    $evidence = null;
    if (max($counts) > 10000) {
        if (empty($CFG->dataroot)) { throw new RuntimeException('QUESTION_IDENTIFIER_EVIDENCE_DATAROOT_MISSING'); }
        $root = $CFG->dataroot . '/mwt-normalization-audits';
        if (is_link($root) || (!is_dir($root) && !mkdir($root,0770,true))) { throw new RuntimeException('QUESTION_IDENTIFIER_EVIDENCE_UNSAFE'); }
        $path = $root . '/' . $sourceHash . '.jsonl';
        $temporary = tempnam($root,'.identifiers-');
        $output = fopen($temporary,'wb');
        if ($output === false) { throw new RuntimeException('QUESTION_IDENTIFIER_EVIDENCE_WRITE_FAILED'); }
        try {
            $write = static function(array $row) use ($output): void {
                $line = json_encode($row,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($output,$line) !== strlen($line)) { throw new RuntimeException('QUESTION_IDENTIFIER_EVIDENCE_WRITE_FAILED'); }
            };
            $write(['schema_version'=>'1.0','source_questions_sha256'=>$sourceHash,'counts'=>$counts]);
            foreach (['questions','entries','stamps'] as $table) {
                foreach ($db->query('SELECT * FROM ' . $table . ' ORDER BY ' . ($table === 'stamps' ? 'stamp' : 'id')) as $row) {
                    $write(['kind'=>$table,'record'=>array_filter($row,static fn($key)=>is_string($key),ARRAY_FILTER_USE_KEY)]);
                }
            }
            fflush($output);
            if (function_exists('fsync') && !fsync($output)) { throw new RuntimeException('QUESTION_IDENTIFIER_EVIDENCE_SYNC_FAILED'); }
        } finally { fclose($output); }
        $hash = hash_file('sha256',$temporary);
        if (is_link($path) || (is_file($path) && hash_file('sha256',$path) !== $hash)) {
            unlink($temporary);
            throw new RuntimeException('QUESTION_IDENTIFIER_EVIDENCE_CHANGED');
        }
        if (!rename($temporary,$path)) { throw new RuntimeException('QUESTION_IDENTIFIER_EVIDENCE_WRITE_FAILED'); }
        chmod($path,0640);
        $evidence = ['schema_version'=>'1.0','file'=>$path,'bytes'=>filesize($path),'sha256'=>$hash,
            'source_questions_sha256'=>$sourceHash,'counts'=>$counts];
    }
    return [array_map('intval',$inline['questions']),array_map('intval',$inline['entries']),$inline['stamps'],$evidence];
}

/** Bounded-memory counterpart to the small-file DOM path, with identical proof. */
function p6_normalize_legacy_random_questions_stream(string $directory): array {
    $path = rtrim($directory,'/\\') . '/questions.xml';
    $before = hash_file('sha256',$path);
    $scratch = tempnam(dirname($path),'.random-index-');
    $temporary = tempnam(dirname($path),'.questions-normalized-');
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $db = new PDO('sqlite:' . $scratch,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA cache_size=-4096; PRAGMA temp_store=FILE;
        CREATE TABLE questions(id INTEGER PRIMARY KEY,entryid INTEGER NOT NULL,stamp TEXT NOT NULL);
        CREATE TABLE entries(id INTEGER PRIMARY KEY,category INTEGER NOT NULL,inc INTEGER NOT NULL,randomcount INTEGER NOT NULL);
        CREATE TABLE stamps(stamp TEXT PRIMARY KEY,semantic TEXT NOT NULL);
        CREATE TABLE stamp_semantics(stamp TEXT NOT NULL,semantic TEXT NOT NULL,PRIMARY KEY(stamp,semantic))');
    try {
        $db->beginTransaction();
        $academic = p6_stream_collect_random($path,$db);
        $db->commit();
        $conflicts = [];
        foreach ($db->query('SELECT stamp,semantic FROM stamp_semantics WHERE stamp IN (SELECT stamp FROM stamp_semantics GROUP BY stamp HAVING COUNT(*)>1)') as $row) {
            $conflicts[$row['stamp']][$row['semantic']] = true;
        }
        $counts = [];
        foreach (['questions','entries','stamps'] as $table) { $counts[$table] = (int)$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(); }
        $expected = [];
        foreach ($db->query('SELECT semantic,COUNT(*) AS n FROM stamp_semantics GROUP BY semantic') as $row) { $expected[$row['semantic']] = (int)$row['n']; }
        $setReferences = [];
        $verified = 0;
        $cardinality = [];
        $orphan = [];
        $orphanRows = 0;
        $orphanEntries = 0;
        $evidence = null;
        $ids = $entryids = $stamps = [];
        if ($counts['questions'] > 0) {
            $references = p6_legacy_random_active_references($directory,
                p6_stream_id_lookup($db,'questions'),p6_stream_id_lookup($db,'entries'),true);
            if ($references) { p6_legacy_random_block('active_question_reference',$references[0]['path'] . ':' . $references[0]['field']); }
            $stampproof = p6_modern_random_stamp_conflict_proof($directory,$conflicts);
            [$setReferences,$verified,$cardinality,$orphan] = p6_legacy_random_verify_reference_counts($directory,$expected);
            $orphanQuery = $db->prepare('SELECT COUNT(*),COALESCE(SUM(randomcount),0) FROM entries WHERE category=? AND inc=?');
            foreach ($orphan as $semantic=>$unused) {
                [$category,$include] = explode('|',$semantic);
                $orphanQuery->execute([(int)$category,(int)$include]);
                [$entryCount,$rowCount] = $orphanQuery->fetch(PDO::FETCH_NUM);
                $orphanEntries += (int)$entryCount;
                $orphanRows += (int)$rowCount;
                $orphanQuery->closeCursor();
            }
            p6_stream_filter_random($path,$temporary,$db);
            p6_stream_verify_questions($temporary,$db,$academic);
            p5_validate_backup_question_hierarchy($temporary);
            p6_assert_question_set_reference_invariant($setReferences,p6_question_set_reference_snapshot($directory));
            [$ids,$entryids,$stamps,$evidence] = p6_stream_identifier_audit($db,$before,$counts);
            $mode = fileperms($path);
            if ($mode !== false) { chmod($temporary,$mode & 0777); }
            $stream = fopen($temporary,'rb');
            if ($stream === false || (function_exists('fsync') && !fsync($stream))) { throw new RuntimeException('QUESTION_XML_SYNC_FAILED'); }
            fclose($stream);
            if (!rename($temporary,$path)) { throw new RuntimeException('QUESTION_XML_WRITE_FAILED'); }
        } else { p5_validate_backup_question_hierarchy($path); }
        $categories = array_map('intval',$db->query('SELECT DISTINCT category FROM entries ORDER BY category')->fetchAll(PDO::FETCH_COLUMN));
        $formats = array_values(array_unique(array_column($setReferences,'filter_format')));
        sort($formats,SORT_STRING);
        return [
            'questions_xml_sha256_before'=>$before,'questions_xml_sha256_after'=>hash_file('sha256',$path),
            'legacy_random_detected'=>$counts['questions'],'legacy_random_removed'=>$counts['questions'],
            'legacy_random_entries_removed'=>$counts['entries'],'legacy_random_question_ids'=>$ids,
            'legacy_random_entry_ids'=>$entryids,'legacy_random_category_ids'=>$categories,
            'legacy_random_physical_rows'=>$counts['questions'],'legacy_random_logical_stamps'=>$counts['stamps'],
            'legacy_random_stamps'=>$stamps,'legacy_random_set_references_verified'=>$verified,
            'legacy_random_stamp_conflict_proof'=>$stampproof ?? [],
            'legacy_random_set_reference_cardinality_by_quiz'=>$cardinality,
            'legacy_random_orphan_physical_rows'=>$orphanRows,'legacy_random_orphan_entries'=>$orphanEntries,
            'legacy_random_orphan_semantics'=>$orphan,'legacy_random_filter_formats'=>$formats,
            'legacy_random_normalization_status'=>$counts['questions'] ? 'normalized' : 'not_required',
            'legacy_random_identifier_evidence'=>$evidence,
            'legacy_random_identifiers_inline_complete'=>max($counts)<=10000,
            'normalization_implementation'=>'xmlreader_sqlite_stream',
            'nonrandom_questions_verified'=>$academic,
        ];
    } finally {
        if ($db->inTransaction()) { $db->rollBack(); }
        unset($db);
        if (is_file($scratch)) { unlink($scratch); }
        if (is_file($temporary)) { unlink($temporary); }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}
