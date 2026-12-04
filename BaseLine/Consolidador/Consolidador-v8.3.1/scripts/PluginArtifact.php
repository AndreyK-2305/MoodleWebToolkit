<?php
declare(strict_types=1);

/** Read literal publisher release labels without executing version.php. */
function plugin_artifact_release(string $versionText): ?string {
    if (preg_match('/\$plugin->release\s*=\s*([\'\"])([^\'\"]*)\1\s*;/', $versionText, $match)) {
        return $match[2];
    }
    if (preg_match('/\$plugin->release\s*=\s*([0-9]+)\s*;/', $versionText, $match)) {
        return $match[1];
    }
    if (preg_match('/\$plugin->release\s*=/', $versionText)) {
        throw new RuntimeException('PLUGIN_RELEASE_NOT_STATIC');
    }
    return null;
}

/** Resolve only relative aliases to regular files inside the same plugin. */
function plugin_artifact_file_source(string $directory, string $path): string {
    if (!is_link($path)) {
        if (!is_file($path)) {
            throw new RuntimeException('PLUGIN_ARTIFACT_UNSAFE: ' . $path);
        }
        return $path;
    }
    $target = readlink($path);
    $root = realpath($directory);
    $resolved = realpath($path);
    if (!is_string($target) || $target === '' ||
            str_starts_with($target, '/') || preg_match('/^[A-Za-z]:/', $target) ||
            $root === false || $resolved === false || !is_file($resolved) ||
            !str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) ||
            preg_match('~(^|/)\.git(/|$)~', str_replace('\\', '/', substr($resolved, strlen($root) + 1)))) {
        throw new RuntimeException('PLUGIN_ARTIFACT_UNSAFE_LINK: ' . $path);
    }
    return $resolved;
}

/** Preserve the old digest for regular trees; aliases bind target and bytes. */
function plugin_artifact_tree_sha256(string $directory, array $excludedChildren = []): string {
    if (!is_dir($directory) || is_link($directory)) {
        throw new RuntimeException('PLUGIN_ARTIFACT_MISSING_OR_UNSAFE: ' . $directory);
    }
    $entries = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $item) {
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($directory) + 1));
        if (preg_match('~(^|/)\.git(/|$)~', $relative)) {
            continue;
        }
        foreach ($excludedChildren as $child) {
            if ($relative === $child || str_starts_with($relative, $child . '/')) {
                continue 2;
            }
        }
        $source = plugin_artifact_file_source($directory, $item->getPathname());
        $hash = hash_file('sha256', $source);
        $entries[$relative] = $item->isLink()
            ? 'link:' . readlink($item->getPathname()) . "\0" . $hash : $hash;
    }
    ksort($entries, SORT_STRING);
    $input = '';
    foreach ($entries as $name => $hash) {
        $input .= $name . "\0" . $hash . "\0";
    }
    return hash('sha256', $input);
}
