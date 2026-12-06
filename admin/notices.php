<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$styles = ['holiday' => '🎄 Holiday (red glow)', 'info' => '💙 Info (blue)', 'urgent' => '🟠 Important (orange)', 'success' => '💚 Good news (green)'];
$freqs = [
    'session' => 'Once per visit (again after they close the browser)',
    'daily'   => 'Once per day',
    'once'    => 'Only once ever per visitor',
    'always'  => 'Every time the page loads',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($do === 'delete' && $id) {
        q('DELETE FROM notices WHERE id=?', [$id]);
        flash('Notice deleted.');
    } elseif ($do === 'toggle' && $id) {
        q('UPDATE notices SET active = 1 - active, updated_at=? WHERE id=?', [now(), $id]);
        flash('Notice updated.');
    } elseif ($do === 'save') {
        $title = clean_text($_POST['title'] ?? '', 80);
        $msg = clean_text($_POST['message'] ?? '', 600, true);
        $emoji = mb_substr(clean_text($_POST['emoji'] ?? '', 8), 0, 4) ?: '🎄';
        $style = isset($styles[$_POST['style'] ?? '']) ? $_POST['style'] : 'holiday';
        $freq = isset($freqs[$_POST['frequency'] ?? '']) ? $_POST['frequency'] : 'session';
        $btnText = clean_text($_POST['button_text'] ?? '', 30);
        $btnUrl = clean_url($_POST['button_url'] ?? '');
        $start = clean_datetime($_POST['start_at'] ?? '');
        $end = clean_datetime($_POST['end_at'] ?? '');
        $active = !empty($_POST['active']) ? 1 : 0;
        $inst = !empty($_POST['show_install']) ? 1 : 0;
        $err = '';
        if ($title === '' && $msg === '') {
            $err = 'Please enter a title or a message.';
        } elseif ($btnUrl === false) {
            $err = 'The button link must be a valid web address (like https://example.com).';
        } elseif ($btnUrl !== '' && $btnText === '') {
            $btnText = 'Learn more';
        } elseif ($start && $end && $end <= $start) {
            $err = 'The end time must be after the start time.';
        }
        if ($err) {
            flash($err, 'err');
            header('Location: notices.php' . ($id ? '?edit=' . $id : '?new=1'));
            exit;
        }
        if ($btnUrl === '') {
            $btnText = '';
        }
        if ($id) {
            q('UPDATE notices SET title=?,message=?,emoji=?,style=?,button_text=?,button_url=?,start_at=?,end_at=?,frequency=?,active=?,show_install=?,updated_at=? WHERE id=?',
                [$title, $msg, $emoji, $style, $btnText, $btnUrl, $start, $end, $freq, $active, $inst, now(), $id]);
            flash('Notice saved.');
        } else {
            q('INSERT INTO notices (title,message,emoji,style,button_text,button_url,start_at,end_at,frequency,active,show_install,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$title, $msg, $emoji, $style, $btnText, $btnUrl, $start, $end, $freq, $active, $inst, now(), now()]);
            flash('Notice created.');
        }
    }
    header('Location: notices.php');
    exit;
}

$editId = (int)($_GET['edit'] ?? 0);
$e = $editId ? row('SELECT * FROM notices WHERE id=?', [$editId]) : null;
$showForm = $e || isset($_GET['new']);
$v = $e ?: ['id' => 0, 'title' => '', 'message' => '', 'emoji' => '🎄', 'style' => 'holiday', 'button_text' => '', 'button_url' => '',
    'start_at' => '', 'end_at' => '', 'frequency' => 'session', 'active' => 1, 'show_install' => 0];
$toLocal = function (string $s): string { return $s === '' ? '' : str_replace(' ', 'T', $s); };
$all = rows('SELECT * FROM notices ORDER BY (active=1) DESC, id DESC');
$labels = ['live' => ['Live now', 'approved'], 'scheduled' => ['Scheduled', 'pending'], 'expired' => ['Expired', 'rejected'], 'off' => ['Turned off', 'hidden']];

admin_head('Pop-up notices', 'notices');
?>
<h1>Pop-up notices</h1>
<p class="muted">Show a message in a pop-up when people visit the map: opening night, a weather closure, a new feature. Set a start and end time and it turns on and off by itself. Times use the server's time zone (<?= e(date('T')) ?>, now <?= e(date('M j, g:i a')) ?>).</p>

<?php if (!$showForm): ?>
  <p><a class="btn primary" href="?new=1"><i class="fa-solid fa-plus"></i> New notice</a></p>
<?php endif; ?>

<?php if ($showForm): ?>
<div class="box form">
  <h2><?= $e ? 'Edit notice' : 'New notice' ?></h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
    <div class="grid2" style="grid-template-columns:80px 1fr">
      <label>Emoji <input name="emoji" maxlength="4" value="<?= e($v['emoji']) ?>"></label>
      <label>Title <input name="title" maxlength="80" value="<?= e($v['title']) ?>" placeholder="Opening night is Dec 1st!"></label>
    </div>
    <label>Message <textarea name="message" rows="4" maxlength="600" placeholder="Lights go on at 5:30 pm. Bring cocoa!"><?= e($v['message']) ?></textarea></label>
    <div class="grid2">
      <label>Button text <small>(optional)</small> <input name="button_text" maxlength="30" value="<?= e($v['button_text']) ?>" placeholder="See the schedule"></label>
      <label>Button link <input name="button_url" maxlength="255" value="<?= e($v['button_url']) ?>" placeholder="https://"></label>
    </div>
    <div class="grid2">
      <label>Start showing <small>(blank = right away)</small> <input type="datetime-local" name="start_at" value="<?= e($toLocal($v['start_at'])) ?>"></label>
      <label>Stop showing <small>(blank = until you turn it off)</small> <input type="datetime-local" name="end_at" value="<?= e($toLocal($v['end_at'])) ?>"></label>
    </div>
    <div class="grid2">
      <label>Look
        <select name="style"><?php foreach ($styles as $k => $l): ?><option value="<?= $k ?>" <?= $v['style'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
      </label>
      <label>How often does each visitor see it?
        <select name="frequency"><?php foreach ($freqs as $k => $l): ?><option value="<?= $k ?>" <?= $v['frequency'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
      </label>
    </div>
    <label class="inline"><input type="checkbox" name="show_install" value="1" <?= !empty($v['show_install']) ? 'checked' : '' ?>> Add an <b>“Install the app on your phone”</b> button (only shown on devices that can install it, and not to people who already have it)</label>
    <label class="inline"><input type="checkbox" name="active" value="1" <?= $v['active'] ? 'checked' : '' ?>> Enabled (uncheck to switch it off without deleting)</label>
    <p style="display:flex;gap:10px;flex-wrap:wrap">
      <button class="btn primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save notice</button>
      <?php if ($e): ?><a class="btn" target="_blank" href="../?preview_notice=<?= (int)$e['id'] ?>"><i class="fa-regular fa-eye"></i> Preview (save first)</a><?php endif; ?>
      <a class="btn ghost" href="notices.php">Cancel</a>
    </p>
  </form>
</div>
<?php endif; ?>

<div class="box">
  <?php if (!$all): ?>
    <p class="muted">No notices yet. Click "New notice" to create your first one.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Notice</th><th>Shows</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($all as $n): $st = notice_status($n); ?>
      <tr>
        <td><strong><?= e($n['emoji']) ?> <?= e($n['title'] ?: mb_substr($n['message'], 0, 40)) ?></strong><br><small><?= e($freqs[$n['frequency']] ?? '') ?></small></td>
        <td><small><?= $n['start_at'] ? e(date('M j, g:ia', strtotime($n['start_at']))) : 'Right away' ?> → <?= $n['end_at'] ? e(date('M j, g:ia', strtotime($n['end_at']))) : 'No end' ?></small></td>
        <td><?= status_badge_custom($labels[$st][0], $labels[$st][1]) ?></td>
        <td>
          <div class="row-actions">
            <a class="btn sm" href="?edit=<?= (int)$n['id'] ?>"><i class="fa-solid fa-pen"></i> Edit</a>
            <a class="btn sm ghost" target="_blank" href="../?preview_notice=<?= (int)$n['id'] ?>">Preview</a>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="toggle"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><button class="btn sm ghost" type="submit"><?= $n['active'] ? 'Turn off' : 'Turn on' ?></button></form>
            <form method="post" data-confirm="Delete this notice?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><button class="btn sm ghost" type="submit" title="Delete"><i class="fa-regular fa-trash-can"></i></button></form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php admin_foot(); ?>
