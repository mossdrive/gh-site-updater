<?php
/*
Plugin Name: GH Site Updater
Description: Updates this site's own theme and plugins directly from a GitHub repository, no FTP needed. See Tools > Site updates.
Author: Inform Group
Version: 1.0.0
Requires PHP: 8.1
*/

if (!defined('ABSPATH')) exit;

const GHSU_SETTINGS = 'ghsu_settings';   // ['repo' => '', 'branch' => 'main', 'token' => '', 'auto' => '0']
const GHSU_STATE    = 'ghsu_state';      // ['sha', 'time', 'files' => [path => blob sha], 'skip_sha', 'told_sha']
const GHSU_BACKUP   = 'ghsu_backup';     // files as they were before the last update, for Undo
const GHSU_LOCK     = 'ghsu_lock';
const GHSU_CRON     = 'ghsu_auto_update';
const GHSU_PAGE     = 'gh-site-updater';
const GHSU_GLANCE   = 'ghsu_glance';     // short-lived copy of the last check, for the dashboard box

/* ---------- Working out what changed (no WordPress needed) ---------- */

/** True when $repo looks like "owner/repo". */
function ghsu_repo_valid(string $repo): bool
{
    return (bool)preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D', $repo);
}

/** Only files inside our three wp-content folders may ever be written or deleted. */
function ghsu_path_allowed(string $path): bool
{
    return (bool)preg_match('#^wp-content/(mu-plugins|plugins/[A-Za-z0-9_-]+|themes/[A-Za-z0-9_-]+)(/[A-Za-z0-9_-][A-Za-z0-9._-]*)+$#D', $path);
}

/** The id git gives a file with this content. */
function ghsu_blob_sha(string $content): string
{
    return sha1('blob ' . strlen($content) . "\0" . $content);
}

/** Same file as in git, allowing for Windows line endings added by an earlier upload. */
function ghsu_same(string $content, string $sha): bool
{
    return ghsu_blob_sha($content) === $sha || ghsu_blob_sha(str_replace("\r\n", "\n", $content)) === $sha;
}

/** GitHub's file list as [path => blob sha], our files only. */
function ghsu_tree_files(array $tree): array
{
    $files = [];
    foreach ($tree as $e) {
        if (($e['type'] ?? '') !== 'blob' || !in_array($e['mode'] ?? '', ['100644', '100755'], true)) continue;
        if (ghsu_path_allowed((string)$e['path'])) $files[$e['path']] = (string)$e['sha'];
    }
    ksort($files);
    return $files;
}

/**
 * Compare GitHub's files with the site's.
 * $installed is what the last update left behind: files that have since been removed from GitHub are
 * deleted, and a file that no longer matches it was edited on the site.
 * Returns [path => ['action' => new|change|delete, 'sha' => string, 'edited' => bool]].
 */
function ghsu_plan(array $remote, array $installed, callable $read): array
{
    $plan = [];
    foreach ($remote as $path => $sha) {
        $now = $read($path);
        if ($now !== null && ghsu_same($now, $sha)) continue;
        $plan[$path] = [
            'action' => $now === null ? 'new' : 'change',
            'sha'    => $sha,
            'edited' => $now !== null && isset($installed[$path]) && !ghsu_same($now, $installed[$path]),
        ];
    }
    foreach ($installed as $path => $sha) {
        if (isset($remote[$path]) || !ghsu_path_allowed((string)$path)) continue;
        $now = $read($path);
        if ($now !== null) $plan[$path] = ['action' => 'delete', 'sha' => '', 'edited' => !ghsu_same($now, $sha)];
    }
    return $plan;
}

/** The PHP syntax error in this file, or '' when it is fine. */
function ghsu_syntax_error(string $path, string $content): string
{
    if (!str_ends_with($path, '.php')) return '';
    try {
        token_get_all($content, TOKEN_PARSE);
        return '';
    } catch (\ParseError $e) {
        return $path . ' line ' . $e->getLine() . ': ' . $e->getMessage();
    }
}

/* ---------- Files on the site ---------- */

function ghsu_abs(string $path): string
{
    return WP_CONTENT_DIR . substr($path, strlen('wp-content'));
}

