<?php
declare(strict_types=1);
require __DIR__ . '/rc23-random-normalization.php';
$root=sys_get_temp_dir().'/modern-random-proof-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    $case=rc23r_fixture($root,'bank-surrogates-are-not-slot-quota',20,20);
    $instances='';
    for($i=1;$i<=10;$i++) {
        $instances.='<question_instance id="'.(9000+$i).'"><slot>'.$i.'</slot><question_set_reference id="'.(7000+$i).'">'.
            '<component>mod_quiz</component><questionarea>slot</questionarea><filtercondition>'.rc23r_filter(866).
            '</filtercondition></question_set_reference></question_instance>';
    }
    mkdir($case.'/activities/quiz_1',0770,true);
    $path=$case.'/activities/quiz_1/quiz.xml';
    $xml='<activity><quiz><question_instances>'.$instances.'</question_instances></quiz></activity>';
    file_put_contents($path,$xml);$before=hash_file('sha256',$path);
    $result=p6_normalize_legacy_random_questions($case);
    rc23r_check($result['legacy_random_removed']===20 && $result['legacy_random_set_references_verified']===10,
        'Modern slots must define their own cardinality without changing a quiz.');
    rc23r_check(hash_file('sha256',$path)===$before &&
        $result['legacy_random_set_reference_cardinality_by_quiz'][0]['cardinality_authority']==='modern_quiz_slots',
        'The full quiz XML must remain byte-identical and the slot proof must be recorded.');
    $bad=rc23r_fixture($root,'duplicate-slot-is-blocking',20,20);mkdir($bad.'/activities/quiz_1',0770,true);
    file_put_contents($bad.'/activities/quiz_1/quiz.xml',str_replace('<slot>2</slot>','<slot>1</slot>',$xml));
    rc23r_block(static fn()=>p6_normalize_legacy_random_questions($bad),'duplicate_quiz_slot');
    $outside=rc23r_fixture($root,'reference-outside-slot-is-blocking',20,20);mkdir($outside.'/activities/quiz_1',0770,true);
    file_put_contents($outside.'/activities/quiz_1/quiz.xml',str_replace('</quiz>',
        '<question_set_reference id="99999"><filtercondition>'.rc23r_filter(866).'</filtercondition></question_set_reference></quiz>',$xml));
    rc23r_block(static fn()=>p6_normalize_legacy_random_questions($outside),'quiz_slot_reference_population_mismatch');
    require_once __DIR__.'/../scripts/P6RandomStream.php';
    $mixed=rc23r_fixture($root,'flat-academic-and-modern-random',20,20);
    $questionxml=file_get_contents($mixed.'/questions.xml');$academic='';
    for($i=1;$i<=176;$i++) {$academic.='<question id="'.(900000+$i).'"><qtype>shortanswer</qtype><questiontext>synthetic '.$i.'</questiontext></question>';}
    file_put_contents($mixed.'/questions.xml',str_replace('</question_categories>',
        '<question_category id="900"><parent>1</parent><name>Academic</name><questions>'.$academic.'</questions></question_category></question_categories>',$questionxml));
    $mixedresult=p6_normalize_legacy_random_questions_stream($mixed);
    rc23r_check($mixedresult['nonrandom_questions_verified']['nonrandom_count']===176,'All flat academic questions must be preserved.');
    $spacing=$root.'/removed-entry-spacing';mkdir($spacing,0770,true);
    $handle=fopen($spacing.'/questions.xml','wb');
    fwrite($handle,'<question_categories><question_category id="866"><parent>1</parent><name>Mixed</name><question_bank_entries>'.
        rc23r_entry(1000000,'<question id="2000000"><qtype>essay</qtype><questiontext>synthetic</questiontext></question>'));
    for($i=0;$i<4000;$i++) {fwrite($handle,str_repeat(' ',2600).rc23r_entry(2000+$i,rc23r_question(3000+$i,'SAME')));}
    fwrite($handle,'</question_bank_entries></question_category><question_category id="900"><parent>1</parent><name>Academic</name><questions>'.
        '<question id="900000"><qtype>shortanswer</qtype><questiontext>preserved after removed bank</questiontext></question>'.
        '</questions></question_category></question_categories>');fclose($handle);
    $spacingresult=p6_normalize_legacy_random_questions_stream($spacing);
    rc23r_check($spacingresult['nonrandom_questions_verified']['nonrandom_count']===2 && filesize($spacing.'/questions.xml')<10000,
        'Formatting between removed entries must not form an oversized text node or hide later academic questions.');
    foreach (['dom', 'stream'] as $implementation) {
        $conflict=$root.'/modern-stamp-conflict-'.$implementation;mkdir($conflict,0770,true);
        file_put_contents($conflict.'/questions.xml','<question_categories>'.
            '<question_category id="866"><parent>1</parent><name>A</name><question_bank_entries>'.
            rc23r_entry(1,rc23r_question(11,'SAME')).'</question_bank_entries></question_category>'.
            '<question_category id="867"><parent>1</parent><name>B</name><question_bank_entries>'.
            rc23r_entry(2,rc23r_question(12,'SAME')).'</question_bank_entries></question_category></question_categories>');
        mkdir($conflict.'/activities/quiz_1',0770,true);
        $quiz='<activity><quiz><question_instances><question_instance id="1"><slot>1</slot>'.
            '<question_set_reference id="1"><component>mod_quiz</component><questionarea>slot</questionarea>'.
            '<filtercondition>'.rc23r_filter(866).'</filtercondition></question_set_reference>'.
            '</question_instance></question_instances></quiz></activity>';
        file_put_contents($conflict.'/activities/quiz_1/quiz.xml',$quiz);
        $result=$implementation==='stream' ? p6_normalize_legacy_random_questions_stream($conflict)
            : p6_normalize_legacy_random_questions($conflict);
        rc23r_check($result['legacy_random_removed']===2 && $result['legacy_random_logical_stamps']===1 &&
            count($result['legacy_random_stamp_conflict_proof']['conflicts'])===1 &&
            file_get_contents($conflict.'/activities/quiz_1/quiz.xml')===$quiz,
            'A reused technical stamp requires an unchanged modern quiz and scoped semantic proof in both paths.');
    }
    echo "MODERN_QUIZ_SLOT_PROOF_OK old_cli_regressions=passed quiz_bytes=unchanged duplicate_slots=blocked unowned_references=blocked stamp_conflicts=modern_proof_only_dom_and_stream\n";
} finally {rc23r_remove($root);}
