<?php

/**
 * Writes the first 10 characters of composer.lock's sha1 into
 * $terminusPluginsDependenciesVersion in bin/terminus.
 *
 * That value names the plugin dependencies folder, so plugins get a fresh one
 * whenever Terminus's dependencies change. Runs after every `composer update`
 * (see post-update-cmd in composer.json).
 */

$root = dirname(__DIR__);
$lockHash = sha1_file($root . '/composer.lock');
$bin = $root . '/bin/terminus';
$contents = file_get_contents($bin);
if ($lockHash === false || $contents === false) {
    fwrite(STDERR, "Could not read composer.lock or bin/terminus.\n");
    exit(1);
}
$hash = substr($lockHash, 0, 10);
$updated = preg_replace(
    "/(terminusPluginsDependenciesVersion\s=\s')(.+)(';)/",
    '${1}' . $hash . '${3}',
    $contents,
    -1,
    $count
);

if ($updated === null || $count !== 1) {
    fwrite(STDERR, "Could not find \$terminusPluginsDependenciesVersion in bin/terminus.\n");
    exit(1);
}
if ($updated === $contents) {
    echo "Terminus plugins dependencies version unchanged ($hash).\n";
    exit(0);
}
if (file_put_contents($bin, $updated) === false) {
    fwrite(STDERR, "Could not write bin/terminus.\n");
    exit(1);
}
echo "Terminus plugins dependencies version updated to $hash.\n";
