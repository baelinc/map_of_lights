<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'toggle') {
        set_setting('voting_on', !empty($_POST['voting_on']) ? '1' : '0');
        flash(!empty($_POST['voting_on']) ? 'Voting is open.' : 'Voting is closed. Visitors no longer see the Vote button.');
    } elseif ($do === 'reset' && ($_POST['confirm'] ?? '') === 'RESET') {
        $n = q('DELETE FROM votes WHERE season=?', [season_year()])->rowCount();
        flash("Deleted $n vote(s) for " . season_year() . '.');
    } elseif ($do === 'reset') {
        flash('Type RESET in the box to confirm.', 'err');
    } elseif ($do === 'remove' && ($id = (int)($_POST['id'] ?? 0))) {
        $n = q('DELETE FROM votes WHERE season=? AND display_id=?', [season_year(), $id])->rowCount();
        flash("Removed $n vote(s) from that display (use this if you suspect stuffing).");
    }
    header('Location: voting.php');
    exit;
}
$y = season_year();
$top = rows('SELECT d.id, d.name, d.city, COUNT(v.id) n FROM votes v JOIN displays d ON d.id=v.display_id WHERE v.season=? GROUP BY d.id ORDER BY n DESC, d.name LIMIT 50', [$y]);
$total = (int)val('SELECT COUNT(*) FROM votes WHERE season=?', [$y]);
$voters = (int)val('SELECT COUNT(DISTINCT voter) FROM votes WHERE season=?', [$y]);
$max = max(1, (int)($top[0]['n'] ?? 1));
admin_head("People's Choice", 'voting');
?>
<h1><i class="fa-solid fa-trophy"></i> People's Choice voting</h1>
<p class="muted">Visitors can vote for their favorite displays from the display's page, and the list can be sorted by "Most loved". Each visitor connection gets one vote per display per season (<?= (int)$y ?>) and up to 15 displays a day. Families sharing one internet connection count as one voter, which keeps it fair but means a large group on the same wi-fi can't all vote. Votes are anonymous.</p>
<form method="post" style="display:flex;gap:12px;align-items:center;margin:10px 0"><?= csrf_field() ?><input type="hidden" name="do" value="toggle">
  <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="voting_on" value="1" <?= setting('voting_on', '1') === '1' ? 'checked' : '' ?> style="width:auto"> Voting is open</label>
  <button class="btn sm" type="submit">Save</button></form>
<div class="stats"><div class="stat"><b><?= $total ?></b>Votes in <?= (int)$y ?></div><div class="stat"><b><?= $voters ?></b>Different voters</div></div>
<div class="box"><h2>Leaderboard</h2>
<?php if (!$top): ?><p class="muted">No votes yet.</p><?php endif; ?>
<?php foreach ($top as $i => $t): ?>
  <div style="margin:10px 0"><div style="display:flex;justify-content:space-between;gap:10px;align-items:center">
    <span><b><?= $i === 0 ? '🏆' : ($i + 1) . '.' ?></b> <a href="edit.php?id=<?= (int)$t['id'] ?>"><?= e($t['name']) ?></a> <small class="muted"><?= e($t['city']) ?></small></span>
    <span style="display:flex;gap:8px;align-items:center"><b><?= (int)$t['n'] ?></b>
      <form method="post" data-confirm="Remove all <?= (int)$t['n'] ?> votes from this display?"><?= csrf_field() ?><input type="hidden" name="do" value="remove"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn sm ghost" type="submit" title="Remove votes (suspected stuffing)"><i class="fa-solid fa-eraser"></i></button></form></span></div>
  <svg width="100%" height="8"><rect width="100%" height="8" rx="4" fill="#232d57"/><rect width="<?= round($t['n'] / $max * 100) ?>%" height="8" rx="4" fill="#ffd166"/></svg></div>
<?php endforeach; ?></div>
<div class="box"><h2>Start over</h2>
  <p class="muted" style="margin-top:0">Deletes this season's votes (for example after you announce the winner). Next year's season starts at zero automatically when you change the season year under Yearly renewal.</p>
  <form method="post" data-confirm="Delete ALL <?= (int)$y ?> votes? This cannot be undone."><?= csrf_field() ?><input type="hidden" name="do" value="reset"><input name="confirm" placeholder="Type RESET" style="max-width:150px"> <button class="btn danger" type="submit">Delete votes</button></form></div>
<?php admin_foot(); ?>
