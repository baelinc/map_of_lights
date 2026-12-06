<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$dir = backup_dir();
$valid = fn(string $n) => (bool)preg_match('/^backup-\d{4}-\d{2}-\d{2}_\d{6}(-[a-f0-9]{8})?\.zip$/', $n) && is_file($dir . '/' . $n);

if (isset($_GET['download'])) {
    $n = (string)$_GET['download'];
    if (!$valid($n)) {
        http_response_code(404);
        exit('Not found');
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $n . '"');
    header('Content-Length: ' . filesize($dir . '/' . $n));
    header('X-Content-Type-Options: nosniff');
    readfile($dir . '/' . $n);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'now') {
        $n = make_backup();
        flash($n !== '' ? "Backup created: $n" : 'The backup could not be created (is the PHP zip extension available?).', $n !== '' ? 'ok' : 'err');
    } elseif ($do === 'delete' && $valid((string)($_POST['name'] ?? ''))) {
        @unlink($dir . '/' . $_POST['name']);
        flash('Backup deleted.');
    } elseif ($do === 'restore' || $do === 'restore_upload') {
        $me = row('SELECT * FROM admins WHERE id=?', [(int)$_SESSION['admin_id']]);
        $err = '';
        if (!is_full_admin()) {
            $err = 'Only a full admin can restore.';
        } elseif (!$me || !password_verify((string)($_POST['pw'] ?? ''), $me['pass_hash'])) {
            $err = 'Your password was not right, so nothing was changed.';
        } elseif (strtoupper(trim((string)($_POST['word'] ?? ''))) !== 'RESTORE') {
            $err = 'Type the word RESTORE to confirm. Nothing was changed.';
        } elseif ($do === 'restore') {
            $n = (string)($_POST['name'] ?? '');
            $err = $valid($n) ? restore_backup($dir . '/' . $n) : 'That backup was not found.';
        } else {
            $f = $_FILES['zipfile'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                $err = 'The file did not upload (it may be larger than the server allows, ' . e(ini_get('upload_max_filesize')) . ').';
            } else {
                $err = restore_backup($f['tmp_name']);
            }
        }
        if ($err !== '') {
            flash($err, 'err');
        } else {
            // the restored site has its own admin accounts, so sign in again
            $_SESSION = [];
            header('Location: login.php?restored=1');
            exit;
        }
    } elseif ($do === 'auto') {
        $f = (string)($_POST['backup_freq'] ?? 'daily');
        set_setting('backup_freq', in_array($f, ['daily', 'weekly', 'monthly', 'off'], true) ? $f : 'daily');
        set_setting('auto_backup', $f === 'off' ? '0' : '1');
        set_setting('backup_hour', (string)max(0, min(23, (int)($_POST['backup_hour'] ?? 2))));
        set_setting('backup_dow', (string)max(0, min(6, (int)($_POST['backup_dow'] ?? 0))));
        set_setting('backup_dom', (string)max(1, min(28, (int)($_POST['backup_dom'] ?? 1))));
        set_setting('backup_keep', (string)max(3, min(120, (int)($_POST['backup_keep'] ?? 14))));
        flash('Backup schedule saved.');
    }
    header('Location: backups.php');
    exit;
}
$files = glob($dir . '/backup-*.zip') ?: [];
rsort($files);
admin_head('Backups', 'backups');
?>
<h1><i class="fa-solid fa-life-ring"></i> Backups</h1>
<p class="muted">A backup holds your whole database (displays, messages, settings, admin accounts) and every uploaded picture. A new one is made automatically on the schedule you choose below. <b>Download one now and then and keep it somewhere other than this web host</b>, because a backup stored on the same server can't help if the server itself is lost.</p>
<form method="post" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin:12px 0">
  <?= csrf_field() ?><input type="hidden" name="do" value="now"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk"></i> Back up now</button>
  <span class="muted">Last automatic backup: <?= setting('last_backup') !== '' ? e(setting('last_backup')) : 'none yet' ?></span>