function ghsu_read(string $path): ?string
{
    $abs = ghsu_abs($path);
    if (!is_file($abs)) return null;
    $content = file_get_contents($abs);
    if ($content === false) throw new RuntimeException("Could not read $path on the site.");
    return $content;
}

/** Write (or, with null, delete) one file. The rename means visitors never load a half-written file. */
function ghsu_put(string $path, ?string $content): void
{
    if (!ghsu_path_allowed($path)) throw new RuntimeException("$path is outside the folders this plugin may change.");
    $abs = ghsu_abs($path);
    if ($content === null) {
        if (is_file($abs) && !unlink($abs)) throw new RuntimeException("Could not delete $path.");
    } else {
        if (!wp_mkdir_p(dirname($abs))) throw new RuntimeException('Could not create the folder for ' . $path . '.');
        $tmp = $abs . '.ghsu-tmp';
        if (file_put_contents($tmp, $content) !== strlen($content)) {
            @unlink($tmp);
            throw new RuntimeException("Could not write $path.");
        }
        @chmod($tmp, is_file($abs) ? (fileperms($abs) & 0777) : (defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644));
        if (!rename($tmp, $abs)) {
            @unlink($tmp);
            throw new RuntimeException("Could not replace $path.");
        }
    }
    clearstatcache(true, $abs);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($abs, true);
}

/** Paths the web server is not allowed to change. */
function ghsu_unwritable(array $paths): array
{
    return array_values(array_filter($paths, static function ($path) {
        $abs = ghsu_abs($path);
        $dir = dirname($abs);
        while (!is_dir($dir)) $dir = dirname($dir);
        return !is_writable($dir) || (is_file($abs) && !is_writable($abs));
    }));
}

/* ---------- GitHub ---------- */

function ghsu_settings(): array
{
    $s = get_option(GHSU_SETTINGS);
    return array_merge(['repo' => '', 'branch' => 'main', 'token' => '', 'auto' => '0'], is_array($s) ? $s : []);
}

function ghsu_ready(array $s): bool
{
    return ghsu_repo_valid($s['repo']) && $s['branch'] !== '' && $s['token'] !== '';
}

function ghsu_state(): array
{
    $s = get_option(GHSU_STATE);
    return array_merge(['sha' => '', 'time' => 0, 'files' => [], 'skip_sha' => '', 'told_sha' => ''], is_array($s) ? $s : []);
}

function ghsu_github(string $path, bool $raw = false): string
{
    $s = ghsu_settings();
    if (!ghsu_repo_valid($s['repo'])) throw new RuntimeException('Set the GitHub repository (owner/repo) first.');
    if ($s['token'] === '') throw new RuntimeException('Add the GitHub token first.');
    $response = wp_remote_get('https://api.github.com/repos/' . $s['repo'] . $path, [
        'timeout'     => 20,
        'redirection' => 0,
        'headers'     => [
            'Authorization'        => 'Bearer ' . $s['token'],
            'Accept'               => $raw ? 'application/vnd.github.raw+json' : 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
        ],
    ]);
    if (is_wp_error($response)) throw new RuntimeException('Could not reach GitHub: ' . $response->get_error_message());
    $code = (int)wp_remote_retrieve_response_code($response);
    if ($code === 401) throw new RuntimeException('GitHub did not accept the token. It may have expired: create a new one and save it in Tools > Site updates.');
    if ($code === 403 || $code === 404) throw new RuntimeException('The GitHub token cannot read ' . $s['repo'] . ' (or the branch does not exist). Check the repository, branch, and Contents: Read-only access.');
    if ($code !== 200) throw new RuntimeException("GitHub answered with error $code. Try again in a few minutes.");
    return (string)wp_remote_retrieve_body($response);
}

function ghsu_github_json(string $path): array
{
    $data = json_decode(ghsu_github($path), true);
    if (!is_array($data)) throw new RuntimeException('GitHub sent an answer this plugin could not read.');
    return $data;
}

