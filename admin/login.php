<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
if (!installed()) {
    header('Location: ../setup.php');
    exit;
}
send_security_headers();
header('Cache-Control: no-store');
start_session();

if (admin_logged_in()) {
    header('Location: index.php');
    exit;
}

if (isset($_GET['cancel'])) {
    unset($_SESSION['pending_2fa']);
}
$error = '';
$pend = $_SESSION['pending_2fa'] ?? null;
if ($pend && time() - (int)$pend['t'] > 300) {
    unset($_SESSION['pending_2fa']);
    $pend = null;
}
if ($pend && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['code'])) {
    usleep(random_int(150000, 350000));
    $a = row('SELECT * FROM admins WHERE id=?', [(int)$pend['id']]);
    if (!csrf_ok()) {
        $error = 'Your session expired. Please try again.';
    } elseif (!rate_peek('login2:' . (int)$pend['id'], 6, 900)) {
        $error = 'Too many wrong codes. Please wait 15 minutes.';
    } elseif ($a) {
        $code = trim((string)$_POST['code']);
        $ok = false;
        if (preg_match('/^\d{3}\s?\d{3}$/', $code) && ($step = totp_verify($a['totp_secret'], $code, (int)$a['last_step']))) {
            q('UPDATE admins SET last_step=? WHERE id=?', [$step, $a['id']]);
            $ok = true;
        } else {
            $rec = json_decode($a['recovery'], true) ?: [];
            $norm = strtolower(trim($code));
            foreach ($rec as $i => $h) {
                if (password_verify($norm, $h)) { // recovery codes work once
                    unset($rec[$i]);
                    q('UPDATE admins SET recovery=? WHERE id=?', [json_encode(array_values($rec)), $a['id']]);
                    $ok = true;
                    break;
                }
            }
        }
        if ($ok) {
            session_regenerate_id(true);
            $_SESSION = ['admin_id' => (int)$a['id'], 'admin_user' => $a['username'], 'admin_role' => $a['role'],
                'ua' => hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''), 'last' => time()];
            q('DELETE FROM rate_limits WHERE k=?', ['login2:' . (int)$a['id']]);
            header('Location: index.php');
            exit;
        }
        rate_limit('login2:' . (int)$pend['id'], 6, 900);
        $error = 'That code is not right. Try the newest one from your app, or a recovery code.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    unset($_SESSION['pending_2fa']);
    $pend = null;
    $user = clean_text($_POST['username'] ?? '', 32);
    $pass = (string)($_POST['password'] ?? '');
    usleep(random_int(150000, 350000)); // blunt timing guesses

    if (!csrf_ok()) {
        $error = 'Your session expired. Please try again.';
    } elseif (!rate_peek('login-ip:' . ip_hash(), 8, 900) || !rate_peek('login-u:' . strtolower($user), 8, 900)) {
        $error = 'Too many failed attempts. Please wait 15 minutes and try again.';
    } else {
        $a = row('SELECT * FROM admins WHERE username = ? COLLATE NOCASE', [$user]);
        // always run a hash check so timing doesn't reveal whether the user exists
        $hash = $a['pass_hash'] ?? '$2y$10$dMdQc3HOyCA/g/lDxkZu5OITZp96/Y77BXOsUwtthUpMtXfcO1Z2.';
        if ($a && password_verify($pass, $hash) && (int)$a['totp_on'] === 1) {
            session_regenerate_id(true);
            $_SESSION = ['pending_2fa' => ['id' => (int)$a['id'], 't' => time()]];
            q('DELETE FROM rate_limits WHERE k IN (?,?)', ['login-ip:' . ip_hash(), 'login-u:' . strtolower($user)]);
            header('Location: login.php');
            exit;
        }
        if ($a && password_verify($pass, $hash)) {
            session_regenerate_id(true);
            $_SESSION = [
                'admin_id' => (int)$a['id'],
                'admin_user' => $a['username'],
                'admin_role' => $a['role'],
                'ua' => hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? ''),
                'last' => time(),
            ];
            if (password_needs_rehash($a['pass_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE admins SET pass_hash=? WHERE id=?', [password_hash($pass, PASSWORD_DEFAULT), $a['id']]);
            }
            q('DELETE FROM rate_limits WHERE k IN (?,?)', ['login-ip:' . ip_hash(), 'login-u:' . strtolower($user)]);
            header('Location: index.php');
            exit;
        }
        rate_limit('login-ip:' . ip_hash(), 8, 900);
        rate_limit('login-u:' . strtolower($user), 8, 900);
        $error = 'Incorrect username or password.';
    }
}
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Admin login</title>
<link rel="stylesheet" href="../<?= e(asset_v('assets/admin.css')) ?>">
</head><body class="auth-body">
<div class="auth-card">
  <div class="auth-logo">🎅</div>
  <h1>Admin login</h1>
  <?php if (isset($_GET['restored'])): ?><p class="ok-box">Backup restored. Please log in with the accounts from that backup.</p><?php endif; ?>
  <?php if ($error): ?><p class="err-box"><?= e($error) ?></p><?php endif; ?>
  <?php if ($pend): ?>
  <p class="muted" style="text-align:center">Enter the 6-digit code from your authenticator app.<br>Lost your phone? Use one of your recovery codes instead.</p>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <label>Code <input name="code" required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="12" style="letter-spacing:.2em;text-align:center;font-size:1.3rem"></label>
    <button class="btn primary" type="submit">Verify</button>
  </form>
  <p class="muted" style="text-align:center;margin-top:16px"><a href="login.php?cancel=1">← Start over</a></p>
  <?php else: ?>
  <form method="post" autocomplete="on">
    <?= csrf_field() ?>
    <label>Username <input name="username" required autofocus autocomplete="username"></label>
    <label>Password <input name="password" type="password" required autocomplete="current-password"></label>
    <button class="btn primary" type="submit">Log in</button>
  </form>
  <?php endif; ?>
  <p class="muted" style="text-align:center;margin-top:16px"><a href="../">← Back to the map</a></p>
</div>
</body></html>
