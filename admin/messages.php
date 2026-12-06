<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'read' && $id) {
        q('UPDATE messages SET is_read=1 WHERE id=?', [$id]);
    } elseif ($do === 'unread' && $id) {
        q('UPDATE messages SET is_read=0 WHERE id=?', [$id]);
    } elseif ($do === 'delete' && $id) {
        q('DELETE FROM messages WHERE id=?', [$id]);
        flash('Message deleted.');
    } elseif ($do === 'readall') {
        q('UPDATE messages SET is_read=1');
        flash('All messages marked as read.');
    }
    header('Location: messages.php');
    exit;
}
$list = rows('SELECT * FROM messages ORDER BY is_read ASC, id DESC LIMIT 200');
admin_head('Messages', 'messages');
?>
<h1><i class="fa-solid fa-envelope"></i> Messages</h1>
<p class="muted">Messages sent through the public Contact form. Visitors never see your email address. Click "Reply" to answer from your own email program.</p>
<?php if (setting('notify_email') === ''): ?><p class="form-error">No notification email is set, so these are only stored here. Add one under Settings to get each message by email too.</p><?php endif; ?>
<?php if ($list): ?><form method="post" style="margin:10px 0"><?= csrf_field() ?><input type="hidden" name="do" value="readall"><button class="btn sm ghost" type="submit">Mark all as read</button></form><?php endif; ?>
<?php if (!$list): ?><p class="muted">No messages yet.</p><?php endif; ?>
<?php foreach ($list as $m): ?>
  <div class="panel-box" style="<?= $m['is_read'] ? 'opacity:.75' : 'border-left:4px solid var(--gold)' ?>;margin:12px 0;padding:14px">
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap">
      <div><b><?= e($m['name']) ?></b> &lt;<?= e($m['email']) ?>&gt;<?= $m['is_read'] ? '' : ' <span class="badge-n">new</span>' ?><br>
      <small class="muted"><?= e($m['topic']) ?> · <?= e($m['created_at']) ?> UTC<?= $m['emailed'] ? '' : ' · ⚠️ email notice not sent' ?></small></div>
      <div style="display:flex;gap:6px;align-items:flex-start">
        <a class="btn sm" href="mailto:<?= e($m['email']) ?>?subject=<?= rawurlencode('Re: ' . $m['topic']) ?>"><i class="fa-solid fa-reply"></i> Reply</a>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><input type="hidden" name="do" value="<?= $m['is_read'] ? 'unread' : 'read' ?>"><button class="btn sm ghost" type="submit"><?= $m['is_read'] ? 'Mark unread' : 'Mark read' ?></button></form>
        <form method="post" data-confirm="Delete this message?"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><input type="hidden" name="do" value="delete"><button class="btn sm danger" type="submit" title="Delete"><i class="fa-solid fa-trash"></i></button></form>
      </div>
    </div>
    <p style="white-space:pre-wrap;margin:10px 0 0"><?= e($m['body']) ?></p>
  </div>
<?php endforeach; ?>
<?php admin_foot(); ?>
