<?php
/**
 * Tests for the pure parts of GH Site Updater (no WordPress needed).
 * Run: php tests/updater_test.php
 */
declare(strict_types=1);

require __DIR__ . '/stubs.php';
require dirname(__DIR__) . '/gh-site-updater/gh-site-updater.php';

$failures = 0;
$count = 0;
function check(string $name, $expected, $actual): void
{
    global $failures, $count;
    $count++;
    if ($expected === $actual) {
        echo "  ok   $name\n";
    } else {
        $failures++;
        echo "  FAIL $name\n       expected " . var_export($expected, true) . "\n       actual   " . var_export($actual, true) . "\n";
    }
}

echo "ghsu_repo_valid\n";
foreach (['mossdrive/AV-Request', 'org-1/my.site_2'] as $r) check($r, true, ghsu_repo_valid($r));
foreach (['', 'mossdrive', 'mossdrive/a/b', 'https://github.com/mossdrive/AV-Request', 'mossdrive/a b'] as $r) check('refuses ' . $r, false, ghsu_repo_valid($r));

echo "ghsu_path_allowed\n";
foreach (['wp-content/mu-plugins/security.php', 'wp-content/plugins/my-plugin/assets/app.js', 'wp-content/themes/my-theme/style.css'] as $p) check($p, true, ghsu_path_allowed($p));
foreach (['wp-config.php', 'README.md', 'wp-content/uploads/x.php', 'wp-content/plugins/x.php', 'wp-content/plugins/a/../../../wp-config.php', 'wp-content/themes/a/.htaccess', '/wp-content/themes/a/b.php', "wp-content/themes/a/b.php\n", 'wp-content/plugins/a//b.php'] as $p) check('refuses ' . trim($p), false, ghsu_path_allowed($p));

echo "ghsu_blob_sha\n";
check('matches git hash-object', 'ce013625030ba8dba906f756967f9e9ca394464a', ghsu_blob_sha("hello\n"));
check('Windows line endings count as the same file', true, ghsu_same("hello\r\n", 'ce013625030ba8dba906f756967f9e9ca394464a'));

echo "ghsu_tree_files\n";
check('keeps our files only', ['wp-content/mu-plugins/a.php' => '1'], ghsu_tree_files([
    ['type' => 'blob', 'mode' => '100644', 'path' => 'wp-content/mu-plugins/a.php', 'sha' => '1'],
    ['type' => 'tree', 'mode' => '040000', 'path' => 'wp-content/mu-plugins', 'sha' => '2'],
    ['type' => 'blob', 'mode' => '120000', 'path' => 'wp-content/mu-plugins/link.php', 'sha' => '3'],
    ['type' => 'blob', 'mode' => '100644', 'path' => 'README.md', 'sha' => '4'],
]));

echo "ghsu_plan\n";
$d = 'wp-content/themes/t/';
$site = [$d . 'same' => 'a', $d . 'changed' => 'old', $d . 'edited' => 'mine', $d . 'gone' => 'x', $d . 'unknown' => 'y'];
$plan = ghsu_plan(
    [$d . 'same' => ghsu_blob_sha('a'), $d . 'changed' => 'n1', $d . 'edited' => 'n2', $d . 'new' => 'n3'],
    [$d . 'changed' => ghsu_blob_sha('old'), $d . 'edited' => ghsu_blob_sha('theirs'), $d . 'gone' => ghsu_blob_sha('x'), 'wp-config.php' => 'z'],
    static fn($p) => $site[$p] ?? null
);
check('changed, edited, new and removed files', [
    $d . 'changed' => ['action' => 'change', 'sha' => 'n1', 'edited' => false],
    $d . 'edited'  => ['action' => 'change', 'sha' => 'n2', 'edited' => true],
    $d . 'new'     => ['action' => 'new', 'sha' => 'n3', 'edited' => false],
    $d . 'gone'    => ['action' => 'delete', 'sha' => '', 'edited' => false],
], $plan);

echo "ghsu_syntax_error\n";
check('good PHP', '', ghsu_syntax_error('a.php', '<?php echo 1;'));
check('bad PHP is caught', true, str_starts_with(ghsu_syntax_error('a.php', "<?php\necho (;"), 'a.php line 2'));
check('other files are not parsed', '', ghsu_syntax_error('a.css', '<?php echo (;'));

echo "\n" . ($count - $failures) . "/$count passed\n";
exit($failures ? 1 : 0);
