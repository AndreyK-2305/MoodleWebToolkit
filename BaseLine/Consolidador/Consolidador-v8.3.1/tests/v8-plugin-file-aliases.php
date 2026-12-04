<?php
declare(strict_types=1);
require_once __DIR__ . '/../scripts/v8-plugin-catalog.php';
require_once __DIR__ . '/../docker/verify-plugin-pins.php';

function assert_alias(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('ASSERTION_FAILED: ' . $message);
    }
}
assert_alias(plugin_artifact_release('$plugin->release = 2026042103;') === '2026042103', 'numeric publisher release is an exact label');
assert_alias(plugin_artifact_release('$plugin->release = "5.2";') === '5.2', 'string publisher release is exact');
assert_alias(plugin_artifact_release('$plugin->version = 123;') === null, 'omitted release stays null');

$root = sys_get_temp_dir() . '/mwt-plugin-alias-' . bin2hex(random_bytes(8));
mkdir($root . '/source/docs', 0770, true);
mkdir($root . '/copy', 0770, true);
file_put_contents($root . '/source/CHANGELOG.md', 'immutable publisher documentation');
mkdir($root . '/source/.git', 0770, true);
file_put_contents($root . '/source/.git/config', 'public clone metadata');
symlink('../CHANGELOG.md', $root . '/source/docs/changelog.md');
$hash = v8c_tree_sha256($root . '/source');
assert_alias(pin_tree($root . '/source') === $hash, 'build and runtime share the canonical digest');
v8c_copy_tree($root . '/source', $root . '/copy');
assert_alias(is_link($root . '/copy/docs/changelog.md'), 'publisher relative alias is preserved');
assert_alias(is_file($root . '/copy/.git/config'), 'Git provenance remains verifiable');
assert_alias(v8c_tree_sha256($root . '/copy') === $hash, 'canonical hash preserves all installed bytes');
file_put_contents($root . '/copy/OTHER.md', 'immutable publisher documentation');
$beforeRewire = v8c_tree_sha256($root . '/copy');
unlink($root . '/copy/docs/changelog.md');
symlink('../OTHER.md', $root . '/copy/docs/changelog.md');
assert_alias(v8c_tree_sha256($root . '/copy') !== $beforeRewire, 'digest binds literal alias target even for identical bytes');

foreach (['absolute', 'escape', 'directory', 'git'] as $kind) {
    $candidate = $root . '/' . $kind;
    mkdir($candidate, 0770, true);
    file_put_contents($candidate . '/inside.txt', 'content');
    $target = match ($kind) {
        'absolute' => $candidate . '/inside.txt',
        'escape' => '../source/CHANGELOG.md',
        'directory' => 'folder',
        'git' => '.git/config',
    };
    if ($kind === 'directory') {
        mkdir($candidate . '/folder', 0770, true);
    }
    if ($kind === 'git') {
        mkdir($candidate . '/.git', 0770, true);
        file_put_contents($candidate . '/.git/config', 'private checkout metadata');
    }
    symlink($target, $candidate . '/alias.txt');
    $rejected = false;
    try {
        v8c_tree_sha256($candidate);
    } catch (V8CatalogException $error) {
        $rejected = str_contains($error->getMessage(), 'UNSAFE');
    }
    assert_alias($rejected, $kind . ' alias is rejected');
}

v8c_delete_tree($root . '/escape');
assert_alias(is_file($root . '/source/CHANGELOG.md'), 'cache cleanup never follows an escaping alias');
$catalog = v8c_read_json(__DIR__ . '/../config/plugin-compatibility-catalog.json');
$first = array_key_first($catalog['entries']);
$catalog['entries'][$first]['repository'] = 'https://gitlab.com/drlikm/format_etask.git';
v8c_validate_catalog($catalog);
$catalog['entries'][$first]['repository'] = 'https://gitlab.com.evil.test/drlikm/format_etask.git';
$rejected = false;
try {
    v8c_validate_catalog($catalog);
} catch (V8CatalogException) {
    $rejected = true;
}
assert_alias($rejected, 'repository lookalike host is rejected');
echo "PLUGIN_FILE_ALIASES_TESTS_OK\n";
