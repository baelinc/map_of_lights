<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$me = row('SELECT * FROM admins WHERE id=?', [(int)$_SESSION['admin_id']]);
$full = is_full_admin();
$newCodes = null;

function pw_ok(string $p): bool
{
    return strlen($p) >= 10;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $go = function (string $m, string $t = 'ok') {
        flash($m, $t);
        header('Location: security.php');
        exit;
    };
    switch ($do) {
        case 'pw': // change my own password
            if (!password_verify((string)($_POST['cur'] ?? ''), $me['pass_hash'])) {
                $go('Your current password was not right.', 'err');
            }
            $n = (string)($_POST['new'] ?? '');
            if (!pw_ok($n) || $n !== (string)($_POST['new2'] ?? '')) {
                $go('The new password must be at least 10 characters and typed the same twice.', 'err');
            }
            q('UPDATE admins SET pass_hash=? WHERE id=?', [password_hash($n, PASSWORD_DEFAULT), $me['id']]);
            $go('Password changed.');
        case 'tfa_start':
            $_SESSION['tfa_secret'] = b32_encode(random_bytes(20));
            header('Location: security.php');
            exit;
        case 'tfa_confirm':
            $sec = (string)($_SESSION['tfa_secret'] ?? '');
            $step = $sec ? totp_verify($sec, (string)($_POST['code'] ?? '')) : 0;
            if (!$step) {
                $go('That code did not match. Check the time on your phone and try the newest code.', 'err');
            }
            $plain = new_recovery_codes();
            q('UPDATE admins SET totp_secret=?, totp_on=1, last_step=?, recovery=? WHERE id=?',
                [$sec, $step, json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $plain)), $me['id']]);
            unset($_SESSION['tfa_secret']);
            $_SESSION['show_codes'] = $plain; // shown once
            $go('Two-step login is ON. Save your recovery codes below.');
        case 'tfa_cancel':
            unset($_SESSION['tfa_secret']);
            $go('Setup cancelled.');
        case 'tfa_off':
            if (!password_verify((string)($_POST['cur'] ?? ''), $me['pass_hash'])) {
                $go('Enter your current password to turn this off.', 'err');
            }
            q("UPDATE admins SET totp_on=0, totp_secret='', recovery='[]' WHERE id=?", [$me['id']]);
            $go('Two-step login turned off.');
        case 'tfa_codes':
            if (!password_verify((string)($_POST['cur'] ?? ''), $me['pass_hash'])) {
                $go('Enter your current password to make new recovery codes.', 'err');
            }
            $plain = new_recovery_codes();
            q('UPDATE admins SET recovery=? WHERE id=?', [json_encode(array_map(fn($c) => password_hash($c, PASSWORD_DEFAULT), $plain)), $me['id']]);
            $_SESSION['show_codes'] = $plain;
            $go('New recovery codes made. The old ones no longer work.');
    }
    if (!$full) {
        $go('Only a full admin can manage users.', 'err');
    }
    $uid = (int)($_POST['uid'] ?? 0);
    $u = $uid ? row('SELECT * FROM admins WHERE id=?', [$uid]) : null;
    $admins = (int)val("SELECT COUNT(*) FROM admins WHERE role='admin'");
    switch ($do) {
        case 'user_add':
            $name = clean_text($_POST['username'] ?? '', 32);
            $pw = (string)($_POST['password'] ?? '');
            $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'moderator';
            if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/', $name)) {
                $go('Usernames are 3–32 letters, numbers, dot, dash or underscore.', 'err');
            }
            if (!pw_ok($pw)) {
                $go('Give them a temporary password of at least 10 characters.', 'err');
            }
            if (row('SELECT 1 FROM admins WHERE username=? COLLATE NOCASE', [$name])) {
                $go('That username is already used.', 'err');
            }
            q('INSERT INTO admins (username,pass_hash,created_at,role) VALUES (?,?,?,?)', [$name, password_hash($pw, PASSWORD_DEFAULT), now(), $role]);
            $go("Created $name ($role). Tell them to log in and change the password.");
        case 'user_pw':
            if (!$u || !pw_ok((string)($_POST['password'] ?? ''))) {
                $go('Choose a new password of at least 10 characters.', 'err');
            }
            q('UPDATE admins SET pass_hash=? WHERE id=?', [password_hash((string)$_POST['password'], PASSWORD_DEFAULT), $uid]);
            $go('Password reset for ' . $u['username'] . '.');
        case 'user_role':
            $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'moderator';
            if (!$u) {
                $go('Unknown user.', 'err');
            }
            if ($u['role'] === 'admin' && $role !== 'admin' && $admins <= 1) {
                $go('There must always be at least one full admin.', 'err');
            }
            q('UPDATE admins SET role=? WHERE id=?', [$role, $uid]);
            $go($u['username'] . ' is now a ' . $role . '.');
        case 'user_2fa_off':
            if ($u) {
                q("UPDATE admins SET totp_on=0, totp_secret='', recovery='[]' WHERE id=?", [$uid]);
                $go('Two-step login reset for ' . $u['username'] . '. They can set it up again.');
            }
            break;
        case 'user_del':
            if (!$u || $uid === (int)$me['id']) {
                $go('You cannot delete your own account.', 'err');
            }
            if ($u['role'] === 'admin' && $admins <= 1) {
                $go('There must always be at least one full admin.', 'err');
            }
            q('DELETE FROM admins WHERE id=?', [$uid]);
            $go('Deleted ' . $u['username'] . '.');
    }
    $go('Nothing to do.', 'err');
}

