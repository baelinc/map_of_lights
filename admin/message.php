<?php
/** Send an email to a display's owner. It goes out from the site's normal sending address; replies come back to the reply-to address. */
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$d = $id ? row('SELECT id,name,contact_name,contact_email,status FROM displays WHERE id=?', [$id]) : null;
if (!$d) {
    flash('That display was not found.', 'err');
    header('Location: index.php');
    exit;
}
$title = setting('site_title');
$replyTo = reply_to_address();
$me = row('SELECT username FROM admins WHERE id=?', [(int)$_SESSION['admin_id']]);
$meName = $me ? (string)$me['username'] : 'The team';
$v = ['subject' => 'About your light display: ' . $d['name'], 'body' => '', 'copy' => 1];
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $v['subject'] = clean_text($_POST['subject'] ?? '', 150);
    $v['body'] = clean_text($_POST['body'] ?? '', 5000, true);
    $v['copy'] = !empty($_POST['copy']) ? 1 : 0;
    if (!filter_var($d['contact_email'], FILTER_VALIDATE_EMAIL)) {
        $err = 'This display has no valid contact email. Add one on the display\'s edit page first.';
    } elseif ($replyTo === '') {
        $err = 'Set a notification or reply-to email under Settings first, so the owner has somewhere to reply.';
    } elseif ($v['subject'] === '' || mb_strlen($v['body']) < 3) {
        $err = 'Please write a subject and a message.';
    } elseif (!rate_limit('ownermsg:' . (int)$_SESSION['admin_id'], 30, 3600)) {
        $err = 'That is a lot of messages in an hour. Please wait a little.';
    } else {
        $hi = 'Hi' . ($d['contact_name'] !== '' ? ' ' . $d['contact_name'] : '') . ",\n\n";
        $full = $hi . $v['body'] . "\n\n" . 'Thank you,' . "\n" . $title . "\n\n"
            . '(Your display: ' . $d['name'] . '. You can simply reply to this email and it will reach us.)';
        $ok = send_mail($d['contact_email'], $v['subject'], $full, $replyTo);
        if ($ok && $v['copy']) {
            send_mail($replyTo, '[Copy] ' . $v['subject'], 'You sent this to ' . $d['contact_email'] . ":\n\n" . $full, $d['contact_email']);
        }
        q('INSERT INTO sent_messages (display_id,to_email,subject,body,sent_by,reply_to,mailed,created_at) VALUES (?,?,?,?,?,?,?,?)',
            [$id, $d['contact_email'], $v['subject'], $v['body'], $meName, $replyTo, $ok ? 1 : 0, gmdate('Y-m-d H:i:s')]);
        flash($ok ? 'Message sent to ' . $d['contact_email'] . '.' : 'The server could not send that email. It is saved below; you can try again or write to them yourself.', $ok ? 'ok' : 'err');
        header('Location: message.php?id=' . $id);
        exit;
    }
}
$history = rows('SELECT * FROM sent_messages WHERE display_id=? ORDER BY id DESC LIMIT 20', [$id]);
admin_head('Message owner', 'dash');
?>
<h1><i class="fa-regular fa-envelope"></i> Message the owner of "<?= e($d['name']) ?>"</h1>
<?php if ($err): ?><p class="form-error"><?= e($err) ?></p><?php endif; ?>
<div class="box">
  <p class="muted" style="margin-top:0">To: <b><?= e($d['contact_name'] !== '' ? $d['contact_name'] . ' ' : '') ?>&lt;<?= e($d['contact_email'] ?: 'no email on file') ?>&gt;</b><br>
    Sent from your site's normal address; their reply goes to <b><?= e($replyTo ?: 'nowhere yet (set one under Settings)') ?></b>.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
    <label>Subject <input name="subject" maxlength="150" required value="<?= e($v['subject']) ?>"></label>
    <label>Message <small>(a greeting and sign-off are added for you)</small>
      <textarea name="body" rows="9" maxlength="5000" required><?= e($v['body']) ?></textarea></label>
    <label class="check"><input type="checkbox" name="copy" value="1" <?= $v['copy'] ? 'checked' : '' ?>> Email me a copy</label>
    <button class="btn primary" type="submit" <?= $d['contact_email'] === '' ? 'disabled' : '' ?>><i class="fa-regular fa-paper-plane"></i> Send message</button>
    <a class="btn ghost" href="edit.php?id=<?= (int)$id ?>">Back to display</a>
  </form>
</div>
<?php if ($history): ?>
<h2>Sent so far</h2>
<?php foreach ($history as $h): ?>
  <div class="panel-box" style="margin:10px 0;padding:12px">
    <b><?= e($h['subject']) ?></b><br>
    <small class="muted"><?= e($h['created_at']) ?> UTC · by <?= e($h['sent_by']) ?> · to <?= e($h['to_email']) ?><?= $h['mailed'] ? '' : ' · ⚠️ not sent' ?></small>
    <p style="white-space:pre-wrap;margin:8px 0 0"><?= e($h['body']) ?></p>
  </div>
<?php endforeach; endif; ?>
<?php admin_foot(); ?>
