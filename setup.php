<?php
/**
 * One-time installer. Creates the database and the first admin account.
 * Protected by a setup key that you read from data/setup_key.txt (via IONOS File Manager / FTP),
 * so nobody else can claim your site if they find this page first.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
header('Cache-Control: no-store');
start_session();

$keyFile = DATA_DIR . '/setup_key.txt';
$checks = [
    'PHP 7.4 or newer'                 => version_compare(PHP_VERSION, '7.4', '>='),
    'SQLite database (pdo_sqlite)'     => extension_loaded('pdo_sqlite'),
    'Image tools (GD)'                 => extension_loaded('gd'),
    'cURL (address lookup, captcha)'   => extension_loaded('curl'),
    'data/ folder is writable'         => is_writable(DATA_DIR),
    'uploads/ folder is writable'      => is_writable(UPLOAD_DIR),
];
$required = ['PHP 7.4 or newer', 'SQLite database (pdo_sqlite)', 'Image tools (GD)', 'data/ folder is writable', 'uploads/ folder is writable'];
$ready = true;
foreach ($required as $r) {
    $ready = $ready && $checks[$r];
}

$already = false;
if (installed()) {
    try {
        $already = (int)val('SELECT COUNT(*) FROM admins') > 0;
    } catch (Throwable $e) {
        $already = false;
    }
}

$errors = [];
$done = false;
$u = '';

if (!$already && $ready) {
    if (!is_file($keyFile)) {
        @file_put_contents($keyFile, bin2hex(random_bytes(6)));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $key = trim((string)($_POST['setup_key'] ?? ''));
        $u = clean_text($_POST['username'] ?? '', 32);
        $p1 = (string)($_POST['password'] ?? '');
        $p2 = (string)($_POST['password2'] ?? '');
        $real = is_file($keyFile) ? trim((string)file_get_contents($keyFile)) : '';

        if (!rate_limit_file('setup', 10, 900)) {
            $errors[] = 'Too many attempts. Wait a few minutes.';
        } elseif ($real === '' || !hash_equals($real, $key)) {
            $errors[] = 'Setup key is wrong. Open data/setup_key.txt on your server and copy the code inside.';
        }
        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $u)) {
            $errors[] = 'Username must be 3-32 letters, numbers, dots, dashes or underscores.';
        }
        if (strlen($p1) < 10) {
            $errors[] = 'Password must be at least 10 characters.';
        }
        if ($p1 !== $p2) {
            $errors[] = 'The two passwords do not match.';
        }
        if (!$errors) {
            if (!is_file(DATA_DIR . '/config.local.php')) {
                $dbName = 'lights_' . bin2hex(random_bytes(6)) . '.sqlite';
                $cfg = "<?php\nreturn " . var_export(['db' => $dbName, 'secret' => bin2hex(random_bytes(32))], true) . ";\n";
                if (@file_put_contents(DATA_DIR . '/config.local.php', $cfg) === false) {
                    $errors[] = 'Could not write data/config.local.php. Check folder permissions.';
                }
            }
        }
        if (!$errors) {
            try {
                config(true); // pick up the freshly written config
                install_schema();
                seed_defaults();
                q('INSERT INTO admins (username,pass_hash,created_at) VALUES (?,?,?)', [$u, password_hash($p1, PASSWORD_DEFAULT), now()]);
                set_setting('site_title', 'Map of Lights');
                @unlink($keyFile);
                $done = true;
            } catch (Throwable $ex) {
                error_log('Setup failed: ' . $ex->getMessage());
                $errors[] = 'Setup failed: ' . $ex->getMessage();
            }
        }
    }
}

/** Tiny file-based limiter used before the database exists. */
function rate_limit_file(string $k, int $max, int $win): bool
{
    $f = DATA_DIR . '/.rl_' . $k;
    $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    $t = time();
    if (!is_array($d) || $d['s'] < $t - $win) {
        $d = ['s' => $t, 'h' => 0];
    }
    $d['h']++;
    @file_put_contents($f, json_encode($d));
    return $d['h'] <= $max;
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Set up Map of Lights</title>
<link rel="stylesheet" href="assets/admin.css">
</head>
<body class="auth-body">
<div class="auth-card">
  <div class="auth-logo">🎄</div>
  <h1>Map of Lights setup</h1>

<?php if ($done): ?>
  <p class="ok-box">All set! Your database and admin account are ready.</p>
  <p>For safety, <strong>delete <code>setup.php</code></strong> from your server now (it locks itself, but there is no reason to leave it).</p>
  <p><a class="btn" href="admin/login.php">Go to admin login →</a></p>

<?php elseif ($already): ?>
  <p class="ok-box">This site is already installed.</p>
  <p>Please delete <code>setup.php</code> from your server. <a href="admin/login.php">Admin login</a></p>

<?php else: ?>
  <ul class="checks">
  <?php foreach ($checks as $label => $ok): ?>
    <li class="<?= $ok ? 'y' : 'n' ?>"><?= $ok ? '✔' : '✖' ?> <?= e($label) ?></li>
  <?php endforeach; ?>
  </ul>
  <?php if (!$ready): ?>
    <p class="err-box">Something above needs fixing before installing. In IONOS, set the PHP version in Hosting → PHP settings, and make sure the <code>data</code> and <code>uploads</code> folders are writable (permission 755 or 775).</p>
  <?php else: ?>
    <?php foreach ($errors as $er): ?><p class="err-box"><?= e($er) ?></p><?php endforeach; ?>
    <form method="post" autocomplete="off">
      <?= csrf_field() ?>
      <label>Setup key
        <input name="setup_key" required placeholder="Code from data/setup_key.txt">
        <small>For security, open the file <code>data/setup_key.txt</code> in the IONOS File Manager (or FTP) and paste the code here. This proves you own the server.</small>
      </label>
      <label>Admin username
        <input name="username" required value="<?= e($u) ?>" minlength="3" maxlength="32">
      </label>
      <label>Admin password <small>(10+ characters)</small>
        <input name="password" type="password" required minlength="10" autocomplete="new-password">
      </label>
      <label>Confirm password
        <input name="password2" type="password" required minlength="10" autocomplete="new-password">
      </label>
      <button class="btn" type="submit">Install</button>
    </form>
  <?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>
