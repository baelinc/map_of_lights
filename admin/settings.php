<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$me = (int)$_SESSION['admin_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');

    if ($do === 'backup') {
        $file = DATA_DIR . '/' . config()['db'];
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="mapoflights-backup-' . date('Y-m-d') . '.sqlite"');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }

    if ($do === 'branding') {
        $err = '';
        if (!empty($_POST['remove_logo']) && setting('site_logo') !== '') {
            delete_upload(setting('site_logo'));
            set_setting('site_logo', '');
        }
        if (!empty($_POST['remove_icon'])) {
            delete_site_icon();
        }
        set_setting('site_logo_only', !empty($_POST['site_logo_only']) ? '1' : '0');
        set_setting('install_fab', !empty($_POST['install_fab']) ? '1' : '0');
        [$newLogo, $e1] = save_image($_FILES['site_logo'] ?? null, 'sitelogo', 700, true);
        [$newIcon, $e2] = save_image($_FILES['site_icon'] ?? null, 'siteicon', 1024, true);
        if ($e1 || $e2) {
            delete_upload($newLogo);
            delete_upload($newIcon);
            $err = $e1 ?: $e2;
        }
        if (!$err && $newLogo) {
            delete_upload(setting('site_logo'));
            set_setting('site_logo', $newLogo);
        }
        if (!$err && $newIcon) {
            $v = make_icon_variants($newIcon);
            delete_upload($newIcon); // the temporary full-size copy
            if ($v === null) {
                $err = 'The icon could not be processed. Try a different PNG or JPG.';
            } else {
                delete_site_icon();
                set_setting('site_icon', json_encode($v));
            }
        }
        flash($err ?: 'Logo and icon saved. Phones that already installed the app keep the old icon until it is reinstalled.', $err ? 'err' : 'ok');
        header('Location: settings.php');
        exit;
    }

    if ($do === 'maintenance') {
        set_setting('maintenance_on', !empty($_POST['maintenance_on']) ? '1' : '0');
        set_setting('maintenance_msg', clean_text($_POST['maintenance_msg'] ?? '', 500, true));
        flash(!empty($_POST['maintenance_on']) ? 'Maintenance mode is ON. Visitors see the "back soon" page; you can still see the site while logged in.' : 'Maintenance mode is off. The site is live.');
        header('Location: settings.php');
        exit;
    }

    if ($do === 'site') {
        $lat = $_POST['map_lat'] ?? '';
        $lng = $_POST['map_lng'] ?? '';
        $zoom = (int)($_POST['map_zoom'] ?? 4);
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
            flash('Map center must be valid latitude/longitude numbers.', 'err');
        } else {
            set_setting('site_title', clean_text($_POST['site_title'] ?? '', 60) ?: 'Map of Lights');
            set_setting('tagline', clean_text($_POST['tagline'] ?? '', 140));
            set_setting('about_text', clean_text($_POST['about_text'] ?? '', 1200, true));
            set_setting('announcement', clean_text($_POST['announcement'] ?? '', 240));
            set_setting('footer_text', clean_text($_POST['footer_text'] ?? '', 240));
            set_setting('snow_default', !empty($_POST['snow_default']) ? '1' : '0');
            set_setting('analytics_on', !empty($_POST['analytics_on']) ? '1' : '0');
            set_setting('geo_on', !empty($_POST['geo_on']) ? '1' : '0');
            set_setting('map_lat', (string)round((float)$lat, 5));
            set_setting('map_lng', (string)round((float)$lng, 5));
            set_setting('map_zoom', (string)max(2, min(18, $zoom)));
            flash('Site settings saved.');
        }
    } elseif ($do === 'submissions') {
        $email = clean_text($_POST['notify_email'] ?? '', 120);
        $from = clean_text($_POST['mail_from'] ?? '', 120);
        $replyTo = clean_text($_POST['reply_to_email'] ?? '', 120);
        if (($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) || ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) || ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL))) {
            flash('One of the email addresses does not look right.', 'err');
        } else {
            set_setting('allow_submissions', !empty($_POST['allow_submissions']) ? '1' : '0');
            set_setting('submission_notice', clean_text($_POST['submission_notice'] ?? '', 240));
            set_setting('notify_email', $email);
            set_setting('mail_from', $from);
            set_setting('reply_to_email', $replyTo);
            set_setting('email_submitters', !empty($_POST['email_submitters']) ? '1' : '0');
            set_setting('turnstile_site', clean_text($_POST['turnstile_site'] ?? '', 80));
            $sec = clean_text($_POST['turnstile_secret'] ?? '', 120);
            if (!empty($_POST['turnstile_clear'])) {
                set_setting('turnstile_site', '');
                set_setting('turnstile_secret', '');
            } elseif ($sec !== '') {
                set_setting('turnstile_secret', $sec);
            }
            flash('Submission & anti-bot settings saved.');
        }
    } elseif ($do === 'testmail') {
        $to = setting('notify_email');
        if ($to === '') {
            flash('Save a notification email first.', 'err');
        } else {
            $ok = send_mail($to, 'Test from ' . setting('site_title'), "If you can read this, email from your Map of Lights works.\n");
            flash($ok ? "Test email sent to $to. Check your inbox (and spam)." : 'The server could not send mail. In IONOS, set "Send emails from" to a real mailbox on your domain.', $ok ? 'ok' : 'err');
        }
    } elseif ($do === 'password') {
        $a = row('SELECT * FROM admins WHERE id=?', [$me]);
        $new = (string)($_POST['new'] ?? '');
        if (!$a || !password_verify((string)($_POST['current'] ?? ''), $a['pass_hash'])) {
            flash('Your current password is incorrect.', 'err');
        } elseif (strlen($new) < 10 || $new !== (string)($_POST['confirm'] ?? '')) {
            flash('New password must be 10+ characters and match the confirmation.', 'err');
        } else {
            q('UPDATE admins SET pass_hash=? WHERE id=?', [password_hash($new, PASSWORD_DEFAULT), $me]);
            session_regenerate_id(true);
            flash('Password changed.');
        }
    } elseif ($do === 'adduser') {
        $u = clean_text($_POST['username'] ?? '', 32);
        $p = (string)($_POST['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $u) || strlen($p) < 10) {
            flash('Username: 3-32 letters/numbers. Password: 10+ characters.', 'err');
        } elseif (val('SELECT 1 FROM admins WHERE username=? COLLATE NOCASE', [$u])) {
            flash('That username is taken.', 'err');
        } else {
            q('INSERT INTO admins (username,pass_hash,created_at) VALUES (?,?,?)', [$u, password_hash($p, PASSWORD_DEFAULT), now()]);
            flash("Admin \"$u\" created.");
        }
    } elseif ($do === 'deluser') {
        $uid = (int)($_POST['id'] ?? 0);
        if ($uid === $me) {
            flash('You cannot delete your own account.', 'err');
        } else {
            q('DELETE FROM admins WHERE id=?', [$uid]);
            flash('Admin removed.');
        }
    }
    header('Location: settings.php');
    exit;
}

