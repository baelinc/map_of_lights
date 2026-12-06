<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

const BATCH = 40; // emails per click, so a shared host is never overwhelmed

function renewal_mail(array $d, int $year, bool $reminder): bool
{
    $url = edit_link_url((int)$d['id'], false);
    $hi = 'Hi' . ($d['contact_name'] ? ' ' . $d['contact_name'] : '') . ",\n\n";
    $body = $hi . ($reminder ? "A quick reminder: " : '') . "the " . setting('site_title') . " is getting ready for the $year season, and we'd love to keep \"" . $d['name'] . "\" on the map.\n\n"
        . "Please open your private link and press the \"Yes, we're decorating this year!\" button. It takes about ten seconds. While you're there you can also update your hours, photos, music station or anything else that changed.\n\n"
        . "$url\n\n"
        . "If you are not decorating this year, you don't need to do anything. We'll hide your display until you're back, and you can bring it back any time with the same link.\n\nThank you for sharing the holiday cheer!\n";
    return send_mail($d['contact_email'], ($reminder ? 'Reminder: ' : '') . "Are you decorating in $year? Please confirm your display", $body);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $year = season_year();
    $started = setting('season_started');
    if ($do === 'start') {
        $y = (int)($_POST['year'] ?? 0);
        if ($y < 2020 || $y > 2100) {
            flash('Please enter a valid year.', 'err');
        } else {
            set_setting('season_year', (string)$y);
            set_setting('season_started', now());
            flash("The $y renewal is open. Now send the emails below.");
        }
    } elseif ($do === 'stop') {
        set_setting('season_started', '');
        flash('Renewal closed. Owners no longer see the confirm button.');
    } elseif (($do === 'send_first' || $do === 'send_remind') && $started !== '') {
        $remind = $do === 'send_remind';
        $cond = $remind
            ? "renewal_sent_at<>'' AND renewal_sent_at >= ? AND renewal_sent_at < ?"
            : "(renewal_sent_at='' OR renewal_sent_at < ?) AND ?<>''";
        $params = $remind ? [$started, date('Y-m-d H:i:s', time() - 5 * 86400)] : [$started, '1'];
        $list = rows("SELECT * FROM displays WHERE status IN ('approved','hidden') AND contact_email<>'' AND season_confirmed<>? AND $cond ORDER BY id LIMIT " . BATCH, array_merge([$year], $params));
        $ok = $bad = 0;
        foreach ($list as $d) {
            if (renewal_mail($d, $year, $remind)) {
                $ok++;
                q('UPDATE displays SET renewal_sent_at=? WHERE id=?', [now(), $d['id']]);
            } else {
                $bad++;
            }
        }
        flash(($list ? "Sent $ok email(s)" . ($bad ? ", $bad failed (check Settings > Send emails from)" : '') . '. ' : 'Nobody is waiting for that email right now. ') . ($list && count($list) === BATCH ? 'There may be more: press the button again.' : ''), $bad ? 'err' : 'ok');
    } elseif ($do === 'hide_unconfirmed' && ($_POST['confirm'] ?? '') === 'HIDE') {
        $n = q('UPDATE displays SET status="hidden", hidden_by_renewal=1 WHERE status="approved" AND season_confirmed<>?', [$year])->rowCount();
        flash("$n display(s) that did not confirm were hidden from the map. They reappear automatically when the owner confirms.");
    } elseif ($do === 'hide_unconfirmed') {
        flash('Type HIDE in the box to confirm.', 'err');
    } elseif ($do === 'unhide_all') {
        $n = q('UPDATE displays SET status="approved", hidden_by_renewal=0 WHERE hidden_by_renewal=1')->rowCount();
        flash("$n display(s) brought back onto the map.");
    } elseif ($do === 'mark' && ($id = (int)($_POST['id'] ?? 0))) {
        confirm_season($id);
        flash('Marked as confirmed.');
    }
    header('Location: renewals.php');
    exit;
}

$year = season_year();
$active = renewal_active();
$all = rows("SELECT id,name,contact_name,contact_email,status,season_confirmed,renewal_sent_at,hidden_by_renewal FROM displays WHERE status IN ('approved','hidden') ORDER BY season_confirmed=$year DESC, name");
$cnt = ['total' => count($all), 'confirmed' => 0, 'noemail' => 0, 'emailed' => 0, 'waiting' => 0, 'hiddenr' => 0];
foreach ($all as $d) {
    $c = (int)$d['season_confirmed'] === $year;
    $cnt['confirmed'] += $c ? 1 : 0;
    $cnt['noemail'] += $d['contact_email'] === '' ? 1 : 0;
    $sent = $active && $d['renewal_sent_at'] !== '' && $d['renewal_sent_at'] >= setting('season_started');
    $cnt['emailed'] += $sent ? 1 : 0;
    $cnt['waiting'] += (!$c && $d['contact_email'] !== '' && !$sent) ? 1 : 0;
    $cnt['hiddenr'] += $d['hidden_by_renewal'] ? 1 : 0;
}
admin_head('Yearly renewal', 'renewals');
?>
<h1><i class="fa-solid fa-rotate"></i> Yearly renewal</h1>
<p class="muted">Each fall, ask every owner "are you decorating again?" so the map never fills up with last year's lights. Owners confirm with one button on their private link page. You can then hide anyone who didn't answer, and they come back automatically if they confirm later.</p>

