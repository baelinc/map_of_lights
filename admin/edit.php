<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$existing = $id ? row('SELECT * FROM displays WHERE id=?', [$id]) : null;
if ($id && !$existing) {
    flash('That display was not found.', 'err');
    header('Location: index.php');
    exit;
}
$cats = rows('SELECT * FROM categories ORDER BY sort,id');
$errors = [];

$v = $existing ?: [
    'status' => 'approved', 'name' => '', 'address' => '', 'city' => '', 'state' => '', 'zip' => '', 'lat' => null, 'lng' => null,
    'description' => '', 'hours' => '', 'season_start' => '', 'season_end' => '', 'halloween' => 0, 'halloween_notes' => '',
    'other_holidays' => '', 'music_station' => '', 'admission' => '', 'donation_url' => '', 'parking' => '', 'accessible' => 0,
    'logo' => '', 'photo' => '', 'gallery' => '[]', 'video_url' => '', 'remote_falcon_url' => '', 'pulsemesh_url' => '', 'website' => '', 'facebook' => '', 'instagram' => '', 'tiktok' => '', 'youtube' => '', 'x_url' => '',
    'other_url' => '', 'contact_name' => '', 'contact_email' => '', 'featured' => 0, 'trusted' => 0, 'admin_notes' => '', 'reject_reason' => '',
    'source' => 'admin', 'created_at' => '', 'ip_hash' => '',
];
$selCats = $existing ? array_map('intval', array_column(rows('SELECT category_id FROM display_categories WHERE display_id=?', [$id]), 'category_id')) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_too_big()) {
    $errors[] = 'The images were too large for the server to receive. Choose smaller images and try again.';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = (string)($_POST['act'] ?? 'save');
    [$d, $catIds, $errors] = clean_display($_POST);
    $status = (string)($_POST['status'] ?? $v['status']);
    if (!in_array($status, ['pending', 'approved', 'rejected', 'hidden'], true)) {
        $status = 'pending';
    }
    $d['featured'] = !empty($_POST['featured']) ? 1 : 0;
    $d['trusted'] = !empty($_POST['trusted']) ? 1 : 0;
    $d['admin_notes'] = clean_text($_POST['admin_notes'] ?? '', 1000, true);
    $reason = clean_text($_POST['reject_reason'] ?? '', 300);

    // Images
    $logo = $existing['logo'] ?? '';
    $photo = $existing['photo'] ?? '';
    [$newLogo, $e1] = save_image($_FILES['logo'] ?? null, 'logo', 512, true);
    [$newPhoto, $e2] = save_image($_FILES['photo'] ?? null, 'photo', 1400, false);
    $gal = gallery_list($existing['gallery'] ?? '[]');
    $galRm = array_values(array_intersect($gal, gallery_list($_POST['remove_gallery'] ?? [])));
    $galKeep = array_values(array_diff($gal, $galRm));
    [$galNew, $e6] = save_gallery_uploads($_FILES['gallery'] ?? null, max(0, GALLERY_MAX - count($galKeep)));
    foreach ($e6 as $e) {
        $errors[] = $e;
    }
    foreach ([$e1, $e2] as $e) {
        if ($e) {
            $errors[] = $e;
        }
    }

    if ($errors) {
        delete_upload($newLogo);
        delete_upload($newPhoto);
        delete_gallery_files($galNew);
        $v = array_merge($v, $d, ['status' => $status, 'reject_reason' => $reason]);
        $selCats = $catIds;
    } else {
        if (!empty($_POST['remove_logo']) && !$newLogo) {
            delete_upload($logo);
            $logo = '';
        }
        if (!empty($_POST['remove_photo']) && !$newPhoto) {
            delete_upload($photo);
            $photo = '';
        }
        if ($newLogo) {
            delete_upload($logo);
            $logo = $newLogo;
        }
        if ($newPhoto) {
            delete_upload($photo);
            $photo = $newPhoto;
        }
        delete_gallery_files($galRm);
        $d['logo'] = $logo;
        $d['photo'] = $photo;
        $d['gallery'] = json_encode(array_merge($galKeep, $galNew));
        $d['status'] = $status;
        $d['reject_reason'] = $reason;
        $d['updated_at'] = now();

        if ($existing) {
            $sets = [];
            $vals = [];
            foreach ($d as $k => $val) {
                $sets[] = "$k=?";
                $vals[] = $val;
            }
            $vals[] = $id;
            q('UPDATE displays SET ' . implode(',', $sets) . ' WHERE id=?', $vals);
        } else {
            $d['source'] = 'admin';
            $d['created_at'] = now();
            q('INSERT INTO displays (' . implode(',', array_keys($d)) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')', array_values($d));
            $id = (int)db()->lastInsertId();
        }
        set_display_categories($id, $catIds);

        $msg = 'Saved.';
        $type = 'ok';
        if ($act === 'approve' || ($status === 'approved' && ($existing['status'] ?? '') !== 'approved')) {
            [$ok, $m] = do_approve($id);
            $msg = $ok ? $m : $m;
            $type = $ok ? 'ok' : 'err';
            if (!$ok) {
                q('UPDATE displays SET status="pending" WHERE id=?', [$id]);
            }
        } elseif ($status === 'approved' && ($d['lat'] === null)) {
            [$ok, $m] = do_approve($id);
            if (!$ok) {
                q('UPDATE displays SET status="pending" WHERE id=?', [$id]);
                $msg = $m;
                $type = 'err';
            }
        } elseif ($act === 'reject') {
            q('UPDATE displays SET status="rejected", reject_reason=? WHERE id=?', [$reason, $id]);
            $msg = 'Rejected.';
            if (!empty($_POST['notify_reject']) && $d['contact_email'] !== '') {
                send_mail($d['contact_email'], 'About your light display submission',
                    "Hi" . ($d['contact_name'] ? ' ' . $d['contact_name'] : '') . ",\n\nThank you for submitting \"" . $d['name'] . "\" to the " . setting('site_title')
                    . ". Unfortunately we couldn't add it at this time." . ($reason ? "\n\nNote from our team: $reason" : '') . "\n\nYou are welcome to submit again with updated details.\n");
                $msg = 'Rejected, and the submitter was emailed.';
            }
        }
        flash($msg, $type);
        header('Location: ' . ($act === 'approve' || $act === 'reject' ? 'index.php' : 'edit.php?id=' . $id));
        exit;
    }
}

