<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'hidden' => 0];
foreach (rows('SELECT status, COUNT(*) c FROM displays GROUP BY status') as $r) {
    $counts[$r['status']] = (int)$r['c'];
}
$total = array_sum($counts);
$editsWaiting = (int)val('SELECT COUNT(*) FROM display_edits WHERE status="pending"');

$status = (string)($_GET['status'] ?? ($counts['pending'] ? 'pending' : 'all'));
if (!in_array($status, ['pending', 'approved', 'rejected', 'hidden', 'all'], true)) {
    $status = 'all';
}
$search = clean_text($_GET['q'] ?? '', 60);
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 20;

$where = [];
$args = [];
if ($status !== 'all') {
    $where[] = 'status=?';
    $args[] = $status;
}
if ($search !== '') {
    $where[] = '(name LIKE ? OR address LIKE ? OR city LIKE ? OR contact_email LIKE ?)';
    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
    array_push($args, $like, $like, $like, $like);
}
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$matched = (int)val("SELECT COUNT(*) FROM displays $w", $args);
$list = rows("SELECT * FROM displays $w ORDER BY (status='pending') DESC, created_at DESC LIMIT $per OFFSET " . (($page - 1) * $per), $args);
$pages = max(1, (int)ceil($matched / $per));
$fbCan = is_full_admin() && fb_ready();
$fbState = []; // display id => 'ok' (posted) or 'fail' (only failed attempts so far)
if ($fbCan) {
    foreach (rows('SELECT display_id, MAX(ok=1) AS good FROM fb_posts WHERE display_id>0 AND ok IN (0,1) GROUP BY display_id') as $r) {
        $fbState[(int)$r['display_id']] = $r['good'] ? 'ok' : 'fail';
    }
}
$catMap = [];
foreach (rows('SELECT dc.display_id, c.emoji FROM display_categories dc JOIN categories c ON c.id=dc.category_id ORDER BY c.sort') as $r) {
    $catMap[$r['display_id']][] = $r['emoji'];
}
$back = 'index.php?' . http_build_query(['status' => $status, 'q' => $search, 'p' => $page]);

admin_head('Dashboard', 'dash');
?>
<h1>Dashboard</h1>
<p class="muted">Review new submissions and keep the map fresh.</p>

<div class="stats">
  <a class="stat pending" href="?status=pending"><b><?= $counts['pending'] ?></b>Waiting for approval</a>
  <a class="stat ok" href="?status=approved"><b><?= $counts['approved'] ?></b>Live on the map</a>
  <a class="stat" href="?status=rejected"><b><?= $counts['rejected'] ?></b>Rejected</a>
  <a class="stat" href="?status=hidden"><b><?= $counts['hidden'] ?></b>Hidden</a>
  <a class="stat" href="?status=all"><b><?= $total ?></b>Total entries</a>
  <?php if ($editsWaiting): ?><a class="stat pending" href="edits.php"><b><?= $editsWaiting ?></b>Change requests waiting</a><?php endif; ?>
</div>

<div class="toolbar">
  <span class="tabs">
    <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'hidden' => 'Hidden', 'all' => 'All'] as $k => $l): ?>
      <a class="<?= $status === $k ? 'on' : '' ?>" href="?status=<?= $k ?>"><?= $l ?></a>
    <?php endforeach; ?>
  </span>
  <form method="get" style="margin-left:auto;display:flex;gap:8px">
    <input type="hidden" name="status" value="<?= e($status) ?>">
    <input name="q" value="<?= e($search) ?>" placeholder="Search name, street, email…">
    <button class="btn" type="submit"><i class="fa-solid fa-magnifying-glass"></i></button>
  </form>
  <a class="btn ghost" href="export.php"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
</div>

<div class="box">
<?php if (!$list): ?>
  <p class="muted">Nothing here yet. <?= $status === 'pending' ? 'You are all caught up! 🎉' : '' ?> <a href="edit.php">Add a display</a>.</p>