/** The latest version on GitHub and what it would change here. */
function ghsu_check(): array
{
    $branch = ghsu_settings()['branch'];
    if ($branch === '') throw new RuntimeException('Set the GitHub branch first.');
    $commit = ghsu_github_json('/commits/' . rawurlencode($branch));
    $sha    = (string)($commit['sha'] ?? '');
    $tree   = ghsu_github_json('/git/trees/' . rawurlencode((string)($commit['commit']['tree']['sha'] ?? '')) . '?recursive=1');
    $files  = ghsu_tree_files((array)($tree['tree'] ?? []));
    // An incomplete list would look like deleted files.
    if ($sha === '' || !empty($tree['truncated']) || !$files) throw new RuntimeException('GitHub did not send the full file list, so nothing was changed.');
    return [
        'sha'     => $sha,
        'message' => strtok((string)($commit['commit']['message'] ?? ''), "\n") ?: '',
        'date'    => (string)($commit['commit']['committer']['date'] ?? ''),
        'files'   => $files,
        'plan'    => ghsu_plan($files, ghsu_state()['files'], 'ghsu_read'),
    ];
}

/* ---------- Updating ---------- */

/** One update at a time. A lock left by a crashed run expires after 10 minutes. */
function ghsu_locked(callable $work)
{
    $held = (int)get_option(GHSU_LOCK);
    if ($held && $held < time() - 600) delete_option(GHSU_LOCK);
    if (!add_option(GHSU_LOCK, time(), '', false)) throw new RuntimeException('Another update is running. Try again in a few minutes.');
    try {
        return $work();
    } finally {
        delete_transient(GHSU_GLANCE);
        delete_option(GHSU_LOCK);
    }
}

/** False when the site shows a server error, true when it loads, null when it could not be tested. */
function ghsu_site_loads(): ?bool
{
    $response = wp_remote_get(add_query_arg('ghsu', time(), wp_login_url()), [
        'timeout'   => 20,
        'sslverify' => apply_filters('https_local_ssl_verify', false),
    ]);
    if (is_wp_error($response)) return null;
    $code = (int)wp_remote_retrieve_response_code($response);
    if ($code === 500) return false;
    return $code === 200 ? true : null;
}

function ghsu_restore(array $files): void
{
    foreach ($files as $path => $content) ghsu_put($path, $content === null ? null : (string)base64_decode($content));
}

/**
 * Bring the site up to the version in $check. Everything is downloaded and tested before the first
 * file is touched; if writing fails or the site stops loading, the old files are put back.
 */
function ghsu_apply(array $check): string
{
    $plan = $check['plan'];
    $new  = [];
    foreach ($plan as $path => $p) {
        if ($p['action'] === 'delete') {
            $new[$path] = null;
            continue;
        }
        $content = ghsu_github('/git/blobs/' . rawurlencode($p['sha']), true);
        if (ghsu_blob_sha($content) !== $p['sha']) throw new RuntimeException("$path did not download correctly, so nothing was changed.");
        $error = ghsu_syntax_error($path, $content);
        if ($error !== '') throw new RuntimeException("The new version has a code error, so nothing was changed. $error");
        $new[$path] = $content;
    }
    $blocked = ghsu_unwritable(array_keys($plan));
    if ($blocked) throw new RuntimeException('The web server is not allowed to change these files, so nothing was changed: ' . implode(', ', $blocked));

    $state = ghsu_state();
    if ($plan) {
        $old = [];
        foreach ($plan as $path => $p) {
            $was = ghsu_read($path);
            $old[$path] = $was === null ? null : base64_encode($was);
        }
        $backup = ['sha' => $state['sha'], 'files' => $old, 'installed' => $state['files'], 'replaced_by' => $check['sha']];
        update_option(GHSU_BACKUP, $backup, false);
        if (get_option(GHSU_BACKUP) !== $backup) throw new RuntimeException('Could not save a backup, so nothing was changed.');

        $before = ghsu_site_loads();
        try {
            foreach ($new as $path => $content) ghsu_put($path, $content);
            if ($before === true && ghsu_site_loads() === false) throw new RuntimeException('The site stopped loading with the new version.');
        } catch (\Throwable $e) {
            ghsu_restore($old);
            delete_option(GHSU_BACKUP);
            throw new RuntimeException($e->getMessage() . ' The previous version has been put back.');
        }
    }
    update_option(GHSU_STATE, ['sha' => $check['sha'], 'time' => time(), 'files' => $check['files'], 'skip_sha' => '', 'told_sha' => ''], false);
    return $plan ? count($plan) . (count($plan) === 1 ? ' file' : ' files') . ' updated.' : 'The site already matches GitHub.';
}

