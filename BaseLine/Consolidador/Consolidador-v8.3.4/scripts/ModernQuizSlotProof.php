<?php
declare(strict_types=1);

/** Modern random slots, rather than unused legacy bank surrogates, define quiz cardinality. */
function p6_modern_random_slot_proof(string $directory, string $relative, array $references): ?array {
    if (!preg_match('~^activities/quiz_[0-9]+/quiz\.xml$~D', $relative)) { return null; }
    $path = rtrim($directory, '/\\') . '/' . $relative;
    $reader = mwt_question_xml_open($path); $slots = []; $ids = []; $observed = [];
    try {
        $more = $reader->read();
        while ($more) {
            mwt_question_xml_safe_token($reader);
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->name !== 'question_instance') {
                $more = $reader->read(); continue;
            }
            $node = mwt_xml_record_node($reader);
            $id = p6_legacy_random_positive_id($node->getAttribute('id'), 'question_instance.id');
            $slot = p6_legacy_random_positive_id(p6_legacy_random_direct_text($node, 'slot'), 'question_instance.slot');
            if (isset($slots[$slot]) || isset($ids[$id])) { p6_legacy_random_block('duplicate_quiz_slot', $relative); }
            $slots[$slot] = true; $ids[$id] = true;
            $random = []; $fixed = 0;
            foreach ($node->childNodes as $child) {
                if (!$child instanceof DOMElement) { continue; }
                if ($child->tagName === 'question_set_reference') { $random[] = $child; }
                if ($child->tagName === 'question_reference') { $fixed++; }
            }
            if (count($random) > 1 || ($random && $fixed)) { p6_legacy_random_block('ambiguous_quiz_slot_reference', $relative); }
            if ($random) {
                $ref = $random[0];
                if (p6_legacy_random_direct_text($ref, 'component') !== 'mod_quiz' ||
                        p6_legacy_random_direct_text($ref, 'questionarea') !== 'slot') {
                    p6_legacy_random_block('invalid_quiz_slot_reference', $relative);
                }
                $refid = p6_legacy_random_positive_id($ref->getAttribute('id'), 'question_set_reference.id');
                $contract = p6_legacy_random_filter_contract((string)p6_legacy_random_direct_text($ref, 'filtercondition'));
                if (isset($observed[$refid])) { p6_legacy_random_block('duplicate_quiz_slot_reference', $relative); }
                $observed[$refid] = [$contract['category_id'], $contract['includesubcategories']];
            }
            unset($node); $more = $reader->next();
        }
        mwt_question_xml_check_errors();
    } finally { $reader->close(); }
    if (!$observed) { return null; }
    $expected = [];
    foreach ($references as $reference) {
        if ($reference['path'] !== $relative) { continue; }
        $id = (int)$reference['reference_id'];
        if ($id < 1 || isset($expected[$id])) { p6_legacy_random_block('duplicate_quiz_slot_reference', $relative); }
        $expected[$id] = [$reference['category_id'], $reference['includesubcategories']];
    }
    ksort($expected, SORT_NUMERIC); ksort($observed, SORT_NUMERIC);
    if ($expected !== $observed) { p6_legacy_random_block('quiz_slot_reference_population_mismatch', $relative); }
    return ['proof' => 'modern_quiz_slots', 'quiz_xml' => $relative, 'quiz_xml_sha256' => hash_file('sha256', $path),
        'slots' => count($slots), 'random_slots' => count($observed), 'references_outside_slots' => 0];
}

/** Reused legacy stamps are immaterial only when explicit modern slots own their semantics. */
function p6_modern_random_stamp_conflict_proof(string $directory, array $conflicts): array {
    if (!$conflicts) { return []; }
    $references = p6_question_set_reference_snapshot($directory); $proofs = []; $audit = [];
    foreach ($conflicts as $stamp => $semantics) {
        $referenced = [];
        foreach ($references as $reference) {
            $semantic = $reference['category_id'] . '|' . ($reference['includesubcategories'] ? '1' : '0');
            if (!isset($semantics[$semantic])) { continue; }
            $path = $reference['path'];
            if (!isset($proofs[$path])) {
                $proofs[$path] = p6_modern_random_slot_proof($directory, $path, $references);
            }
            if ($proofs[$path] === null) { p6_legacy_random_block('random_stamp_semantic_conflict', 'stamp=' . $stamp); }
            $referenced[$semantic] = true;
        }
        // With no transported slot evidence, retain the old fail-closed contract.
        if (!$referenced) { p6_legacy_random_block('random_stamp_semantic_conflict', 'stamp=' . $stamp); }
        $audit[] = ['stamp_sha256' => hash('sha256', $stamp), 'semantics' => array_keys($semantics),
            'referenced_semantics' => array_keys($referenced), 'authority' => 'modern_quiz_slots'];
    }
    return ['conflicts' => $audit, 'slot_proofs' => array_values($proofs)];
}