$mapLat = $v['lat'] !== null ? (float)$v['lat'] : (float)setting('map_lat');
$mapLng = $v['lng'] !== null ? (float)$v['lng'] : (float)setting('map_lng');
$isPending = ($v['status'] ?? '') === 'pending';

admin_head($existing ? 'Edit display' : 'Add display', 'edit');
?>
<h1><?= $existing ? 'Edit display' : 'Add a display' ?></h1>
<p class="muted">
  <?php if ($existing): ?>
    Submitted <?= e($v['created_at']) ?> · <?= $v['source'] === 'admin' ? 'added by an admin' : 'via the public form' ?> · <?= status_badge($v['status']) ?>
    <?php if ($v['status'] === 'approved'): ?> · <a href="../?d=<?= (int)$id ?>" target="_blank">View on map ↗</a><?php endif; ?>
  <?php else: ?>Entries you add yourself can go live right away.<?php endif; ?>
</p>
<?php foreach ($errors as $er): ?><div class="flash err"><?= e($er) ?></div><?php endforeach; ?>

<form class="form" method="post" enctype="multipart/form-data" autocomplete="off">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int)$id ?>">

  <fieldset>
    <legend>Basics</legend>
    <label>Name <input name="name" required maxlength="80" value="<?= e($v['name']) ?>"></label>
    <label>Description <textarea name="description" rows="5" maxlength="1200"><?= e($v['description']) ?></textarea></label>
    <div style="margin-top:12px;font-weight:700">Display types</div>
    <div class="cat-checks">
      <?php foreach ($cats as $c): ?>
        <label><input type="checkbox" name="categories[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $selCats, true) ? 'checked' : '' ?>> <?= e($c['emoji']) ?> <?= e($c['label']) ?></label>
      <?php endforeach; ?>
    </div>
    <div class="grid2">
      <label>Music radio station <input name="music_station" maxlength="24" value="<?= e($v['music_station']) ?>" placeholder="88.1 FM"></label>
      <label>Other holidays <input name="other_holidays" maxlength="120" value="<?= e($v['other_holidays']) ?>" placeholder="Thanksgiving, 4th of July"></label>
    </div>
    <label class="inline"><input type="checkbox" name="halloween" value="1" <?= $v['halloween'] ? 'checked' : '' ?>> 🎃 Also decorates for Halloween</label>
    <label>Halloween notes <input name="halloween_notes" maxlength="200" value="<?= e($v['halloween_notes']) ?>"></label>
  </fieldset>

  <fieldset>
    <legend>Location</legend>
    <label>Street address <input name="address" id="a-address" required maxlength="160" value="<?= e($v['address']) ?>"></label>
    <div class="grid3">
      <label>City <input name="city" id="a-city" maxlength="60" value="<?= e($v['city']) ?>"></label>
      <label>State <input name="state" id="a-state" maxlength="30" value="<?= e($v['state']) ?>"></label>
      <label>ZIP <input name="zip" id="a-zip" maxlength="10" value="<?= e($v['zip']) ?>"></label>
    </div>
    <p style="margin:12px 0 0">
      <button class="btn" type="button" id="a-geocode"><i class="fa-solid fa-location-dot"></i> Find address on map</button>
      <small id="a-geo-status"></small>
    </p>
    <div id="picker" data-lat="<?= e($mapLat) ?>" data-lng="<?= e($mapLng) ?>" data-has="<?= $v['lat'] !== null ? '1' : '0' ?>" data-zoom="<?= $v['lat'] !== null ? 17 : (int)setting('map_zoom') ?>"></div>
    <small>Click the map or drag the pin to set the exact spot.</small>
    <div class="grid2">
      <label>Latitude <input name="lat" id="a-lat" value="<?= e($v['lat']) ?>"></label>
      <label>Longitude <input name="lng" id="a-lng" value="<?= e($v['lng']) ?>"></label>
    </div>
  </fieldset>

  <fieldset>
    <legend>Visiting info</legend>
    <div class="grid2">
      <label>Lights on <input type="date" name="season_start" value="<?= e($v['season_start']) ?>"></label>
      <label>Lights off <input type="date" name="season_end" value="<?= e($v['season_end']) ?>"></label>
    </div>
    <label>Nightly hours <input name="hours" maxlength="160" value="<?= e($v['hours']) ?>"></label>
    <div class="grid2">
      <label>Admission <input name="admission" maxlength="120" value="<?= e($v['admission']) ?>" placeholder="Free, donations welcome"></label>
      <label>Donation link <input name="donation_url" maxlength="255" value="<?= e($v['donation_url']) ?>"></label>
    </div>
    <label>Parking / viewing tips <input name="parking" maxlength="160" value="<?= e($v['parking']) ?>"></label>
    <label class="inline"><input type="checkbox" name="accessible" value="1" <?= $v['accessible'] ? 'checked' : '' ?>> ♿ Wheelchair / stroller friendly</label>
  </fieldset>

  <fieldset>
    <legend>Logo, photo &amp; links</legend>
    <div class="grid2">
      <div>
        <label>Logo <input type="file" name="logo" data-shrink data-max="800" data-png="1" accept="image/png,image/jpeg,image/gif,image/webp"></label>
        <?php if ($v['logo']): ?><div class="img-prev"><img src="<?= e(upload_url($v['logo'], '../')) ?>" alt=""><label class="inline"><input type="checkbox" name="remove_logo" value="1"> Remove</label></div><?php endif; ?>
      </div>
      <div>
        <label>Display photo <input type="file" name="photo" data-shrink data-max="1600" accept="image/png,image/jpeg,image/gif,image/webp"></label>
        <?php if ($v['photo']): ?><div class="img-prev"><img src="<?= e(upload_url($v['photo'], '../')) ?>" alt=""><label class="inline"><input type="checkbox" name="remove_photo" value="1"> Remove</label></div><?php endif; ?>
      </div>
    </div>
    <label>More photos <small class="muted">(up to <?= GALLERY_MAX ?> in total)</small> <input type="file" name="gallery[]" multiple data-shrink data-max="1600" accept="image/png,image/jpeg,image/gif,image/webp"></label>
    <?php $curG = gallery_list($v['gallery'] ?? '[]'); if ($curG): ?><div style="display:flex;gap:12px;flex-wrap:wrap;margin:6px 0"><?php foreach ($curG as $g): ?>
      <div class="img-prev"><img src="<?= e(upload_url($g, '../')) ?>" alt=""><label class="inline"><input type="checkbox" name="remove_gallery[]" value="<?= e($g) ?>"> Remove</label></div><?php endforeach; ?></div><?php endif; ?>
    <div class="grid2">
      <label><i class="fa-solid fa-hand-pointer"></i> Remote Falcon link <input name="remote_falcon_url" maxlength="255" value="<?= e($v['remote_falcon_url'] ?? '') ?>"></label>
      <label><i class="fa-solid fa-headphones"></i> PulseMesh link (listen to the music) <input name="pulsemesh_url" maxlength="255" value="<?= e($v['pulsemesh_url'] ?? '') ?>"></label>
    </div>
    <label>Video of the show <small class="muted">(YouTube / Facebook link)</small> <input name="video_url" maxlength="255" value="<?= e($v['video_url'] ?? '') ?>"></label>
    <label>Website <input name="website" maxlength="255" value="<?= e($v['website']) ?>"></label>
    <div class="grid2">
      <label>Facebook <input name="facebook" maxlength="255" value="<?= e($v['facebook']) ?>"></label>
      <label>Instagram <input name="instagram" maxlength="255" value="<?= e($v['instagram']) ?>"></label>
      <label>TikTok <input name="tiktok" maxlength="255" value="<?= e($v['tiktok']) ?>"></label>
      <label>YouTube <input name="youtube" maxlength="255" value="<?= e($v['youtube']) ?>"></label>
      <label>X / Twitter <input name="x_url" maxlength="255" value="<?= e($v['x_url']) ?>"></label>
      <label>Other link <input name="other_url" maxlength="255" value="<?= e($v['other_url']) ?>"></label>
    </div>
  </fieldset>

  <fieldset>
    <legend>Private: contact &amp; admin</legend>
    <div class="grid2">
      <label>Contact name <input name="contact_name" maxlength="80" value="<?= e($v['contact_name']) ?>"></label>
      <label>Contact email <input type="email" name="contact_email" maxlength="120" value="<?= e($v['contact_email']) ?>"></label>
    </div>
    <div class="grid2">
      <label>Status
        <select name="status">
          <?php foreach (['pending' => 'Pending review', 'approved' => 'Approved (live)', 'rejected' => 'Rejected', 'hidden' => 'Hidden'] as $k => $l): ?>
            <option value="<?= $k ?>" <?= $v['status'] === $k ? 'selected' : '' ?>><?= $l ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="inline" style="align-self:end"><input type="checkbox" name="featured" value="1" <?= $v['featured'] ? 'checked' : '' ?>> ⭐ Featured (bigger glowing pin, listed first)</label>
      <label class="inline" style="align-self:end"><input type="checkbox" name="trusted" value="1" <?= !empty($v['trusted']) ? 'checked' : '' ?>> ✅ Trusted owner: their edits go live without approval</label>
    </div>
    <label>Private admin notes <textarea name="admin_notes" rows="2" maxlength="1000"><?= e($v['admin_notes']) ?></textarea></label>
    <?php if ($isPending || $v['status'] === 'rejected'): ?>
      <label>Reason if rejecting <small>(optional; can be emailed to the submitter)</small> <input name="reject_reason" maxlength="300" value="<?= e($v['reject_reason']) ?>"></label>
      <label class="inline"><input type="checkbox" name="notify_reject" value="1"> Email the submitter about the rejection</label>
    <?php endif; ?>
  </fieldset>

  <div class="sticky-actions">
    <?php if ($isPending): ?>
      <button class="btn ok" type="submit" name="act" value="approve"><i class="fa-solid fa-check"></i> Save &amp; approve</button>
      <button class="btn danger" type="submit" name="act" value="reject"><i class="fa-solid fa-xmark"></i> Reject</button>
    <?php endif; ?>
    <button class="btn <?= $isPending ? 'ghost' : 'primary' ?>" type="submit" name="act" value="save"><i class="fa-solid fa-floppy-disk"></i> Save changes</button>
    <a class="btn ghost" href="index.php">Cancel</a>
  </div>
