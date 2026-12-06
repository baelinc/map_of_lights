<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';
require_once __DIR__ . '/../includes/updater.php';

$me = row('SELECT * FROM admins WHERE id=?', [(int)$_SESSION['admin_id']]);
$pwOk = fn() => $me && password_verify((string)($_POST['pw'] ?? ''), $me['pass_hash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $go = function (string $m, string $t = 'ok') {
        flash($m, $t);
        header('Location: updates.php');
        exit;
    };
    if ($do === 'check') {
        $r = upd_latest(true);
        $go(isset($r['error']) ? $r['error'] : 'Checked.', isset($r['error']) ? 'err' : 'ok');
    }
    if (trim((string)($_POST['pw'] ?? '')) === '') {
        $go('Please type your password in the password box first. Nothing was changed.', 'err');
    }
    if (!$pwOk()) {
        $go('That password was not right, so nothing was changed.', 'err');
    }
    if ($do === 'save') {
        $repo = trim((string)($_POST['repo'] ?? ''));
        $branch = trim((string)($_POST['branch'] ?? 'main'));
        if (!preg_match('~^[A-Za-z0-9_.-]{1,60}/[A-Za-z0-9_.-]{1,100}$~', $repo) || !preg_match('~^[A-Za-z0-9_./-]{1,60}$~', $branch) || strpos($branch, '..') !== false) {
            $go('Use the form owner/name for the repository (like baelinc/map_of_lights), and a plain branch name.', 'err');
        }
        set_setting('update_repo', $repo);
        set_setting('update_branch', $branch);
        if (($_POST['token'] ?? '') !== '') {
            set_setting('update_token', trim((string)$_POST['token']));
        }
        if (!empty($_POST['clear_token'])) {
            set_setting('update_token', '');
        }
        set_setting('update_cache', '{}');
        $go('Update source saved.');
    }
    if ($do === 'mark') {
        $l = upd_latest(true);
        if (isset($l['sha'])) {
            set_setting('installed_sha', $l['sha']);
            set_setting('installed_at', date('Y-m-d H:i'));
            $go('Recorded: this site is on the latest version.');
        }
        $go($l['error'] ?? 'Could not check.', 'err');
    }
    if ($do === 'update') {
        if (strtoupper(trim((string)($_POST['word'] ?? ''))) !== 'UPDATE') {
            $go('Type the word UPDATE to confirm. Nothing was changed.', 'err');
        }
        $l = upd_latest(true);
        if (!isset($l['sha'])) {
            $go($l['error'] ?? 'Could not check for updates.', 'err');
        }
        $err = upd_run($l['sha']);
        if ($err !== '') {
            $go($err, 'err');
        }
        $go('Updated to ' . substr($l['sha'], 0, 7) . ' — ' . $l['msg'] . '. A full backup was made first; use "Undo last update" if anything looks wrong.');
    }
    if ($do === 'undo') {
        $s = upd_last_snapshot();
        if ($s === '' || !upd_restore(upd_snap_dir() . '/' . $s)) {
            $go('There is no update to undo.', 'err');
        }
        $meta = json_decode((string)file_get_contents(upd_snap_dir() . '/' . $s . '/meta.json'), true);
        set_setting('installed_sha', (string)($meta['prev'] ?? ''));
        upd_rm_tree(upd_snap_dir() . '/' . $s);
        $go('The last update was undone. Files are back to how they were before it.');
    }
    $go('Please press one of the buttons below the password box.', 'err');
}

$latest = upd_latest();
$inst = setting('installed_sha');
$state = isset($latest['error']) ? 'error' : ($inst === '' ? 'unknown' : ($inst === $latest['sha'] ? 'current' : 'behind'));
$snap = upd_last_snapshot();
admin_head('Updates', 'updates');
?>
<h1><i class="fa-solid fa-cloud-arrow-down"></i> Updates</h1>
<p class="muted">Checks the code repository for a newer version of this program and installs it for you. Your displays, photos, settings, accounts and <code>config.local.php</code> are never touched. A full backup is made before every update, and the update can be undone.</p>