$S = settings_all();
$admins = rows('SELECT id,username,created_at FROM admins ORDER BY id');
admin_head('Settings', 'settings');
?>
<h1>Settings</h1>

<div class="box form">
  <h2><i class="fa-solid fa-image"></i> Logo &amp; icon</h2>
  <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="do" value="branding">
    <div class="grid2">
      <div>
        <label>Site logo <small class="muted">(shown in the top bar instead of the 🎄; PNG with a see-through background looks best)</small>
          <input type="file" name="site_logo" data-shrink data-max="700" data-png="1" accept="image/png,image/jpeg,image/gif,image/webp"></label>
        <?php if ($S['site_logo'] !== ''): ?><div style="margin:8px 0;background:#0a0f24;padding:10px;border-radius:10px;display:inline-block"><img src="../<?= e(upload_url($S['site_logo'])) ?>" alt="Current logo" style="max-height:60px;max-width:240px"></div>
          <label class="inline"><input type="checkbox" name="remove_logo" value="1"> Remove the logo (go back to 🎄)</label>
          <label class="inline"><input type="checkbox" name="site_logo_only" value="1" <?= $S['site_logo_only'] === '1' ? 'checked' : '' ?>> Show only the logo (hide the title and tagline text next to it)</label><?php endif; ?>
          <label class="inline"><input type="checkbox" name="install_fab" value="1" <?= $S['install_fab'] === '1' ? 'checked' : '' ?>> Show a floating "Install app" tab on the map page (only appears on phones and browsers that can install it)</label>
      </div>
      <div>
        <label>Icon <small class="muted">(square works best, at least 512×512. Used for the browser tab, and for the phone home screen when someone installs the app)</small>
          <input type="file" name="site_icon" data-shrink data-max="1024" data-png="1" accept="image/png,image/jpeg,image/gif,image/webp"></label>
        <?php if ($ic = site_icon()): ?><div style="margin:8px 0;display:flex;gap:10px;align-items:center"><img src="../<?= e(upload_url($ic['i192'])) ?>" alt="Current icon" width="64" height="64" style="border-radius:14px;background:#0a0f24">
          <img src="../<?= e(upload_url($ic['m512'])) ?>" alt="Phone icon preview" width="64" height="64" style="border-radius:50%" title="How a round phone icon looks"></div>
          <label class="inline"><input type="checkbox" name="remove_icon" value="1"> Remove the icon (go back to the default tree)</label><?php endif; ?>
      </div>
    </div>
    <button class="btn primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save logo &amp; icon</button>
  </form>
