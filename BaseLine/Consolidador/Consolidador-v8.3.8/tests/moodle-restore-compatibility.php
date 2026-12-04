<?php
declare(strict_types=1);
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once $CFG->dirroot.'/course/lib.php';
require_once $CFG->dirroot.'/backup/util/includes/restore_includes.php';
require_once '/opt/candidate/phase5-lib.php';
require_once '/opt/candidate/phase6-lib.php';

if ($CFG->dbname !== 'regression838') {
    throw new RuntimeException('Run only on the synthetic regression database.');
}
$admin = get_admin();
\core\session\manager::set_user($admin);
$category = core_course_category::get_default();
$suffix = bin2hex(random_bytes(4));
$course = create_course((object)['fullname'=>'Synthetic compatibility '.$suffix,
    'shortname'=>'REG838-'.$suffix,'category'=>$category->id,'format'=>'topics']);
try {
    $inventory = p5_collect_course_inventory((int)$course->id);
    if (!$inventory['sections'] || $inventory['sections'][0]['number']!==0) {
        throw new RuntimeException('Native Moodle section metadata was not collected');
    }
    set_config('enablebadges', 1);
    set_config('badges_allowcoursebadges', 1);
    $DB->insert_record('badge', (object)[
        'name'=>'Synthetic badge','description'=>'Synthetic criteria','type'=>2,'courseid'=>$course->id,
        'timecreated'=>time(),'timemodified'=>time(),'usercreated'=>$admin->id,'usermodified'=>$admin->id,
        'issuername'=>'Synthetic issuer','issuerurl'=>'https://example.invalid','issuercontact'=>'regression@example.invalid',
        'status'=>0,'version'=>'1','message'=>'Synthetic badge awarded','messagesubject'=>'Synthetic badge',
    ]);
    $archive = make_request_directory().'/synthetic.mbz';
    p5_create_course_backup((int)$course->id,$archive);
    foreach ([true,false] as $keepBadges) {
        $folder='reg838_'.bin2hex(random_bytes(6));
        $extracted=$CFG->tempdir.'/backup/'.$folder;
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($archive,$extracted);
        $destination=restore_dbops::create_new_course('Restored '.$folder,$folder,$category->id);
        $controller=null;
        try {
            $controller=new restore_controller($folder,$destination,backup::INTERACTIVE_NO,backup::MODE_GENERAL,
                (int)$admin->id,backup::TARGET_NEW_COURSE);
            if (!$keepBadges) {$controller->get_plan()->get_setting('badges')->set_value(false);}
            if (!$controller->execute_precheck()) {
                throw new RuntimeException('Synthetic native restore precheck did not pass: '.json_encode($controller->get_precheck_results()));
            }
            $controller->execute_plan();
            if ($DB->count_records('badge',['courseid'=>$destination])!==($keepBadges?1:0)) {
                throw new RuntimeException('Native badge mode did not match the choice');
            }
        } finally {
            if ($controller) {$controller->destroy();}
            if (is_dir($extracted)) {fulldelete($extracted);}
            delete_course($destination,false);
        }
    }
    echo "MOODLE_52_BADGES_OK native_preserve=one native_omit=zero\n";
    $module = new stdClass();
    $module->course = $course->id;
    $module->name = 'Synthetic single forum';
    $module->intro = '<p>Synthetic introduction.</p>';
    $module->introformat = FORMAT_HTML;
    $module->type = 'single';
    $module->timemodified = time();
    $forumid = $DB->insert_record('forum', $module);
    $discussionid = $DB->insert_record('forum_discussions', (object)[
        'course'=>$course->id,'forum'=>$forumid,'name'=>$module->name,
        'userid'=>$admin->id,'groupid'=>-1,'timemodified'=>time(),
    ]);
    $postid = $DB->insert_record('forum_posts', (object)[
        'discussion'=>$discussionid,'userid'=>$admin->id,'parent'=>0,
        'subject'=>$module->name,'message'=>$module->intro,'messageformat'=>FORMAT_HTML,
        'created'=>time(),'modified'=>time(),
    ]);
    $DB->set_field('forum_discussions','firstpost',$postid,['id'=>$discussionid]);
    $proof = p5_collect_single_forum_starters($DB, (int)$course->id, [$forumid=>['module_key'=>'forum|test']]);
    if (count($proof)!==1) {throw new RuntimeException('Moodle DB did not recognize the exact intro starter');}
    $DB->set_field('forum_posts','message','Edited content',['id'=>$postid]);
    if (p5_collect_single_forum_starters($DB,(int)$course->id,[$forumid=>['module_key'=>'forum|test']])!==[]) {
        throw new RuntimeException('Edited forum content was considered generated');
    }
    $storage = get_file_storage();
    $contextid = (int)context_course::instance($course->id)->id;
    $payload = 'synthetic file storage payload';
    $hash = sha1($payload);
    $root = make_request_directory();
    mkdir($root.'/files/'.substr($hash,0,2),0700,true);
    file_put_contents($root.'/files/'.substr($hash,0,2).'/'.$hash,$payload);
    $doc = new DOMDocument();
    $doc->loadXML('<file id="45"><contenthash>'.$hash.'</contenthash><filesize>'.strlen($payload).
        '</filesize><component>assignsubmission_file</component><filearea>submission_files</filearea>'.
        '<filepath>/</filepath><filename>synthetic.txt</filename></file>');
    $file = p6_preserve_provisional_group_attachment($storage,$doc->documentElement,$contextid,71,$root);
    if ($file->get_userid()!=0 || $file->get_content()!==$payload ||
            !$storage->get_file($contextid,'assignsubmission_file','submission_files',71,'/','synthetic.txt')) {
        throw new RuntimeException('Native Moodle file storage lost mapping or bytes');
    }
    echo "MOODLE_52_REGRESSION_OK actual_db=checked course_inventory=checked native_file_storage=checked\n";
} catch (dml_exception $error) {
    fwrite(STDERR, $error->debuginfo.PHP_EOL);
    throw $error;
} finally {
    if (isset($postid)) {$DB->delete_records('forum_posts',['id'=>$postid]);}
    if (isset($discussionid)) {$DB->delete_records('forum_discussions',['id'=>$discussionid]);}
    if (isset($forumid)) {$DB->delete_records('forum',['id'=>$forumid]);}
    delete_course($course, false);
}