</form>

<?php if ($existing && $existing['status'] === 'approved' && is_full_admin()): ?>
<?php $fbLast = row('SELECT * FROM fb_posts WHERE display_id=? AND ok IN (0,1) ORDER BY id DESC LIMIT 1', [(int)$id]); ?>
<div class="box">
  <h2><i class="fa-brands fa-facebook"></i> Facebook</h2>
  <?php if (!fb_ready()): ?>
    <p class="muted" style="margin-top:0">Facebook is not connected yet. <a href="facebook.php">Set it up</a> to post displays to your Page from here.</p>
  <?php else: ?>
    <p class="muted" style="margin-top:0"><?php if ($fbLast && $fbLast['ok']): ?>Posted to your Page on <?= e($fbLast['created_at']) ?> UTC.<?php elseif ($fbLast): ?>The last attempt failed: <?= e($fbLast['error']) ?><?php else: ?>Not posted to your Page yet. You can post this display now, even if it has been live for a while.<?php endif; ?></p>
    <details style="margin:0 0 10px"><summary class="muted" style="cursor:pointer">Preview of the post</summary>
      <div class="panel-box" style="white-space:pre-wrap;padding:12px;margin-top:6px"><?= e(fb_message($existing)) ?></div></details>
    <form method="post" action="action.php" data-confirm="Post this display to your Facebook Page now?">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="do" value="fb_post">
      <button class="btn <?= ($fbLast && $fbLast['ok']) ? 'ghost' : 'primary' ?>" type="submit"><i class="fa-brands fa-facebook"></i> <?= ($fbLast && $fbLast['ok']) ? 'Post again' : 'Post to Facebook' ?></button>
    </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($existing && in_array($existing['status'], ['approved', 'hidden'], true)): ?>
