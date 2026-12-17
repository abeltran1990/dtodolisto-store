<?php
/**
 * Checks the shared modules against THIS project's own modules/SHARED.md.
 *
 *   php tests/shared-modules.php           check
 *   php tests/shared-modules.php --print   print the table rows for the
 *                                          current files (to paste into
 *                                          SHARED.md after a version bump)
 *
 * Self-contained: it never reads the other project. The two projects keep
 * their own copies of these files; they stay in step through VERSIONS. Each
 * row of SHARED.md records a file's version and a fingerprint of its content
 * at that version, so:
 *
 *   - here, a file edited without a version bump fails (fingerprint changed,
 *     version did not);
 *   - across projects, the same version in both SHARED.md files means the same
 *     content, because each project checks its copy against that fingerprint.
 *
 * Fingerprint: the first 16 hex characters of sha256 over the file with line
 * endings normalised to LF, so a CRLF checkout does not count as a change.
 */

$base   = str_replace('\\', '/', dirname(__DIR__));
$print  = in_array('--print', $argv, true);
$manifest = $base . '/modules/SHARED.md';

function fingerprint($file) {
    return substr(hash('sha256', str_replace("\r\n", "\n", file_get_contents($file))), 0, 16);
}

function versionOf($file) {
    // The error pages have no header of their own: they are part of the router
    // and carry its version. Changing one means bumping router.php.
    if (strpos(str_replace("\\", "/", $file), "/modules/router/errors/") !== false) {
        return versionOf(dirname($file, 2) . "/router.php");
    }
    if (substr($file, -4) !== '.php' && substr($file, -3) !== '.md') {
        return '-';
    }
    // PHP files carry `// Version x.y.z` on line 2; router.md carries it in its
    // header comment.
    foreach (array_slice(file($file, FILE_IGNORE_NEW_LINES), 0, 4) as $line) {
        if (preg_match('#Version (\d+\.\d+\.\d+)#', $line, $m)) {
            return $m[1];
        }
    }
    return '-';
}

// Rows: | `path` | version | fingerprint | description |
$rows = [];
foreach (file($manifest, FILE_IGNORE_NEW_LINES) as $line) {
    if (preg_match('#^\|\s*`([^`]+)`\s*\|\s*([0-9.]+|-)\s*\|\s*([0-9a-f]{16}|-)\s*\|#', $line, $m)) {
        $rows[$m[1]] = ['version' => $m[2], 'fingerprint' => $m[3]];
    }
}

if ($print) {
    foreach (array_keys($rows) as $path) {
        $file = $base . '/' . $path;
        if (!is_file($file)) { echo "| `{$path}` | MISSING |\n"; continue; }
        printf("| `%s` | %s | %s |\n", $path, versionOf($file), fingerprint($file));
    }
    exit(0);
}

if (!$rows) {
    fwrite(STDERR, "No rows found in modules/SHARED.md\n");
    exit(2);
}

$fail = 0;
foreach ($rows as $path => $want) {
    $file = $base . '/' . $path;
    if (!is_file($file)) {
        echo "  MISSING     {$path}\n";
        $fail++;
        continue;
    }
    $version = versionOf($file);
    $print_  = fingerprint($file);

    if ($version !== $want['version']) {
        echo "  VERSION     {$path}: file says {$version}, SHARED.md says {$want['version']}\n";
        $fail++;
    } elseif ($print_ !== $want['fingerprint']) {
        echo "  CHANGED     {$path}: content differs from version {$version} as recorded"
           . " - bump the version and update SHARED.md (fingerprint {$print_})\n";
        $fail++;
    } else {
        echo "  ok          {$path}  {$version}\n";
    }
}

// Every shared error page and email driver must be listed: a new one added to
// one project only would otherwise go unnoticed. (A project-only email driver
// lives outside modules/email/ and is added with Email::register().)
foreach (array_merge(glob($base . '/modules/router/errors/*.php'), glob($base . '/modules/email/drivers/*.php')) as $f) {
    $path = substr(str_replace('\\', '/', $f), strlen($base) + 1);
    if (!isset($rows[$path])) {
        echo "  UNLISTED    {$path}\n";
        $fail++;
    }
}

echo "\n" . ($fail ? "{$fail} problem(s) - see modules/SHARED.md" : 'All shared modules match their recorded versions.') . "\n";
exit($fail ? 1 : 0);
