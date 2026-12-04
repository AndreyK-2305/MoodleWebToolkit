<?php
declare(strict_types=1);
defined('MOODLE_INTERNAL') || die();

function mwt_question_xml_open(string $path): XMLReader {
    $reader = new XMLReader();
    if (!$reader->open($path, null, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new RuntimeException('QUESTION_XML_OPEN_FAILED');
    }
    $reader->setParserProperty(XMLReader::LOADDTD, false);
    $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
    return $reader;
}

function mwt_question_xml_safe_token(XMLReader $reader): void {
    if ($reader->nodeType === XMLReader::DOC_TYPE || $reader->nodeType === XMLReader::ENTITY_REF ||
            ($reader->nodeType === XMLReader::ELEMENT && $reader->namespaceURI !== '')) {
        throw new RuntimeException('QUESTION_XML_UNSUPPORTED_EXTERNAL_OR_NAMESPACED_CONTENT');
    }
}

/** C14N needs an attached root; a detached expanded node canonicalizes empty. */
function mwt_xml_record_node(XMLReader $reader): DOMElement {
    $document = new DOMDocument();
    $node = $reader->expand($document);
    if (!$node instanceof DOMElement) { throw new RuntimeException('METADATA_XML_RECORD_INVALID'); }
    if ($node->parentNode === null) { $document->appendChild($node); }
    return $node;
}

function mwt_question_xml_check_errors(): void {
    foreach (libxml_get_errors() as $error) {
        if ($error->level >= LIBXML_ERR_ERROR) {
            throw new RuntimeException('questions.xml no es XML válido.');
        }
    }
}

/** Same parent/top invariant as the DOM validator, with constant memory. */
function mwt_question_hierarchy_stream(string $path): array {
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $reader = mwt_question_xml_open($path);
    $checked = 0;
    $withQuestions = 0;
    $category = null;
    $stack = [];
    try {
        while ($reader->read()) {
            mwt_question_xml_safe_token($reader);
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $name = $reader->name;
                $stack[$reader->depth] = $name;
                if ($reader->depth === 0 && $name !== 'question_categories') {
                    throw new RuntimeException('QUESTION_XML_UNSUPPORTED_ROOT');
                }
                if ($reader->depth === 1 && $name === 'question_category') {
                    $checked++;
                    $category = ['id'=>$reader->getAttribute('id'), 'parent'=>'',
                        'name'=>'', 'contextid'=>'', 'idnumber'=>'', 'entries'=>0];
                } else if ($category !== null && $reader->depth === 2 &&
                        in_array($name, ['parent','name','contextid','idnumber'], true)) {
                    $category[$name] = trim($reader->readString());
                } else if ($category !== null && $reader->depth === 3 &&
                        (($name === 'question_bank_entry' && ($stack[2] ?? '') === 'question_bank_entries') ||
                         ($name === 'question' && ($stack[2] ?? '') === 'questions'))) {
                    $category['entries']++;
                }
            }
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 1 &&
                    $reader->name === 'question_category' && $category !== null) {
                if ($category['entries'] > 0) {
                    $withQuestions++;
                    if ((int)$category['parent'] === 0) {
                        $code = strtolower(trim($category['name'])) === 'top'
                            ? 'QUESTION_TOP_CATEGORY_DIRECT_ENTRIES_UNRESTORABLE'
                            : 'QUESTION_CATEGORY_PARENT_ZERO_INVALID';
                        throw new RuntimeException($code . ' id=' . $category['id'] .
                            ' contextid=' . $category['contextid'] . ' entries=' . $category['entries'] .
                            '. Repare el banco en el Moodle origen y genere nuevamente el backup.');
                    }
                }
                $category = null;
            }
        }
        mwt_question_xml_check_errors();
        return ['categories_checked'=>$checked, 'categories_with_questions'=>$withQuestions];
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}