<div class="box form">
  <h2>Version</h2>
  <p>Source: <b><?= e(upd_repo() ?: '(not set)') ?></b> <span class="muted">(branch <?= e(upd_branch()) ?>)</span></p>
  <p>This site is on: <b><?= $inst !== '' ? e(substr($inst, 0, 7)) : 'not recorded yet' ?></b><?= setting('installed_at') ? ' <span class="muted">(installed ' . e(setting('installed_at')) . ')</span>' : '' ?></p>
  <?php if ($state === 'error'): ?>
    <p class="form-error"><?= e($latest['error']) ?></p>
  <?php else: ?>
    <p>Newest available: <b><?= e(substr($latest['sha'], 0, 7)) ?></b> — <?= e($latest['msg']) ?> <span class="muted"><?= e(substr((string)$latest['date'], 0, 10)) ?></span></p>
    <p><?php
      if ($state === 'current') echo '<span class="st approved">UP TO DATE</span>';
      elseif ($state === 'behind') echo '<span class="st pending">UPDATE AVAILABLE</span>';
      else echo '<span class="st pending">NOT LINKED YET</span> <span class="muted">This site has not been connected to a version. If you just uploaded the newest files yourself, press "Mark as up to date". Otherwise install the newest version below.</span>';
    ?></p>
  <?php endif; ?>
  <form method="post" style="display:inline"><?= csrf_field() ?><button class="btn sm" name="do" value="check" type="submit"><i class="fa-solid fa-rotate"></i> Check now</button></form>
</div>

<form method="post" id="upd-form"><?= csrf_field() ?>
<button type="submit" name="do" value="noop" hidden tabindex="-1" aria-hidden="true"></button><?php /* catches the Enter key so it never triggers a real action */ ?>
<div class="box form">
  <h2><i class="fa-solid fa-key"></i> Your password</h2>
  <p class="muted">Type your admin password once here. It is used for whichever button you press below (Update, Mark, Undo, Save).</p>
  <label>Password <input type="password" name="pw" autocomplete="current-password" style="max-width:320px"></label>
</div>

<?php if ($state === 'behind' || $state === 'unknown'): ?>
<div class="box form">
  <h2><?= $state === 'behind' ? 'Install the update' : 'Install the newest version' ?></h2>
  <label>Type UPDATE to confirm <input name="word" autocomplete="off" style="width:8em"></label>
  <button class="btn primary" type="submit" name="do" value="update"><i class="fa-solid fa-cloud-arrow-down"></i> Update now</button>
  <p class="muted">This takes a few seconds. The site keeps running; the database upgrades itself on the next visit.</p>
  <?php if ($state === 'unknown'): ?>
  <p class="muted">Already uploaded the newest files yourself? Just record that, without installing anything:</p>
  <button class="btn" type="submit" name="do" value="mark">Mark as up to date (don't install)</button>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($snap !== ''): ?>
<div class="box form">
  <h2>Undo</h2>
  <p class="muted">Put the program files back to how they were before the last update (your data is not affected).</p>
  <button class="btn" type="submit" name="do" value="undo" data-confirm="Undo the last update?"><i class="fa-solid fa-rotate-left"></i> Undo last update</button>
</div>
<?php endif; ?>

<div class="box form">
  <h2>Update source</h2>
  <p class="muted">The code on this site is replaced with code from this GitHub repository, so only point it at a repository you trust.</p>
  <div class="grid2">
    <label>Repository <input name="repo" value="<?= e(upd_repo()) ?>" placeholder="owner/name"></label>
    <label>Branch <input name="branch" value="<?= e(upd_branch()) ?>"></label>
  </div>
  <label>Access token <small class="muted">(only for a private repository<?= setting('update_token') !== '' ? '; one is saved' : '' ?>)</small> <input type="password" name="token" autocomplete="new-password" placeholder="<?= setting('update_token') !== '' ? '•••••• (leave blank to keep)' : 'optional' ?>"></label>
  <?php if (setting('update_token') !== ''): ?><label class="inline"><input type="checkbox" name="clear_token" value="1"> Remove the saved token</label><?php endif; ?>
  <button class="btn" type="submit" name="do" value="save">Save source</button>
</div>
</form>
<?php admin_foot(); ?>