function ghsu_undo(): string
{
    $b = get_option(GHSU_BACKUP);
    if (!is_array($b) || empty($b['files'])) throw new RuntimeException('There is no update to undo.');
    $blocked = ghsu_unwritable(array_keys($b['files']));
    if ($blocked) throw new RuntimeException('The web server is not allowed to change these files: ' . implode(', ', $blocked));
    ghsu_restore($b['files']);
    // Automatic updates leave this version alone until a newer one is on GitHub.
    update_option(GHSU_STATE, ['sha' => $b['sha'], 'time' => time(), 'files' => $b['installed'], 'skip_sha' => $b['replaced_by'], 'told_sha' => ''], false);
    delete_option(GHSU_BACKUP);
    return 'The last update was undone.';
}

/* ---------- Automatic updates ---------- */

add_filter('cron_schedules', static function ($schedules) {
    $schedules['ghsu_10min'] = ['interval' => 600, 'display' => 'Every 10 minutes'];
    return $schedules;
});

function ghsu_schedule(bool $on): void
{
    wp_clear_scheduled_hook(GHSU_CRON);
    if ($on) wp_schedule_event(time() + 600, 'ghsu_10min', GHSU_CRON);
}

register_activation_hook(__FILE__, static fn() => ghsu_schedule(ghsu_settings()['auto'] === '1'));
register_deactivation_hook(__FILE__, static fn() => ghsu_schedule(false));

/** Email staff once per version, not every 10 minutes. */
function ghsu_tell(string $sha, string $problem): void
{
    $state = ghsu_state();
    if ($state['told_sha'] === $sha) return;
    $state['told_sha'] = $sha;
    update_option(GHSU_STATE, $state, false);
    wp_mail(get_option('admin_email'), 'Site update needs attention', $problem . "\n\n" . admin_url('tools.php?page=' . GHSU_PAGE) . "\n");
}

add_action(GHSU_CRON, 'ghsu_run_auto');
function ghsu_run_auto(): void
{
    $s = ghsu_settings();
    // The first update is always done by hand, so someone has looked at the list of changes.
    if ($s['auto'] !== '1' || !ghsu_ready($s) || ghsu_state()['sha'] === '' || !wp_is_file_mod_allowed('gh_site_updater')) return;
    $sha = 'check';
    try {
        ghsu_locked(static function () use (&$sha) {
            $check = ghsu_check();
            $sha   = $check['sha'];
            $state = ghsu_state();
            if ($sha === $state['sha'] || $sha === $state['skip_sha']) return;
            $edited = array_keys(array_filter($check['plan'], static fn($p) => $p['edited']));
            if ($edited) {
                ghsu_tell($sha, 'A new version is waiting, but these files were edited on the site and would be overwritten: ' . implode(', ', $edited));
                return;
            }
            try {
                ghsu_apply($check);
            } catch (\Throwable $e) {
                $state['skip_sha'] = $sha;
                update_option(GHSU_STATE, $state, false);
                throw $e;
            }
        });
    } catch (\Throwable $e) {
        ghsu_tell($sha, 'The automatic update did not finish. ' . $e->getMessage());
    }
}

/* ---------- Tools > Site updates ---------- */

add_action('admin_menu', static function () {
    add_management_page('Site updates', 'Site updates', 'manage_options', GHSU_PAGE, 'ghsu_page');
});