<?php else: ?>
<table>
  <thead><tr><th></th><th>Display</th><th>Types</th><th>Submitted</th><th>Status</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach ($list as $d): ?>
    <tr>
      <td class="thumb"><?php if ($d['logo']): ?><img src="<?= e(upload_url($d['logo'], '../')) ?>" alt=""><?php else: ?>🎄<?php endif; ?></td>
      <td>
        <strong><?= e($d['name']) ?></strong><?= $d['featured'] ? ' ⭐' : '' ?><?= !empty($d['trusted']) ? ' <span title="Trusted owner: edits go live without approval">✅</span>' : '' ?><?= $d['halloween'] ? ' 🎃' : '' ?><br>
        <small><?= e($d['address']) ?>, <?= e($d['city']) ?></small>
        <?php if ($d['lat'] === null): ?><br><small style="color:#ff8b94">⚠ no map location yet</small><?php endif; ?>
      </td>
      <td><?= e(implode(' ', $catMap[$d['id']] ?? [])) ?></td>
      <td><small><?= e(date('M j, g:ia', strtotime($d['created_at']))) ?><br><?= $d['source'] === 'admin' ? 'by admin' : 'public form' ?></small></td>
      <td><?= status_badge($d['status']) ?></td>
      <td>
        <div class="row-actions">
          <a class="btn sm" href="edit.php?id=<?= (int)$d['id'] ?>"><i class="fa-solid fa-pen"></i> <?= $d['status'] === 'pending' ? 'Review' : 'Edit' ?></a>
          <?php if ($d['contact_email'] !== ''): ?><a class="btn sm ghost" href="message.php?id=<?= (int)$d['id'] ?>" title="Write a message to the owner"><i class="fa-regular fa-comment-dots"></i></a><?php endif; ?>
          <?php foreach ([
              ['approve', 'Approve', 'ok', $d['status'] === 'pending' || $d['status'] === 'rejected'],
              ['reject', 'Reject', 'danger', $d['status'] === 'pending'],
              ['hide', 'Hide', 'ghost', $d['status'] === 'approved'],
              ['unhide', 'Show', 'ok', $d['status'] === 'hidden'],
          ] as [$do, $label, $cls, $show]): if (!$show) continue; ?>
            <form method="post" action="action.php"><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="do" value="<?= $do ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
              <button class="btn sm <?= $cls ?>" type="submit"><?= $label ?></button>
            </form>
          <?php endforeach; ?>
          <?php if ($d['status'] === 'approved' && $fbCan): $st = $fbState[(int)$d['id']] ?? 'none';
              $fbCol = ['ok' => '#4be08a', 'fail' => '#ff6b6b', 'none' => '#9aa3c7'][$st];
              $fbTip = ['ok' => 'Already posted to Facebook (click to post again)', 'fail' => 'The last Facebook post failed (click to retry)', 'none' => 'Not posted to Facebook yet (click to post)'][$st]; ?>
            <form method="post" action="action.php"><?= csrf_field() ?>
              <input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="do" value="fb_post"><input type="hidden" name="back" value="<?= e($back) ?>">
              <button class="btn sm ghost fb-btn fb-<?= $st ?>" type="submit" data-confirm="<?= $st === 'ok' ? 'This display was already posted to your Facebook Page. Post it again?' : 'Post this display to your Facebook Page now?' ?>" title="<?= e($fbTip) ?>" aria-label="<?= e($fbTip) ?>"><i class="fa-brands fa-facebook" style="color:<?= $fbCol ?>"></i><?= $st === 'ok' ? ' ✓' : ($st === 'fail' ? ' !' : '') ?></button>
            </form>
          <?php endif; ?>
          <?php if ($d['contact_email'] !== '' && in_array($d['status'], ['approved', 'hidden'], true)): ?>
          <details class="menu">
            <summary class="btn sm ghost" title="Email edit link to <?= e($d['contact_name']) ?> &lt;<?= e($d['contact_email']) ?>&gt;"><i class="fa-regular fa-envelope"></i></summary>
            <div class="menu-pop">
              <small class="muted">To <?= e($d['contact_name'] ?: 'owner') ?> (<?= e($d['contact_email']) ?>)</small>
              <form method="post" action="action.php">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="do" value="send_link"><input type="hidden" name="back" value="<?= e($back) ?>"><input type="hidden" name="mode" value="same">
                <button class="btn sm" type="submit"><i class="fa-regular fa-paper-plane"></i> Send same link</button>
              </form>
              <form method="post" action="action.php" data-confirm="Send a NEW link? The owner's current link will stop working.">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="do" value="send_link"><input type="hidden" name="back" value="<?= e($back) ?>"><input type="hidden" name="mode" value="new">
                <button class="btn sm ghost" type="submit"><i class="fa-solid fa-rotate"></i> Send NEW link</button>
              </form>
            </div>
          </details>
          <?php endif; ?>
          <form method="post" action="action.php" data-confirm="Permanently delete &quot;<?= e($d['name']) ?>&quot;? This cannot be undone."><?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="do" value="delete"><input type="hidden" name="back" value="<?= e($back) ?>">
            <button class="btn sm ghost" type="submit" title="Delete"><i class="fa-regular fa-trash-can"></i></button>
          </form>
        </div>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php if ($pages > 1): ?>
<div class="pager">
  <?php if ($page > 1): ?><a class="btn sm" href="?status=<?= e($status) ?>&q=<?= urlencode($search) ?>&p=<?= $page - 1 ?>">← Prev</a><?php endif; ?>
  <span class="muted">Page <?= $page ?> of <?= $pages ?></span>
  <?php if ($page < $pages): ?><a class="btn sm" href="?status=<?= e($status) ?>&q=<?= urlencode($search) ?>&p=<?= $page + 1 ?>">Next →</a><?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
</div>
<?php admin_foot(); ?>
