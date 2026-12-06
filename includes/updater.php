<?php
/**
 * In-app updater: compares this site with a GitHub repository and installs newer code.
 * Never touches data/, uploads/, config.local.php, .htaccess, .user.ini or setup.php.
 * Every update takes a full site backup first and keeps a snapshot of each replaced file, so it can be undone.
 */
declare(strict_types=1);

const UPD_PROTECTED = '~^(data/|uploads/|\.git|\.claude|config\.local\.php$|setup\.php$|\.htaccess$|\.user\.ini$|\.gitignore$)~';
const UPD_ALLOWED_EXT = ['php', 'js', 'css', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'webmanifest', 'json', 'md', 'html'];

function upd_repo(): string
{
    $r = trim(setting('update_repo', 'baelinc/map_of_lights'));
    return preg_match('~^[A-Za-z0-9_.-]{1,60}/[A-Za-z0-9_.-]{1,100}$~', $r) ? $r : '';
}

function upd_branch(): string
{
    $b = trim(setting('update_branch', 'main'));
    return preg_match('~^[A-Za-z0-9_./-]{1,60}$~', $b) && strpos($b, '..') === false ? $b : 'main';
}

/** GET from GitHub. Returns [httpCode, body]. Follows redirects (the zip comes from codeload.github.com). */
function upd_http(string $url, int $timeout = 12, ?string $saveTo = null, int $maxBytes = 40000000): array
{
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (!in_array($host, ['api.github.com', 'codeload.github.com'], true) || strpos($url, 'https://') !== 0) {
        return [0, ''];
    }
    $token = trim(setting('update_token'));
    $headers = ['User-Agent: MapOfLights-Updater', 'Accept: application/vnd.github+json'];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $fh = $saveTo ? fopen($saveTo, 'wb') : null;
        $opts = [CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS];
        if ($fh) {
            $opts[CURLOPT_FILE] = $fh;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($fh) {
            fclose($fh);
            if ($saveTo && is_file($saveTo) && filesize($saveTo) > $maxBytes) {
                @unlink($saveTo);
                return [0, ''];
            }
            return [$code, ''];
        }
        return [$code, $out === false ? '' : (string)$out];
    }
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => $timeout, 'follow_location' => 1, 'max_redirects' => 4,
        'ignore_errors' => true, 'header' => implode("\r\n", $headers) . "\r\n"]]);
    $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('~^HTTP/\S+ (\d{3})~', $h, $m)) {
            $code = (int)$m[1];
        }
    }
    if ($saveTo && $body !== false) {
        file_put_contents($saveTo, $body);
        return [$code, ''];
    }
    return [$code, $body === false ? '' : $body];
}

/** Latest commit on the branch: ['sha','date','msg'] or ['error'=>...]. Cached for 10 minutes unless $force. */
function upd_latest(bool $force = false, int $timeout = 10): array
{
    $cache = json_decode(setting('update_cache', '{}'), true) ?: [];
    if (!$force && !empty($cache['sha']) && (time() - (int)($cache['ts'] ?? 0)) < 600 && ($cache['repo'] ?? '') === upd_repo() . '@' . upd_branch()) {
        return $cache;
    }
    $repo = upd_repo();
    if ($repo === '') {
        return ['error' => 'The repository name is not valid (it should look like owner/name).'];
    }
    [$code, $body] = upd_http('https://api.github.com/repos/' . $repo . '/commits/' . rawurlencode(upd_branch()), $timeout);
    $j = json_decode($body, true);
    if ($code === 200 && !empty($j['sha']) && preg_match('~^[a-f0-9]{40}$~', (string)$j['sha'])) {
        $res = ['sha' => $j['sha'], 'date' => (string)($j['commit']['committer']['date'] ?? ''), 'msg' => strtok((string)($j['commit']['message'] ?? ''), "\n"),
            'ts' => time(), 'repo' => $repo . '@' . upd_branch()];
        set_setting('update_cache', json_encode($res));
        return $res;
    }
    $why = $code === 404 ? 'GitHub could not find that repository or branch (if the repository is private, add an access token below).'
        : ($code === 403 || $code === 429 ? 'GitHub is limiting requests from this server right now. Try again in a little while, or add an access token below.'
        : ($code === 0 ? 'Could not reach GitHub from this server.' : "GitHub answered with an unexpected error ($code)."));
    return ['error' => $why];
}

function upd_snap_dir(): string
{
    $d = DATA_DIR . '/update-snapshots';
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
        @file_put_contents($d . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
        @file_put_contents($d . '/index.html', '');
    }
    return $d;
}

/** Newest undo snapshot (dir name) or ''. */
function upd_last_snapshot(): string
{
    $all = glob(upd_snap_dir() . '/20*', GLOB_ONLYDIR) ?: [];
    rsort($all);
    return $all ? basename($all[0]) : '';
}

function upd_rm_tree(string $dir): void
{
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        $b = basename($f);
        if ($b === '.' || $b === '..') {
            continue;
        }
        is_dir($f) ? upd_rm_tree($f) : @unlink($f);
    }
    @rmdir($dir);
}

/**
 * Installs the files from a GitHub zip. Returns '' on success or an error message (nothing is left half-installed).
 * $zipPath is a downloaded repository zip; all files live under one top-level folder.
 */
