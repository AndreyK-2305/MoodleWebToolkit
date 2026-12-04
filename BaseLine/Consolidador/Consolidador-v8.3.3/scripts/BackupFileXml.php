<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();
require_once __DIR__ . '/QuestionXmlStream.php';

/** One independent DOM fragment at a time, including duplicate file records. */
function mwt_backup_file_records(string $path): Generator {
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = mwt_question_xml_open($path);
    try {
        $more = $reader->read();
        while ($more) {
            mwt_question_xml_safe_token($reader);
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0 && $reader->name !== 'files') {
                throw new RuntimeException('FILE_XML_UNSUPPORTED_ROOT');
            }
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1 && $reader->name === 'file') {
                $node = mwt_xml_record_node($reader);
                yield $node;
                unset($node);
                $more = $reader->next();
                continue;
            }
            $more = $reader->read();
        }
        mwt_question_xml_check_errors();
    } finally {
        $reader->close(); libxml_clear_errors(); libxml_use_internal_errors($previous);
    }
}

/** Rewrite only a disposable extraction; verify every emitted file record. */
function mwt_backup_file_transform(string $path, callable $transform, ?callable $assertBeforeCommit = null): array {
    $temporary = tempnam(dirname($path),'.files-normalized-');
    if ($temporary === false) { throw new RuntimeException('FILE_XML_WRITE_FAILED'); }
    $reader = mwt_question_xml_open($path);
    $writer = new XMLWriter();
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $digest = hash_init('sha256');
    $written = 0;
    $changed = 0;
    $removed = 0;
    $ordinal = 0;
    try {
        if (!$writer->openUri($temporary)) { throw new RuntimeException('FILE_XML_WRITE_FAILED'); }
        $writer->startDocument('1.0','UTF-8');
        $more = $reader->read();
        while ($more) {
            mwt_question_xml_safe_token($reader);
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1 && $reader->name === 'file') {
                $node = mwt_xml_record_node($reader);
                $before = $node->C14N();
                $result = $transform($node,++$ordinal);
                if ($result === null) { $removed++; }
                else {
                    if (!$result instanceof DOMElement) { throw new RuntimeException('FILE_XML_TRANSFORM_INVALID'); }
                    $canonical = $result->C14N();
                    if ($canonical === false) { throw new RuntimeException('FILE_XML_TRANSFORM_INVALID'); }
                    hash_update($digest,strlen($canonical) . ':' . $canonical);
                    if ($before !== $canonical) { $changed++; }
                    $writer->writeRaw($result->ownerDocument->saveXML($result));
                    $written++;
                }
                unset($node,$result);
                $more = $reader->next();
                continue;
            }
            switch ($reader->nodeType) {
                case XMLReader::ELEMENT:
                    $writer->startElement($reader->name);
                    if ($reader->moveToFirstAttribute()) {
                        do { $writer->writeAttribute($reader->name,$reader->value); } while ($reader->moveToNextAttribute());
                        $reader->moveToElement();
                    }
                    if ($reader->isEmptyElement) { $writer->endElement(); }
                    break;
                case XMLReader::END_ELEMENT: $writer->fullEndElement(); break;
                case XMLReader::TEXT: $writer->text($reader->value); break;
                case XMLReader::CDATA: $writer->writeCdata($reader->value); break;
                case XMLReader::WHITESPACE:
                case XMLReader::SIGNIFICANT_WHITESPACE: $writer->writeRaw($reader->value); break;
                case XMLReader::COMMENT: $writer->writeComment($reader->value); break;
                case XMLReader::PI: $writer->writePi($reader->name,$reader->value); break;
            }
            $more = $reader->read();
        }
        mwt_question_xml_check_errors();
        $writer->endDocument(); $writer->flush(); unset($writer);
        $expected = hash_final($digest);
        $verification = hash_init('sha256');
        $count = 0;
        foreach (mwt_backup_file_records($temporary) as $node) {
            $canonical = $node->C14N();
            hash_update($verification,strlen($canonical) . ':' . $canonical);
            $count++;
        }
        $actual = hash_final($verification);
        if ($count !== $written || $actual !== $expected) {
            throw new RuntimeException('FILE_XML_TRANSFORM_VERIFICATION_FAILED expected_records=' . $written . ' actual_records=' . $count);
        }
        if ($assertBeforeCommit !== null) { $assertBeforeCommit(); }
        $mode = fileperms($path);
        if ($mode !== false) { chmod($temporary,$mode & 0777); }
        $output = fopen($temporary,'rb');
        if ($output === false || !fsync($output)) { throw new RuntimeException('FILE_XML_SYNC_FAILED'); }
        fclose($output);
        if (!rename($temporary,$path)) { throw new RuntimeException('FILE_XML_WRITE_FAILED'); }
        return ['records_written'=>$written,'records_changed'=>$changed,'records_removed'=>$removed];
    } finally {
        $reader->close(); unset($writer);
        if (is_file($temporary)) { unlink($temporary); }
        libxml_clear_errors(); libxml_use_internal_errors($previous);
    }
}