add_action('admin_post_ghsu', static function () {
    if (!current_user_can('manage_options')) wp_die('You are not allowed to do this.', '', ['response' => 403]);
    check_admin_referer('ghsu');
    $do = sanitize_key($_POST['do'] ?? '');
    if ($do === 'check') {
        delete_transient(GHSU_GLANCE);
        wp_safe_redirect(admin_url('index.php'));
        exit;
    }
    try {
        if ($do === 'save') {
            $s      = ghsu_settings();
            $repo   = trim((string)wp_unslash($_POST['repo'] ?? ''));
            $branch = trim((string)wp_unslash($_POST['branch'] ?? ''));
            $token  = trim((string)wp_unslash($_POST['token'] ?? ''));
            if ($repo !== '' && !ghsu_repo_valid($repo)) {
                throw new RuntimeException('Repository must be in owner/repo format (for example: mossdrive/my-site).');
            }
            $s['repo']   = $repo;
            $s['branch'] = $branch !== '' ? $branch : 'main';
            if ($token !== '') $s['token'] = $token;
            $s['auto'] = empty($_POST['auto']) ? '0' : '1';
            update_option(GHSU_SETTINGS, $s, false);
            ghsu_schedule($s['auto'] === '1');
            $message = 'Settings saved.';
        } elseif (!wp_is_file_mod_allowed('gh_site_updater')) {
            throw new RuntimeException('File changes are switched off on this site (DISALLOW_FILE_MODS).');
        } elseif ($do === 'update') {
            $message = ghsu_locked(static function () {
                $check = ghsu_check();
                if ($check['sha'] !== ($_POST['sha'] ?? '')) throw new RuntimeException('A newer version has just arrived on GitHub. Review the changes below, then update.');
                return ghsu_apply($check);
            });
        } elseif ($do === 'undo') {
            $message = ghsu_locked('ghsu_undo');
        } else {
            throw new RuntimeException('Unknown action.');
        }
        $notice = ['success', $message];
    } catch (\Throwable $e) {
        $notice = ['error', $e->getMessage()];
    }
    delete_transient(GHSU_GLANCE);
    set_transient('ghsu_notice_' . get_current_user_id(), $notice, 120);
    $back = sanitize_key($_POST['from'] ?? '') === 'dashboard' ? admin_url('index.php') : admin_url('tools.php?page=' . GHSU_PAGE);
    wp_safe_redirect($back);
    exit;
});

function ghsu_form(string $do, string $inner): void
{
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('ghsu');
    echo '<input type="hidden" name="action" value="ghsu"><input type="hidden" name="do" value="' . esc_attr($do) . '">';
    echo $inner; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts by the caller
    echo '</form>';
}

function ghsu_page(): void
{
    $s      = ghsu_settings();
    $state  = ghsu_state();
    $key    = 'ghsu_notice_' . get_current_user_id();
    $notice = get_transient($key);
    delete_transient($key);

    echo '<div class="wrap"><h1>Site updates</h1>';
    if (is_array($notice)) echo '<div class="notice notice-' . esc_attr($notice[0]) . '"><p>' . esc_html($notice[1]) . '</p></div>';
    echo '<p>Updates this site\'s own theme and plugins from GitHub. Other plugins, photos and WordPress itself are not touched.</p>';

    if (ghsu_ready($s)) {
        delete_transient(GHSU_GLANCE);
        try {
            $check = ghsu_check();
            if (!$check['plan']) {
                echo '<h2>The site is up to date</h2><p>Latest change: ' . esc_html($check['message']) . '</p>';
                if ($state['sha'] !== $check['sha']) {
                    ghsu_form('update', '<input type="hidden" name="sha" value="' . esc_attr($check['sha']) . '"><p><button class="button">Mark as installed</button></p>');
                }
            } else {
                $labels = ['new' => 'New file', 'change' => 'Changed', 'delete' => 'Removed'];
                $rows   = '';
                foreach ($check['plan'] as $path => $p) {
                    $rows .= '<tr><td>' . esc_html($path) . '</td><td>' . esc_html($labels[$p['action']])
                        . ($p['edited'] ? ' <strong>(edited on the site: that edit will be lost)</strong>' : '') . '</td></tr>';
                }
                echo '<h2>An update is ready</h2><p>Latest change: ' . esc_html($check['message']) . '</p>';
                echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>File</th><th>What happens</th></tr></thead><tbody>' . $rows . '</tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
                ghsu_form('update', '<input type="hidden" name="sha" value="' . esc_attr($check['sha']) . '"><p><button class="button button-primary">Update now</button></p>');
            }
        } catch (\Throwable $e) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($e->getMessage()) . '</p></div>';
        }
    }
    if (get_option(GHSU_BACKUP)) {
        ghsu_form('undo', '<p><button class="button" onclick="return confirm(\'Put back the files from before the last update?\')">Undo last update</button></p>');
    }

    echo '<h2>Settings</h2>';
    ghsu_form('save', '<table class="form-table">'
        . '<tr><th><label for="ghsu-repo">GitHub repository</label></th><td>'
        . '<input type="text" id="ghsu-repo" name="repo" class="regular-text" value="' . esc_attr($s['repo']) . '" placeholder="owner/repo">'
        . '<p class="description">Repository containing your <code>wp-content/</code> files.</p></td></tr>'
        . '<tr><th><label for="ghsu-branch">Branch</label></th><td>'
        . '<input type="text" id="ghsu-branch" name="branch" class="regular-text" value="' . esc_attr($s['branch']) . '" placeholder="main"></td></tr>'
        . '<tr><th><label for="ghsu-token">GitHub token</label></th><td>'
        . '<input type="password" id="ghsu-token" name="token" class="regular-text" autocomplete="new-password" placeholder="' . ($s['token'] !== '' ? 'Saved. Leave empty to keep it.' : 'github_pat_...') . '">'
        . '<p class="description">A fine-grained token for this repository only, with Contents: Read-only.</p></td></tr>'
        . '<tr><th>Automatic updates</th><td><label><input type="checkbox" name="auto" value="1"' . checked($s['auto'], '1', false) . '> Install new versions by themselves</label>'
        . '<p class="description">Checks about every 10 minutes while the site has visitors. Starts after the first update is done by hand.</p></td></tr></table>'
        . '<p><button class="button button-primary">Save settings</button></p>');
    echo '</div>';
}