<div class="box">
  <h2>1. Start the season</h2>
  <form method="post" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="do" value="start">
    <label>Season year <input name="year" type="number" value="<?= (int)$year ?>" min="2020" max="2100" style="width:120px"></label>
    <button class="btn" type="submit"><?= $active ? 'Restart renewal' : 'Open renewal' ?></button>
    <?php if ($active): ?><span class="muted">Open since <?= e(setting('season_started')) ?> UTC. Everyone starts as "not confirmed yet" for <?= (int)$year ?>.</span><?php endif; ?>
  </form>
  <?php if ($active): ?><form method="post" style="margin-top:8px" data-confirm="Close the renewal?"><?= csrf_field() ?><input type="hidden" name="do" value="stop"><button class="btn sm ghost" type="submit">Close renewal</button></form><?php endif; ?>
</div>

<div class="stats">
  <div class="stat ok"><b><?= $cnt['confirmed'] ?></b>Confirmed for <?= (int)$year ?></div>
  <div class="stat"><b><?= $cnt['emailed'] ?></b>Emailed this season</div>
  <div class="stat pending"><b><?= $cnt['waiting'] ?></b>Not emailed yet</div>
  <div class="stat"><b><?= $cnt['noemail'] ?></b>No email on file</div>
  <div class="stat"><b><?= $cnt['hiddenr'] ?></b>Hidden by renewal</div>
</div>

<?php if ($active): ?>
<div class="box">
  <h2>2. Send the emails</h2>
  <p class="muted" style="margin-top:0">Sends <?= BATCH ?> at a time. Each email contains the owner's existing private link (nothing is reset).</p>
  <div style="display:flex;gap:10px;flex-wrap:wrap">
    <form method="post" data-confirm="Email up to <?= BATCH ?> owners who have not been asked yet?"><?= csrf_field() ?><input type="hidden" name="do" value="send_first"><button class="btn" type="submit"><i class="fa-regular fa-paper-plane"></i> Email owners not asked yet (<?= $cnt['waiting'] ?>)</button></form>
    <form method="post" data-confirm="Email a reminder to up to <?= BATCH ?> owners who were asked more than 5 days ago and haven't confirmed?"><?= csrf_field() ?><input type="hidden" name="do" value="send_remind"><button class="btn ghost" type="submit"><i class="fa-regular fa-bell"></i> Remind those who haven't answered</button></form>
  </div>
</div>

<div class="box">
  <h2>3. Tidy the map</h2>
  <p class="muted" style="margin-top:0">After a few weeks, hide the displays that never confirmed. This only hides them; nothing is deleted.</p>
  <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center"><?= csrf_field() ?><input type="hidden" name="do" value="hide_unconfirmed">
    <input name="confirm" placeholder="Type HIDE" style="max-width:140px"><button class="btn danger" type="submit">Hide unconfirmed displays</button></form>
  <?php if ($cnt['hiddenr']): ?><form method="post" style="margin-top:8px" data-confirm="Show all of them again?"><?= csrf_field() ?><input type="hidden" name="do" value="unhide_all"><button class="btn sm ghost" type="submit">Bring all <?= $cnt['hiddenr'] ?> back onto the map</button></form><?php endif; ?>
</div>
<?php endif; ?>

<div class="box">
  <h2>Everyone</h2>
  <div class="table-wrap"><table class="tbl"><tr><th>Display</th><th>Email</th><th>Status</th><th></th></tr>
  <?php foreach ($all as $d): $c = (int)$d['season_confirmed'] === $year; ?>
    <tr><td><a href="edit.php?id=<?= (int)$d['id'] ?>"><?= e($d['name']) ?></a></td>
    <td><?= $d['contact_email'] !== '' ? e($d['contact_email']) : '<span class="muted">none</span>' ?></td>
    <td><?= $c ? '✅ confirmed' : ($d['renewal_sent_at'] !== '' && $active && $d['renewal_sent_at'] >= setting('season_started') ? '✉️ asked ' . e(substr($d['renewal_sent_at'], 0, 10)) : '⏳ not asked yet') ?><?= $d['hidden_by_renewal'] ? ' · hidden' : '' ?></td>
    <td><?php if (!$c): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="mark"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><button class="btn sm ghost" type="submit" title="They told you in person or by phone">Mark confirmed</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?></table></div>
</div>
<?php admin_foot(); ?>
