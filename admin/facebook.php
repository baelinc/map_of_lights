<?php
/** Post to the site's Facebook Page when a display is approved (Graph API: POST /{page-id}/feed). Full admins only. */
declare(strict_types=1);
require __DIR__ . '/_layout.php';

if (!is_full_admin()) {
    header('Location: index.php');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? 'save');
    if ($do === 'save' || $do === 'check' || $do === 'test') {
        $pageId = preg_replace('/\D/', '', (string)($_POST['fb_page_id'] ?? '')) ?? '';
        $token = trim((string)($_POST['fb_token'] ?? ''));
        $tpl = clean_text($_POST['fb_template'] ?? '', 900, true);
        set_setting('fb_page_id', substr($pageId, 0, 25));
        if ($token !== '') {
            set_setting('fb_token', preg_replace('/[^A-Za-z0-9_\-|.]/', '', $token) ?? '');
        }
        if (!empty($_POST['fb_token_clear'])) {
            set_setting('fb_token', '');
            set_setting('fb_on', '0');
        }
        set_setting('fb_template', $tpl !== '' ? $tpl : "New on the {site}: {name} in {city}!");
        set_setting('fb_on', !empty($_POST['fb_on']) && fb_ready() ? '1' : '0');
        if ($do === 'check') {
            [$ok, $msg] = fb_check();
            flash($msg, $ok ? 'ok' : 'err');
        } elseif ($do === 'test') {
            [$ok, $msg] = fb_test_post();
            flash($msg, $ok ? 'ok' : 'err');
        } else {
            flash(!empty($_POST['fb_on']) && !fb_ready() ? 'Saved, but automatic posting stays off until a Page ID and token are entered.' : 'Facebook settings saved.');
        }
    } elseif ($do === 'delete') {
        [$ok, $msg] = fb_delete_post((int)($_POST['log_id'] ?? 0));
        flash($msg, $ok ? 'ok' : 'err');
    } elseif ($do === 'retry') {
        $id = (int)($_POST['id'] ?? 0);
        [$ok, $msg] = fb_post_display($id, true);
        flash($msg, $ok ? 'ok' : 'err');
    }
    header('Location: facebook.php');
    exit;
}
$S = [];
foreach (['fb_on', 'fb_page_id', 'fb_template'] as $k) {
    $S[$k] = setting($k);
}
$hasToken = setting('fb_token') !== '';
$log = rows('SELECT f.*, d.name FROM fb_posts f LEFT JOIN displays d ON d.id=f.display_id ORDER BY f.id DESC LIMIT 25');
admin_head('Facebook', 'facebook');
?>
<h1><i class="fa-brands fa-facebook"></i> Facebook</h1>
<p class="muted">Posts to your Facebook Page when you approve a new display. The post has your text plus a link to the display, which Facebook turns into a card with its photo and name.
  A Facebook problem never stops a display from being approved; you can retry from the display's edit page.</p>

<div class="box">
  <form method="post">
    <?= csrf_field() ?>
    <label class="check"><input type="checkbox" name="fb_on" value="1" <?= $S['fb_on'] === '1' ? 'checked' : '' ?>> Post to my Facebook Page automatically when a display is approved</label>
    <label>Facebook Page ID <small>(numbers only)</small> <input name="fb_page_id" inputmode="numeric" maxlength="25" value="<?= e($S['fb_page_id']) ?>" placeholder="123456789012345"></label>
    <label>Page access token <small><?= $hasToken ? '(saved. Leave empty to keep it, or paste a new one to replace it)' : '(paste it here)' ?></small>
      <input name="fb_token" type="password" autocomplete="off" maxlength="600" placeholder="<?= $hasToken ? '••••••••••••••••' : 'EAAB…' ?>"></label>
    <?php if ($hasToken): ?><label class="check"><input type="checkbox" name="fb_token_clear" value="1"> Remove the saved token and turn Facebook posting off</label><?php endif; ?>
    <label>Post text <small>You can use {name}, {city}, {description}, {categories}, {site} and {url}</small>
      <textarea name="fb_template" rows="5" maxlength="900"><?= e($S['fb_template']) ?></textarea></label>
    <button class="btn primary" type="submit" name="do" value="save"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    <button class="btn ghost" type="submit" name="do" value="check"><i class="fa-solid fa-plug"></i> Save and check connection</button>
    <button class="btn ghost" type="submit" name="do" value="test" data-confirm="This publishes a real post on your Facebook Page, marked as a test, using your most recent approved display as the example. You can delete it from here afterwards. Continue?"><i class="fa-regular fa-paper-plane"></i> Save and send a test post</button>
  </form>
  <?php $sample = fb_sample_display(); if ($sample): ?>
  <h3 style="margin-bottom:6px">Preview of a post (using "<?= e($sample['name']) ?>")</h3>
  <div class="panel-box" style="white-space:pre-wrap;padding:12px"><?= e(fb_message($sample)) ?></div>
  <p class="muted" style="margin:6px 0 0">Facebook also adds a link card with the display's photo and name under this text. Shows your saved text; press Save to update it.</p>
  <?php endif; ?>