function upd_install_zip(string $zipPath, string $sha): string
{
    if (!class_exists('ZipArchive')) {
        return 'This server has no PHP zip support.';
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return 'The download was not a valid zip file.';
    }
    $root = dirname(__DIR__);
    $files = [];   // relative path => zip index
    $prefix = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        if ($prefix === '') {
            $prefix = substr($name, 0, (int)strpos($name . '/', '/') + 1);
        }
        if (substr($name, -1) === '/' || strpos($name, $prefix) !== 0) {
            continue;
        }
        $rel = substr($name, strlen($prefix));
        if ($rel === '' || strpos($rel, '..') !== false || strpos($rel, '\\') !== false || $rel[0] === '/' || !preg_match('~^[A-Za-z0-9_./-]+$~', $rel)) {
            continue; // unsafe or odd names are ignored
        }
        if (preg_match(UPD_PROTECTED, $rel) || !in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), UPD_ALLOWED_EXT, true)) {
            continue;
        }
        $files[$rel] = $i;
    }
    if (!isset($files['index.php'], $files['includes/bootstrap.php'], $files['admin/updates.php'])) {
        $zip->close();
        return 'That repository does not look like a Map of Lights site (key files are missing), so nothing was changed.';
    }
    // 1) read everything and make sure every PHP file parses on THIS server's PHP version
    $data = [];
    foreach ($files as $rel => $i) {
        $c = $zip->getFromIndex($i);
        if ($c === false) {
            $zip->close();
            return "Could not read $rel from the download. Nothing was changed.";
        }
        if (strtolower(pathinfo($rel, PATHINFO_EXTENSION)) === 'php') {
            try {
                token_get_all($c, TOKEN_PARSE);
            } catch (Throwable $e) {
                $zip->close();
                return "The new file $rel has a problem that this server's PHP cannot read (" . $e->getMessage() . '). Nothing was changed.';
            }
        }
        $data[$rel] = $c;
    }
    $zip->close();

    // 2) snapshot what is about to be replaced
    $snap = upd_snap_dir() . '/' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(2));
    @mkdir($snap . '/files', 0750, true);
    $created = [];
    $changed = [];
    foreach ($data as $rel => $c) {
        $dest = $root . '/' . $rel;
        if (is_file($dest)) {
            if (hash_equals(md5_file($dest) ?: '', md5($c))) {
                unset($data[$rel]); // identical, skip
                continue;
            }
            @mkdir(dirname($snap . '/files/' . $rel), 0750, true);
            if (!@copy($dest, $snap . '/files/' . $rel)) {
                upd_rm_tree($snap);
                return "Could not save a safety copy of $rel (permissions?). Nothing was changed.";
            }
        } else {
            $created[] = $rel;
        }
        $changed[] = $rel;
    }
    file_put_contents($snap . '/meta.json', json_encode(['sha' => $sha, 'prev' => setting('installed_sha'), 'created' => $created, 'changed' => $changed, 'at' => gmdate('c')]));

    // 3) write (atomic rename per file); on any failure put everything back
    $done = [];
    foreach ($data as $rel => $c) {
        $dest = $root . '/' . $rel;
        @mkdir(dirname($dest), 0755, true);
        $tmp = $dest . '.upd' . bin2hex(random_bytes(3));
        if (@file_put_contents($tmp, $c) === false || !@rename($tmp, $dest)) {
            @unlink($tmp);
            upd_restore($snap);
            return "Could not write $rel (file permissions?). Everything was put back the way it was.";
        }
        $done[] = $rel;
    }
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    set_setting('installed_sha', $sha);
    set_setting('installed_at', date('Y-m-d H:i'));
    // keep the 3 newest snapshots
    $all = glob(upd_snap_dir() . '/20*', GLOB_ONLYDIR) ?: [];
    rsort($all);
    foreach (array_slice($all, 3) as $old) {
        upd_rm_tree($old);
    }
    return '';
}

/** Puts back the files saved in a snapshot (and removes files the update created). */
function upd_restore(string $snapDir): bool
{
    $meta = json_decode((string)@file_get_contents($snapDir . '/meta.json'), true);
    if (!is_array($meta)) {
        return false;
    }
    $root = dirname(__DIR__);
    foreach ((array)($meta['changed'] ?? []) as $rel) {
        if (!is_string($rel) || strpos($rel, '..') !== false || in_array($rel, (array)($meta['created'] ?? []), true)) {
            continue;
        }
        $src = $snapDir . '/files/' . $rel;
        if (is_file($src)) {
            @copy($src, $root . '/' . $rel);
        }
    }
    foreach ((array)($meta['created'] ?? []) as $rel) {
        if (is_string($rel) && strpos($rel, '..') === false && preg_match('~^[A-Za-z0-9_./-]+$~', $rel)) {
            @unlink($root . '/' . $rel);
        }
    }
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    return true;
}

/** Full update: backup, download, install. Returns '' or an error message. */
function upd_run(string $sha): string
{
    if (!preg_match('~^[a-f0-9]{40}$~', $sha)) {
        return 'Bad version number.';
    }
    @set_time_limit(300);
    if (make_backup() === '') {
        return 'Could not make a safety backup of the site first, so nothing was changed.';
    }
    $tmp = backup_dir() . '/_update_' . bin2hex(random_bytes(4)) . '.zip';
    [$code] = upd_http('https://api.github.com/repos/' . upd_repo() . '/zipball/' . $sha, 90, $tmp);
    if ($code !== 200 || !is_file($tmp) || filesize($tmp) < 1000) {
        @unlink($tmp);
        return 'The download from GitHub failed (code ' . $code . '). Nothing was changed.';
    }
    $err = upd_install_zip($tmp, $sha);
    @unlink($tmp);
    return $err;
}