/* ---------- Dashboard box ---------- */

/** What the dashboard box needs from a check, kept for 5 minutes so the dashboard doesn't wait on GitHub every time. */
function ghsu_glance(): array
{
    $glance = get_transient(GHSU_GLANCE);
    if (is_array($glance)) return $glance;
    try {
        $check  = ghsu_check();
        $glance = [
            'error'   => '',
            'sha'     => $check['sha'],
            'message' => $check['message'],
            'files'   => count($check['plan']),
            'edited'  => count(array_filter($check['plan'], static fn($p) => $p['edited'])),
        ];
    } catch (\Throwable $e) {
        $glance = ['error' => $e->getMessage()];
    }
    set_transient(GHSU_GLANCE, $glance, 300);
    return $glance;
}

add_action('wp_dashboard_setup', static function () {
    if (current_user_can('manage_options')) wp_add_dashboard_widget('ghsu_dashboard', 'Site updates', 'ghsu_dashboard');
});

function ghsu_dashboard(): void
{
    $key    = 'ghsu_notice_' . get_current_user_id();
    $notice = get_transient($key);
    if ($notice !== false) delete_transient($key);

    $s    = ghsu_settings();
    $link = static fn(string $text) => '<a href="' . esc_url(admin_url('tools.php?page=' . GHSU_PAGE)) . '">' . esc_html($text) . '</a>';
    if (is_array($notice)) {
        echo '<div class="notice notice-' . esc_attr($notice[0]) . ' inline"><p>' . esc_html($notice[1]) . '</p></div>';
    }
    if (!ghsu_ready($s)) {
        echo '<p>Not set up yet. ' . $link('Add repository and GitHub token') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $link
        return;
    }
    $state  = ghsu_state();
    $glance = ghsu_glance();
    if ($glance['error'] !== '') {
        echo '<p><strong>Could not check for updates.</strong> ' . esc_html($glance['error']) . '</p>';
    } elseif (!$glance['files']) {
        echo '<p><strong>The site is up to date.</strong></p>';
    } else {
        echo '<p><strong>An update is ready</strong> (' . (int)$glance['files'] . ($glance['files'] === 1 ? ' file' : ' files') . '): ' . esc_html($glance['message']) . '</p>';
        if ($glance['edited']) {
            echo '<p>It would overwrite files that were edited on the site, so look at the list first.</p>';
        } else {
            ghsu_form('update', '<input type="hidden" name="from" value="dashboard"><input type="hidden" name="sha" value="' . esc_attr($glance['sha']) . '"><p><button class="button button-primary">Update now</button></p>');
        }
    }
    echo '<p>Last update: ' . esc_html($state['time'] ? wp_date('Y-m-d H:i', $state['time']) : 'none yet')
        . '<br>Automatic updates: ' . ($s['auto'] === '1' ? 'on' : 'off') . '</p>';
    ghsu_form('check', '<p><button class="button">Check now</button></p>');
    echo '<p>' . $link('See files and settings') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $link
}