</div>

<div class="box form">
  <h2><i class="fa-solid fa-screwdriver-wrench"></i> Maintenance mode <?= $S['maintenance_on'] === '1' ? '<span class="st rejected">ON</span>' : '<span class="st approved">off</span>' ?></h2>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="maintenance">
    <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="maintenance_on" value="1" <?= $S['maintenance_on'] === '1' ? 'checked' : '' ?> style="width:auto"> Show visitors a "back soon" page (you stay logged in and can still see the site)</label>
    <label>Message to visitors <textarea name="maintenance_msg" rows="2" maxlength="500" placeholder="We are making some improvements and will be back shortly."><?= e($S['maintenance_msg']) ?></textarea></label>
    <button class="btn primary" type="submit">Save</button>
  </form>
</div>

<div class="box form">
  <h2>Site &amp; map</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="site">
    <div class="grid2">
      <label>Site title <input name="site_title" maxlength="60" value="<?= e($S['site_title']) ?>"></label>
      <label>Tagline <input name="tagline" maxlength="140" value="<?= e($S['tagline']) ?>"></label>
    </div>
    <label>Announcement banner <small>(shows above the map; leave empty for none)</small> <input name="announcement" maxlength="240" value="<?= e($S['announcement']) ?>" placeholder="🎄 Opening night is Dec 1st!"></label>
    <label>About text <small>(footer)</small> <textarea name="about_text" rows="4" maxlength="1200"><?= e($S['about_text']) ?></textarea></label>
    <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="analytics_on" value="1" <?= $S['analytics_on'] === '1' ? 'checked' : '' ?> style="width:auto"> Collect visitor statistics (privacy-friendly: no cookies, no IP addresses saved)</label>
    <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="geo_on" value="1" <?= $S['geo_on'] === '1' ? 'checked' : '' ?> style="width:auto"> Show approximate visitor location (city, parish/county, state, country). The visitor's IP is sent to ipwho.is once to look it up and is never saved.</label>
    <label>Extra footer line <input name="footer_text" maxlength="240" value="<?= e($S['footer_text']) ?>"></label>
    <div class="grid3" style="grid-template-columns:1fr 1fr 1fr">
      <label>Default map latitude <input name="map_lat" value="<?= e($S['map_lat']) ?>"></label>
      <label>Default map longitude <input name="map_lng" value="<?= e($S['map_lng']) ?>"></label>
      <label>Zoom (2-18) <input name="map_zoom" type="number" min="2" max="18" value="<?= e($S['map_zoom']) ?>"></label>
    </div>
    <small>The map automatically zooms to fit all displays once there are some. The default only matters for an empty map. Tip: right-click your town in Google Maps to copy its coordinates.</small>
    <label class="inline"><input type="checkbox" name="snow_default" value="1" <?= $S['snow_default'] === '1' ? 'checked' : '' ?>> ❄️ Falling snow on by default</label>
    <p><button class="btn primary" type="submit">Save site settings</button></p>
  </form>
</div>