</form>
<form method="post" class="inline-form" style="margin:10px 0"><?= csrf_field() ?><input type="hidden" name="do" value="auto">
  <?php $fq = setting('backup_freq', 'daily'); if (setting('auto_backup', '1') !== '1') { $fq = 'off'; } ?>
  <label>Automatic backups
    <select name="backup_freq"><?php foreach (['daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month', 'off' => 'Off'] as $k => $l): ?><option value="<?= $k ?>" <?= $fq === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
  <label>On <select name="backup_dow"><?php foreach (['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'] as $n => $l): ?><option value="<?= $n ?>" <?= (int)setting('backup_dow', '0') === $n ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select> <small class="muted">(weekly)</small></label>
  <label>Day <select name="backup_dom"><?php for ($n = 1; $n <= 28; $n++): ?><option value="<?= $n ?>" <?= (int)setting('backup_dom', '1') === $n ? 'selected' : '' ?>><?= $n ?></option><?php endfor; ?></select> <small class="muted">(monthly)</small></label>
  <label>Around <select name="backup_hour"><?php for ($n = 0; $n < 24; $n++): ?><option value="<?= $n ?>" <?= (int)setting('backup_hour', '2') === $n ? 'selected' : '' ?>><?= date('g A', mktime($n, 0, 0, 1, 1, 2000)) ?></option><?php endfor; ?></select></label>
  <label>Keep newest <select name="backup_keep"><?php foreach ([7, 14, 30, 60, 90] as $n): ?><option value="<?= $n ?>" <?= (int)setting('backup_keep', '14') === $n ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></label>
  <button class="btn primary" type="submit">Save schedule</button>
</form>
<p class="muted">Backups are made by the first visitor after the scheduled time (the site has to be visited for this to run). Times are <?= e(date_default_timezone_get()) ?> time.</p>
<?php if (!class_exists('ZipArchive')): ?><p class="form-error">This server does not have the PHP zip extension, so backups cannot be created. Ask IONOS to enable it, or tell me and I'll switch to a different method.</p><?php endif; ?>
<?php if (!$files): ?><p class="muted">No backups yet.</p><?php else: ?>
<div class="table-wrap"><table class="tbl"><tr><th>Backup</th><th>Size</th><th></th></tr>
<?php foreach ($files as $f): $n = basename($f); ?>
  <tr><td><?= e($n) ?></td><td><?= round(filesize($f) / 1048576, 2) ?> MB</td>
  <td style="display:flex;gap:6px;flex-wrap:wrap"><a class="btn sm" href="backups.php?download=<?= rawurlencode($n) ?>"><i class="fa-solid fa-download"></i> Download</a>
  <details class="menu"><summary class="btn sm"><i class="fa-solid fa-clock-rotate-left"></i> Restore</summary><div class="menu-pop" style="min-width:260px">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="restore"><input type="hidden" name="name" value="<?= e($n) ?>">
      <p class="muted" style="margin:0 0 6px">Replaces the current site with this backup. A safety copy of the current site is made first.</p>
      <input type="password" name="pw" placeholder="Your password" required autocomplete="current-password">
      <input name="word" placeholder="Type RESTORE" required autocomplete="off">
      <button class="btn sm danger" type="submit">Restore this backup</button></form></div></details>
  <form method="post" data-confirm="Delete this backup?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="name" value="<?= e($n) ?>"><button class="btn sm danger" type="submit"><i class="fa-solid fa-trash"></i></button></form></td></tr>
<?php endforeach; ?></table></div>
<?php endif; ?>
<h2 style="margin-top:24px"><i class="fa-solid fa-clock-rotate-left"></i> Restore from a backup file</h2>
<p class="muted">Use this for a backup you downloaded earlier, or to move the site to a new server. You can also use the Restore button next to any backup above. Restoring replaces <b>all</b> displays, messages, settings and admin accounts with what is in the backup (pictures are added back; none are deleted), then signs you out. Right before restoring, a safety copy of the current site is added to the list so you can undo it.</p>
<form method="post" enctype="multipart/form-data" class="inline-form"><?= csrf_field() ?><input type="hidden" name="do" value="restore_upload">
  <label>Backup file (.zip) <input type="file" name="zipfile" accept=".zip,application/zip" required></label>
  <label>Your password <input type="password" name="pw" required autocomplete="current-password"></label>
  <label>Type RESTORE <input name="word" required autocomplete="off" style="width:9em"></label>
  <button class="btn danger" type="submit">Restore</button>
</form>
<p class="muted">If your host won't accept a big upload (limit: <?= e(ini_get('upload_max_filesize')) ?>), upload the zip by FTP into <code>data/backups/</code> instead. It will appear in the list above with a Restore button once its name starts with <code>backup-</code>, e.g. <code>backup-2026-12-01_030000.zip</code>.</p>
<p class="muted">Times in file names are UTC.</p>
<?php admin_foot(); ?>
