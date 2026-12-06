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
  <h2>How to connect your Page (one time, about 15 minutes)</h2>
  <p class="muted" style="margin-top:0">You do <b>not</b> need a verified business. An app that only posts to a Page you manage works on Meta's free "Standard access". Meta's screens change now and then, so a button may be named a little differently.</p>

  <h3>Part 1. Create the app</h3>
  <ol style="line-height:1.6">
    <li>Go to <a href="https://developers.facebook.com/apps/creation/" target="_blank" rel="noopener">developers.facebook.com/apps/creation</a> and log in with the Facebook account that manages your Page.</li>
    <li>Enter an app name (anything, e.g. your site name) and a contact email, then Next.</li>
    <li>Use case: choose <b>Manage everything on your Page</b>, then Next. (If it is not offered, choose <b>Other</b> and then the <b>Business</b> app type.)</li>
    <li>Business: choose <b>I don't want to connect a business portfolio yet</b>. (If Meta insists, a free unverified portfolio is fine. That is not business verification.)</li>
    <li>Skip App Review. Click through to the dashboard.</li>
    <li>In the app, open <b>Use cases</b> in the left menu, press <b>Customize</b> on "Manage everything on your Page", and add the permissions <code>pages_manage_posts</code>, <code>pages_read_engagement</code> and <code>pages_show_list</code> (press Add on each). <b>This step matters:</b> without it Facebook refuses the login with "Invalid Scopes".</li>
  </ol>

  <h3>Part 2. Get your Page's ID and token</h3>
  <ol style="line-height:1.6" start="7">
    <li>Open the <a href="https://developers.facebook.com/tools/explorer/" target="_blank" rel="noopener">Graph API Explorer</a>. Under <b>Meta App</b> pick your app.</li>
    <li>Under <b>Permissions</b> add <code>pages_manage_posts</code>, <code>pages_read_engagement</code> and <code>pages_show_list</code>, then press <b>Generate Access Token</b>. In Facebook's pop-up continue as yourself and <b>select your Page</b> when it asks which Pages to allow.</li>
    <li>Clear the box at the top completely (Ctrl+A, Delete) and type <code>me/accounts</code>, then press <b>Submit</b>. Your Page appears with its <code>id</code> (the Page ID) and a long <code>access_token</code>.</li>
    <li>Make the token last. Open the <a href="https://developers.facebook.com/tools/debug/accesstoken/" target="_blank" rel="noopener">Access Token Debugger</a>, paste your <i>user</i> token (the one in the Explorer's Access Token box), and press <b>Extend Access Token</b>. Put that new user token back in the Explorer (or generate again), run <code>me/accounts</code> once more, and use <i>that</i> Page token. Paste it into the debugger to confirm it says <b>Expires: Never</b>.</li>
    <li>Copy the Page <code>id</code> and <code>access_token</code> into the boxes above. Press <b>Save and check connection</b>, then <b>Save and send a test post</b>. Look at your Page, then press <b>Delete test post</b> in the log below.</li>
  </ol>

  <details>
    <summary style="cursor:pointer"><b>Something went wrong? Common problems</b></summary>
    <ul style="line-height:1.6">
      <li><b>"Invalid Scopes: pages_read_engagement" (or another permission) when generating the token.</b> The app has not been given that permission yet. Do step 6 (Use cases, Customize, add the permissions). Facebook adds <code>pages_read_engagement</code> automatically when you ask for <code>pages_manage_posts</code>, so it must be enabled on the app.</li>
      <li><b>The permission is missing from the Explorer's dropdown.</b> Same cause. Add it in the app's Use cases first, then reload the Explorer.</li>
      <li><b><code>me/accounts</code> returns an empty list.</b> The app was not given access to your Page. Generate the token again and tick your Page in the pop-up, or on facebook.com open Settings, then Business integrations, then your app, then Edit and tick the Page. If your Page is managed through a business portfolio, ask for the Page directly instead: type <code>YOUR_PAGE_ID?fields=name,access_token</code> in the box (your Page ID is on the Page's About section or in Meta Business Suite settings).</li>
      <li><b>"Invalid 'fields' param" in the Explorer.</b> Old text is still in the box. Select everything in the box, delete it, and type the request fresh.</li>
      <li><b>"Error validating access token: session has expired" (code 190).</b> The token expired or was revoked. Repeat Part 2, and do step 10 so the new one does not expire.</li>
      <li><b>"Check connection" fails but you think the token is right.</b> The check reads your Page's name, which can need an extra permission. Try <b>Save and send a test post</b>; if that works, posting is fine.</li>
      <li><b>Meta asks for Live mode, app review or business verification.</b> That is only needed if people other than you use the app. For your own Page, stay in the free Standard access and ignore review prompts. If a permission error persists, copy the exact message into a search or send it to whoever supports your site.</li>
    </ul>
  </details>

  <h3>Keep it safe</h3>
  <ul style="line-height:1.6">
    <li>The Page token lets anyone post as your Page. Never paste it, or a screenshot showing it, into emails, chats or support tickets.</li>
    <li>If a token gets exposed, remove the app on facebook.com under Settings, then Business integrations. That cancels its tokens. Then repeat Part 2 for a fresh one.</li>
    <li>The token is stored in your site's database and is never shown again after saving. To disconnect, tick "Remove the saved token" above.</li>
  </ul>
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