$codes = $_SESSION['show_codes'] ?? null;
unset($_SESSION['show_codes']);
$setup = $_SESSION['tfa_secret'] ?? '';
$uri = $setup ? 'otpauth://totp/' . rawurlencode(setting('site_title') . ':' . $me['username']) . '?secret=' . $setup . '&issuer=' . rawurlencode(setting('site_title')) . '&digits=6&period=30' : '';
$users = $full ? rows('SELECT * FROM admins ORDER BY username COLLATE NOCASE') : [];

admin_head('Security', 'security');
?>
<h1>Security</h1>

<?php if ($codes): ?>
<section class="card" style="border:2px solid #ffd166">
  <h2>Your recovery codes</h2>
  <p>Each one works <strong>once</strong> if you lose your phone. Save them somewhere safe (a password manager or a printout). <strong>They will not be shown again.</strong></p>
  <pre style="font-size:1.2rem;line-height:1.7"><?= e(implode("\n", $codes)) ?></pre>
</section>
<?php endif; ?>

<section class="card">
  <h2><i class="fa-solid fa-mobile-screen"></i> Two-step login <?= $me['totp_on'] ? '<span class="st approved">ON</span>' : '<span class="st pending">OFF</span>' ?></h2>
  <?php if ($setup): ?>
    <p>1. Open an authenticator app (Google Authenticator, Microsoft Authenticator, Authy, 1Password…) and scan this code.</p>
    <canvas id="qr2fa" data-uri="<?= e($uri) ?>" style="background:#fff;padding:10px;border-radius:8px"></canvas>
    <p class="muted">Can't scan? Type this key in instead: <code><?= e(trim(chunk_split($setup, 4, ' '))) ?></code></p>
    <form method="post" class="inline-form">
      <?= csrf_field() ?><input type="hidden" name="do" value="tfa_confirm">
      <label>2. Enter the 6-digit code it shows <input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required style="width:9em"></label>
      <button class="btn primary" type="submit">Turn on</button>
    </form>
    <form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="do" value="tfa_cancel"><button class="btn ghost" type="submit">Cancel</button></form>
  <?php elseif ($me['totp_on']): ?>
    <p>Logging in needs your password <em>and</em> a code from your phone. <?= count(json_decode($me['recovery'], true) ?: []) ?> recovery codes left.</p>
    <form method="post" class="inline-form"><?= csrf_field() ?>
      <label>Current password <input type="password" name="cur" required autocomplete="current-password"></label>
      <button class="btn" name="do" value="tfa_codes" type="submit">Make new recovery codes</button>
      <button class="btn danger" name="do" value="tfa_off" type="submit">Turn off</button>
    </form>
  <?php else: ?>
    <p>Strongly recommended: even if someone learns your password, they can't get in without your phone.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="tfa_start"><button class="btn primary" type="submit">Set up two-step login</button></form>
  <?php endif; ?>
</section>

<section class="card">
  <h2><i class="fa-solid fa-key"></i> Change my password</h2>
  <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="do" value="pw">
    <label>Current <input type="password" name="cur" required autocomplete="current-password"></label>
    <label>New (10+ characters) <input type="password" name="new" required minlength="10" autocomplete="new-password"></label>
    <label>Again <input type="password" name="new2" required minlength="10" autocomplete="new-password"></label>
    <button class="btn primary" type="submit">Change</button>
  </form>
</section>

<?php if ($full): ?>
<section class="card">
  <h2><i class="fa-solid fa-users"></i> Users</h2>
  <p class="muted"><strong>Admin</strong> can do everything. <strong>Moderator</strong> can approve/reject/hide displays, review change requests and read messages — but can't delete, change settings, see analytics or backups.</p>
  <table class="tbl"><thead><tr><th>User</th><th>Role</th><th>2-step</th><th>Actions</th></tr></thead><tbody>
  <?php foreach ($users as $u): ?>
    <tr>
      <td><strong><?= e($u['username']) ?></strong><?= (int)$u['id'] === (int)$me['id'] ? ' <span class="muted">(you)</span>' : '' ?></td>
      <td><?= e($u['role']) ?></td>
      <td><?= $u['totp_on'] ? 'On' : '—' ?></td>
      <td>
        <details class="menu"><summary class="btn small">Manage</summary><div class="menu-pop" style="min-width:260px">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
            <input type="password" name="password" placeholder="New password (10+)" minlength="10" autocomplete="new-password">
            <button class="btn small" name="do" value="user_pw" type="submit">Reset password</button>
            <button class="btn small" name="do" value="user_role" type="submit">Make <?= $u['role'] === 'admin' ? 'moderator' : 'admin' ?></button>
            <input type="hidden" name="role" value="<?= $u['role'] === 'admin' ? 'moderator' : 'admin' ?>">
            <?php if ($u['totp_on']): ?><button class="btn small" name="do" value="user_2fa_off" type="submit">Reset 2-step</button><?php endif; ?>
            <?php if ((int)$u['id'] !== (int)$me['id']): ?><button class="btn small danger" name="do" value="user_del" type="submit">Delete</button><?php endif; ?>
          </form>
        </div></details>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table>
  <h3>Add a user</h3>
  <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="do" value="user_add">
    <label>Username <input name="username" required maxlength="32"></label>
    <label>Temporary password <input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <label>Role <select name="role"><option value="moderator">Moderator</option><option value="admin">Admin</option></select></label>
    <button class="btn primary" type="submit">Add</button>
  </form>
</section>
<?php endif; ?>
<?php admin_foot('qrcode.js,admin-2fa.js'); ?>