</div>

<div class="box">
  <h2>How to connect your Page (one time)</h2>
  <ol style="line-height:1.6">
    <li>Go to <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener">developers.facebook.com/apps</a> and create an app (use a business or "other" type). You must be an admin of your Facebook Page.</li>
    <li>Open the <a href="https://developers.facebook.com/tools/explorer/" target="_blank" rel="noopener">Graph API Explorer</a>, pick your app, and choose <b>Get User Access Token</b> with the permissions <code>pages_show_list</code>, <code>pages_manage_posts</code> and <code>pages_read_engagement</code>. Approve it for your Page.</li>
    <li>In the Explorer run <code>GET /me/accounts</code>. Find your Page in the list: copy its <code>id</code> (the Page ID) and its <code>access_token</code> (the Page access token) into the boxes above.</li>
    <li>Optional but recommended: a Page token made from a long-lived user token does not expire. In the <a href="https://developers.facebook.com/tools/debug/accesstoken/" target="_blank" rel="noopener">Access Token Debugger</a> use <b>Extend Access Token</b> on your user token first, then run <code>/me/accounts</code> again.</li>
    <li>Press <b>Save and check connection</b>. It should say it is connected to your Page.</li>
  </ol>
  <p class="muted">Keep the token private. Anyone with it can post as your Page; it is stored on your server and is never shown again after saving. If Facebook ever says the token expired or was revoked, repeat steps 2 and 3. Depending on how Meta has configured your app, they may ask you to switch it to Live mode or go through app review; an app only used by the Page's own admins normally does not need public approval.</p>
</div>

<?php if ($log): ?>
<h2>Recent posts</h2>
<div class="box">
  <table>
    <tr><th>When (UTC)</th><th>Display</th><th>Result</th><th></th></tr>
    <?php foreach ($log as $r): ?>
    <tr>
      <td><?= e($r['created_at']) ?></td>
      <td><?= (int)$r['display_id'] === 0 ? 'Test' : e($r['name'] ?? ('#' . $r['display_id'])) ?></td>
      <td><?php if ((int)$r['ok'] === 2): ?>🗑 Deleted from your Page<?php elseif ($r['ok']): ?>✅ <?= (int)$r['display_id'] === 0 ? 'Test post' : 'Posted' ?><?= $r['fb_post_id'] !== '' ? ' · <a href="https://www.facebook.com/' . e($r['fb_post_id']) . '" target="_blank" rel="noopener">view</a>' : '' ?><?php else: ?>⚠️ <?= e($r['error']) ?><?php endif; ?></td>
      <td><?php if ((int)$r['ok'] === 1 && (int)$r['display_id'] === 0 && $r['fb_post_id'] !== ''): ?>
        <form method="post" data-confirm="Delete this test post from your Facebook Page?"><?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="log_id" value="<?= (int)$r['id'] ?>"><button class="btn sm danger" type="submit">Delete test post</button></form>
      <?php elseif (!$r['ok'] && $r['name'] !== null): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="retry"><input type="hidden" name="id" value="<?= (int)$r['display_id'] ?>"><button class="btn sm" type="submit">Retry</button></form>
      <?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>
<?php admin_foot(); ?>