<div class="box">
  <h2>🔗 Owner's private edit link</h2>
  <p class="muted" style="margin-top:0">Lets the owner propose changes (details, hours, logo, photos, links). Their changes wait in <a href="edits.php">Change requests</a> until you approve them.
    <?php if ($existing['edit_token_at']): ?>Current link created <?= e($existing['edit_token_at']) ?>.<?php else: ?>No link has been sent yet.<?php endif; ?>
    Contact email on file: <b><?= $existing['contact_email'] !== '' ? e($existing['contact_email']) : 'none (add one above and save first)' ?></b></p>
  <p style="margin-top:0"><a href="../sign.php?d=<?= (int)$id ?>" target="_blank" rel="noopener"><i class="fa-solid fa-print"></i> Yard sign with QR code</a>
    <?php if ($existing['contact_email'] !== ''): ?> · <a href="message.php?id=<?= (int)$id ?>"><i class="fa-regular fa-envelope"></i> Send the owner a message</a><?php endif; ?></p>
  <?php $curLink = current_edit_link_url((int)$id); ?>
  <?php if ($curLink): ?>
    <label style="margin-top:6px">Current link <small class="muted">(only you can see this)</small></label>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <input id="cur-link" readonly value="<?= e($curLink) ?>" style="flex:1;min-width:260px">
      <button class="btn sm" type="button" data-copy="cur-link"><i class="fa-regular fa-copy"></i> Copy</button>
      <a class="btn sm ghost" href="<?= e($curLink) ?>" target="_blank" rel="noopener">Open as owner</a>
    </div>
  <?php elseif ($existing['edit_token_at']): ?>
    <p class="muted"><i class="fa-solid fa-circle-info"></i> A link was sent before links could be viewed here, so it can't be shown. Send a new one below and it will be visible from then on.</p>
  <?php endif; ?>
  <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px">
    <?php if ($curLink): ?>
    <form method="post" action="action.php" data-confirm="Email the SAME edit link to <?= e($existing['contact_email']) ?>?">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="do" value="send_link"><input type="hidden" name="mode" value="same">
      <button class="btn primary" type="submit" <?= $existing['contact_email'] === '' ? 'disabled' : '' ?>><i class="fa-regular fa-paper-plane"></i> Email same link</button>
    </form>
    <?php endif; ?>
    <form method="post" action="action.php" data-confirm="Email a NEW edit link to <?= e($existing['contact_email']) ?>? The current link will stop working.">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="do" value="send_link"><input type="hidden" name="mode" value="new">
      <button class="btn <?= $curLink ? 'ghost' : 'primary' ?>" type="submit" <?= $existing['contact_email'] === '' ? 'disabled' : '' ?>><i class="fa-solid fa-rotate"></i> <?= $curLink ? 'Email NEW link' : 'Email edit link' ?></button>
    </form>
    <form method="post" action="action.php" data-confirm="Create a new link without emailing it? The current link will stop working.">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="do" value="make_link">
      <button class="btn ghost" type="submit"><i class="fa-solid fa-key"></i> <?= $curLink ? 'Regenerate (no email)' : 'Create link (no email)' ?></button>
    </form>
    <?php if ($existing['edit_token_at']): ?>
    <form method="post" action="action.php" data-confirm="Turn off the owner's edit link?">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="do" value="revoke_link">
      <button class="btn ghost" type="submit">Turn off link</button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php if ($existing): ?>
<form method="post" action="action.php" data-confirm="Permanently delete this display and its images? This cannot be undone.">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="do" value="delete">
  <button class="btn danger" type="submit"><i class="fa-regular fa-trash-can"></i> Delete permanently</button>
</form>
<?php endif; ?>
<?php admin_foot(); ?>
