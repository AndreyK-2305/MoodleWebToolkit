<?php
declare(strict_types=1);
define('MOODLE_INTERNAL', true);
require_once __DIR__ . '/../scripts/phase6-legacy-block-review.php';
require_once __DIR__ . '/../scripts/v8-plugin-catalog.php';
function expect_review(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}
$root = sys_get_temp_dir() . '/mwt-legacy-review-' . bin2hex(random_bytes(8));
$tree = $root . '/extract';
mkdir($tree . '/course/blocks/progress_123', 0770, true);
mkdir($tree . '/course/blocks/completion_progress_456', 0770, true);
$xml = '<block id="123" version="2016081800"><blockname>progress</blockname><configdata>original</configdata></block>';
file_put_contents($tree . '/course/blocks/progress_123/block.xml', $xml);
file_put_contents($tree . '/course/blocks/progress_123/roles.xml', '<roles/>');
file_put_contents($tree . '/course/blocks/completion_progress_456/block.xml', '<block id="456"><blockname>completion_progress</blockname></block>');
file_put_contents($tree . '/questions.xml', '<questions>academic-content</questions>');
file_put_contents($root . '/original.mbz', 'immutable sealed source');
$questions = hash_file('sha256', $tree . '/questions.xml');
$archive = hash_file('sha256', $root . '/original.mbz');
$evidence = p6_preserve_legacy_progress_blocks($tree, $root . '/persistent-review');
expect_review(count($evidence) === 1 && $evidence[0]['manual_review_required'], 'legacy block is explicitly pending manual review');
expect_review(file_get_contents($root . '/persistent-review/course/blocks/progress_123/block.xml') === $xml, 'exact original configuration survives');
expect_review(!is_dir($tree . '/course/blocks/progress_123'), 'legacy code is not required by the temporary restore');
expect_review(is_file($tree . '/course/blocks/completion_progress_456/block.xml'), 'current blocks are preserved');
expect_review(hash_file('sha256', $tree . '/questions.xml') === $questions && hash_file('sha256', $root . '/original.mbz') === $archive, 'academic payload and sealed original stay unchanged');
expect_review(p6_preserve_legacy_progress_blocks($tree, $root . '/persistent-review') === [], 'empty retry is safe');
mkdir($tree . '/course/blocks/progress_123');
file_put_contents($tree . '/course/blocks/progress_123/block.xml', str_replace('2016081800', '2026010100', $xml));
$rejected = false;
try { p6_preserve_legacy_progress_blocks($tree, $root . '/persistent-review'); }
catch (RuntimeException $error) { $rejected = str_contains($error->getMessage(), 'UNSUPPORTED'); }
expect_review($rejected && is_file($tree . '/course/blocks/progress_123/block.xml'), 'unknown legacy version cannot be silently omitted');

$catalog = v8c_read_json(__DIR__ . '/../config/plugin-compatibility-catalog.json');
$policy = v8c_read_json(__DIR__ . '/../config/plugin-legacy-policy.json');
$resolution = ['source_id'=>'sistemas', 'source_requirement'=>'block_progress'] + $policy['rules']['block_progress'];
$needs = ['original_compatibility_needs'=>[
    ['source_id'=>'sistemas','component'=>'block_progress','source_version'=>'2016081800'],
    ['source_id'=>'other','component'=>'block_progress','source_version'=>'unknown'],
], 'legacy_component_resolutions'=>[$resolution]];
$lock = v8c_resolve($catalog, $needs, str_repeat('a',64));
expect_review(in_array('block_completion_progress', array_column($lock['plugins'],'component')), 'current component selected');
expect_review(count($lock['unknown_plugins']) === 1 && $lock['unknown_plugins'][0]['required_by'][0]['source_id'] === 'other', 'unresolved source remains blocking');
$needs['legacy_component_resolutions'][0]['target_component'] = 'qtype_multichoice';
$rejected = false;
try { v8c_resolve($catalog, $needs, str_repeat('a',64)); }
catch (V8CatalogException) { $rejected = true; }
expect_review($rejected, 'arbitrary substitutions are rejected');
echo "LEGACY_BLOCK_REVIEW_TESTS_OK\n";