<div class="box form">
  <h2>Submissions &amp; bot protection</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="submissions">
    <label class="inline"><input type="checkbox" name="allow_submissions" value="1" <?= $S['allow_submissions'] === '1' ? 'checked' : '' ?>> Accept new submissions from the public</label>
    <label>Message shown on the form <input name="submission_notice" maxlength="240" value="<?= e($S['submission_notice']) ?>"></label>
    <div class="grid2">
      <label>Email me when someone submits <input type="email" name="notify_email" maxlength="120" value="<?= e($S['notify_email']) ?>"></label>
      <label>"Send emails from" address <small>(a real mailbox on your domain works best)</small> <input type="email" name="mail_from" maxlength="120" value="<?= e($S['mail_from']) ?>" placeholder="lights@onthehill.us"></label>
      <label>Replies to messages you send to owners go to <small>(leave empty to use the "Email me" address above)</small> <input type="email" name="reply_to_email" maxlength="120" value="<?= e($S['reply_to_email']) ?>" placeholder="<?= e($S['notify_email']) ?>"></label>
    </div>
    <label class="inline"><input type="checkbox" name="email_submitters" value="1" <?= $S['email_submitters'] === '1' ? 'checked' : '' ?>> Email submitters when their display is approved</label>

    <h3 style="margin-top:22px">Cloudflare Turnstile <small>(free, strongly recommended)</small></h3>
    <p class="muted" style="margin-top:0">Always active: hidden honeypots, a signed form token, a minimum fill-in time, rate limits, spam filters and admin approval. Without Turnstile the form uses a built-in image captcha. For the strongest protection, create a free Turnstile widget at <b>dash.cloudflare.com → Turnstile</b> (add the domain <code>mapoflights.onthehill.us</code>) and paste the two keys here.</p>
    <div class="grid2">
      <label>Site key <input name="turnstile_site" maxlength="80" value="<?= e($S['turnstile_site']) ?>" placeholder="0x4AAAA…"></label>
      <label>Secret key <small><?= $S['turnstile_secret'] !== '' ? '(saved, leave blank to keep)' : '' ?></small> <input name="turnstile_secret" type="password" maxlength="120" autocomplete="new-password" placeholder="<?= $S['turnstile_secret'] !== '' ? '••••••••••••' : '0x4AAAA…' ?>"></label>
    </div>
    <p>Status: <b><?= turnstile_enabled() ? '✅ Turnstile is active' : '🖼️ Using built-in image captcha' ?></b>
      <?php if ($S['turnstile_site'] !== ''): ?> <label class="inline" style="margin:0 0 0 14px"><input type="checkbox" name="turnstile_clear" value="1"> Remove Turnstile keys</label><?php endif; ?></p>
    <p><button class="btn primary" type="submit">Save submission settings</button></p>
  </form>
  <form method="post" style="margin-top:-6px"><?= csrf_field() ?><input type="hidden" name="do" value="testmail"><button class="btn ghost sm" type="submit"><i class="fa-regular fa-envelope"></i> Send a test email</button></form>
</div>

<div class="box form">
  <h2>Your password</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="do" value="password">
    <div class="grid3" style="grid-template-columns:1fr 1fr 1fr">
      <label>Current password <input type="password" name="current" required autocomplete="current-password"></label>
      <label>New password <input type="password" name="new" required minlength="10" autocomplete="new-password"></label>
      <label>Confirm <input type="password" name="confirm" required minlength="10" autocomplete="new-password"></label>
    </div>
    <p><button class="btn" type="submit">Change password</button></p>
  </form>
</div>

<div class="box form">
  <h2>Admin users</h2>
  <table>
    <?php foreach ($admins as $a): ?>
      <tr><td><b><?= e($a['username']) ?></b> <?= (int)$a['id'] === $me ? '<small>(you)</small>' : '' ?></td><td><small>since <?= e(substr($a['created_at'], 0, 10)) ?></small></td>
      <td><?php if ((int)$a['id'] !== $me): ?>
        <form method="post" data-confirm="Remove this admin?"><?= csrf_field() ?><input type="hidden" name="do" value="deluser"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="btn ghost sm" type="submit">Remove</button></form>
      <?php endif; ?></td></tr>
    <?php endforeach; ?>
  </table>
  <form method="post" class="grid3" style="grid-template-columns:1fr 1fr auto;align-items:end;margin-top:12px">
    <?= csrf_field() ?><input type="hidden" name="do" value="adduser">
    <label>New admin username <input name="username" required maxlength="32"></label>
    <label>Password <input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <button class="btn" type="submit">Add admin</button>
  </form>
</div>

<div class="box form">
  <h2>Backup &amp; export</h2>
  <p class="muted">Download a full copy of your database (all displays, types, sponsors, settings), or a spreadsheet of displays. Uploaded logos live in the <code>uploads</code> folder.</p>
  <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="do" value="backup"><button class="btn" type="submit"><i class="fa-solid fa-database"></i> Download database backup</button></form>
  <a class="btn" href="export.php"><i class="fa-solid fa-file-csv"></i> Export displays (CSV)</a>
</div>
<?php admin_foot(); ?>
