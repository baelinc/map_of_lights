<?php
/**
 * Owner edit page, reached only through the private link emailed by the admin (edit.php?t=TOKEN).
 * Changes are NOT published: they are queued for admin approval.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
header('Referrer-Policy: no-referrer'); // the URL contains the secret token: never leak it to CDNs
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
if (!installed()) {
    header('Location: setup.php');
    exit;
}
start_session();

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$title = setting('site_title');

function edit_page_open(string $title, string $heading): void
{
    ?><!doctype html>
<html lang="en" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer">
<title><?= e($heading) ?> · <?= e($title) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Mountains+of+Christmas:wght@700&family=Nunito:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="<?= e(asset_v('assets/style.css')) ?>">
</head><body>
<header class="topbar"><div class="topbar-inner"><div class="brand"><span class="brand-star">🎄</span><div><h1><?= e($title) ?></h1><p>Update your listing</p></div></div></div></header>
<div class="modal static"><div class="modal-card">
<?php
}

function edit_page_close(bool $withMap = false): void
{
    echo '</div></div><script src="' . e(asset_v('assets/imgshrink.js')) . '"></script>';
    if ($withMap) {
        echo '<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script><script src="' . e(asset_v('assets/edit.js')) . '"></script>';
    }
    echo '</body></html>';
}

function edit_invalid(string $title, string $msg): void
{
    http_response_code(404);
    edit_page_open($title, 'Link not valid');
    echo '<div class="done"><div class="done-emoji">🔒</div><h2>This link is not valid</h2><p class="muted">' . e($msg) . '</p></div>';
    edit_page_close();
    exit;
}

if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
    rate_limit('edtok:' . ip_hash(), 15, 3600);
    edit_invalid($title, 'The link may be incomplete or out of date. Please ask the site team for a new one.');
}
if (!rate_peek('edtok:' . ip_hash(), 15, 3600)) {
    http_response_code(429);
    exit('Too many attempts. Please try again later.');
}
$disp = row('SELECT * FROM displays WHERE edit_token_hash=? AND edit_token_hash<>"" AND status IN ("approved","hidden")', [hash('sha256', $token)]);
if (!$disp) {
    rate_limit('edtok:' . ip_hash(), 15, 3600);
    edit_invalid($title, 'This link has expired or been replaced. Please ask the site team to send you a new one.');
}
$id = (int)$disp['id'];
$cats = rows('SELECT * FROM categories ORDER BY sort,id');
$pendingRow = row('SELECT * FROM display_edits WHERE display_id=? AND status="pending" ORDER BY id DESC LIMIT 1', [$id]);
$pending = $pendingRow ? (json_decode($pendingRow['payload'], true) ?: []) : [];
$errors = [];
$curCats = array_map('intval', array_column(rows('SELECT category_id FROM display_categories WHERE display_id=?', [$id]), 'category_id'));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_too_big()) {
    $errors[] = 'Your photos were too large for this server to receive. Please choose smaller images, or try again (large photos are normally shrunk for you automatically).';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'confirm_season') {
    csrf_check();
    if (renewal_active()) {
        confirm_season($id);
    }
    header('Location: edit.php?t=' . $token . '&renewed=1');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (trim((string)($_POST['company_fax'] ?? '')) !== '') { // honeypot
        header('Location: edit.php?t=' . $token . '&sent=1');
        exit;
    }
    if (check_form_token((string)($_POST['form_token'] ?? '')) === 'fast') {
        $errors[] = 'That was quick! Please review your changes and press Save again.';
    } elseif (check_form_token((string)($_POST['form_token'] ?? '')) !== 'ok') {
        $errors[] = 'Your form expired. Please reload this page and try again.';
    } elseif (!rate_limit('edsub:' . $id, 8, 3600)) {
        $errors[] = 'You have sent several changes recently. Please try again in a little while.';
    }

    [$d, $catIds, $e2] = clean_display($_POST);
    $errors = array_merge($errors, $e2);
    if (!$catIds) {
        $errors[] = 'Please choose at least one display type.';
    }
    if ($d['contact_email'] === '') {
        $errors[] = 'Please keep a contact email so we can reach you.';
    }
    if (preg_match_all('~https?://|www\.~i', strtolower($d['description'])) > 1) {
        $errors[] = 'Please keep links in the website and social media boxes.';
    }

    $carryLogo = (string)($pending['new_logo'] ?? '');
    $carryPhoto = (string)($pending['new_photo'] ?? '');
    $upLogo = $upPhoto = null;
    $keep = $_SESSION['edit_keep'][$id] ?? [];
    // pictures are saved even if the text has a problem, so they don't have to be picked again
    [$upLogo, $e3] = save_image($_FILES['logo'] ?? null, 'logo', 512, true);
    [$upPhoto, $e4] = save_image($_FILES['photo'] ?? null, 'photo', 1400, false);
    foreach ([$e3, $e4] as $er) {
        if ($er) {
            $errors[] = $er;
        }
    }
    // extra photos: existing ones the owner ticked "Remove" on, new ones waiting from an earlier send, plus new uploads
    $curGal = gallery_list($disp['gallery']);
    $pendNew = gallery_list($pending['new_gallery'] ?? []);
    $keepGal = gallery_list($keep['gallery'] ?? []);
    $rmSel = gallery_list($_POST['remove_gallery'] ?? []);
    $rmExisting = array_values(array_intersect($curGal, $rmSel));
    $rmNew = array_values(array_intersect(array_merge($pendNew, $keepGal), $rmSel));
    $leftExisting = array_values(array_diff($curGal, $rmExisting));
    $leftNew = array_values(array_diff(array_merge($pendNew, $keepGal), $rmNew));
    [$upGal, $e7] = save_gallery_uploads($_FILES['gallery'] ?? null, max(0, GALLERY_MAX - count($leftExisting) - count($leftNew)));
    foreach ($e7 as $er) {
        $errors[] = $er;
    }
    $allNewGal = array_merge($leftNew, $upGal);
    $keep['gallery'] = array_values(array_diff($allNewGal, $pendNew)); // files not yet part of a saved request
    foreach (['logo' => &$upLogo, 'photo' => &$upPhoto] as $k => &$ref) {
        if ($ref) {
            delete_upload($keep[$k] ?? '');
            $keep[$k] = $ref;
        } elseif (!empty($keep[$k])) {
            $ref = $keep[$k]; // use the picture kept from the earlier attempt
        }
    }
    unset($ref);
    // moving the display to a new address: it must still be inside the service area
    if (!$errors && area_enforced() && setting('area_action') !== 'flag'
        && ($d['address'] !== $disp['address'] || $d['city'] !== $disp['city'] || $d['state'] !== $disp['state'] || $d['zip'] !== $disp['zip'])) {
        if (area_check($d)[0] === 'outside') {
            $errors[] = area_message();
        }
    }
    if ($errors) {
        $_SESSION['edit_keep'][$id] = $keep;
        $keptNote = ($keep['logo'] ?? '') || ($keep['photo'] ?? '') || !empty($keep['gallery']);
        if ($keptNote) {
            $errors[] = 'Your picture was kept, so you do not need to choose it again.';
        }
    } else {
        unset($_SESSION['edit_keep'][$id]);
    }

    if (!$errors) {
        delete_gallery_files($rmNew); // removed before they were ever approved
        // images: new upload wins, "remove" clears, otherwise keep whatever was already waiting
        $removeLogo = !empty($_POST['remove_logo']);
        $removePhoto = !empty($_POST['remove_photo']);
        $newLogo = $carryLogo;
        $newPhoto = $carryPhoto;
        if ($upLogo) { delete_upload($carryLogo); $newLogo = $upLogo; $removeLogo = false; }
        elseif ($removeLogo) { delete_upload($carryLogo); $newLogo = ''; }
        if ($upPhoto) { delete_upload($carryPhoto); $newPhoto = $upPhoto; $removePhoto = false; }
        elseif ($removePhoto) { delete_upload($carryPhoto); $newPhoto = ''; }

        // location: if the address changed but the pin did not, look the new address up
        $addrChanged = $d['address'] !== $disp['address'] || $d['city'] !== $disp['city'] || $d['state'] !== $disp['state'] || $d['zip'] !== $disp['zip'];
        $pinSame = $d['lat'] === null || ($disp['lat'] !== null && abs($d['lat'] - (float)$disp['lat']) < 0.000002 && abs($d['lng'] - (float)$disp['lng']) < 0.000002);
        if ($addrChanged && $pinSame) {
            $g = geocode('', ['street' => $d['address'], 'city' => $d['city'], 'state' => $d['state'], 'zip' => $d['zip']]);
            $d['lat'] = $g ? $g[0] : null;
            $d['lng'] = $g ? $g[1] : null;
        }
        if ($d['lat'] === null && $disp['lat'] !== null && !$addrChanged) {
            $d['lat'] = (float)$disp['lat'];
            $d['lng'] = (float)$disp['lng'];
        }

        $payload = array_intersect_key($d, EDIT_FIELDS);
        $payload['cats'] = $catIds;
        $payload['new_logo'] = $newLogo;
        $payload['new_photo'] = $newPhoto;
        $payload['remove_logo'] = $removeLogo && $newLogo === '';
        $payload['remove_photo'] = $removePhoto && $newPhoto === '';
        $payload['new_gallery'] = $allNewGal;
        $payload['remove_gallery'] = $rmExisting;
        $payload['addr_changed'] = $addrChanged;

        // Trusted displays: the owner's changes go live at once (an address that could not be placed on the map still waits for review)
        if (!empty($disp['trusted']) && !($addrChanged && ($payload['lat'] ?? null) === null)) {
            if ($pendingRow) {
                q('DELETE FROM display_edits WHERE id=?', [$pendingRow['id']]);
            }
            apply_edit(['display_id' => $id, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            if (setting('notify_email') !== '') {
                send_mail(setting('notify_email'), 'Trusted update (live): ' . $disp['name'],
                    "The owner of \"" . $disp['name'] . "\" (a trusted display) changed their listing. The changes are already live.\n\nSee it:\n" . base_url() . "/admin/edit.php?id=$id\n");
            }
            header('Location: edit.php?t=' . $token . '&live=1');
            exit;
        }
        if ($pendingRow) {
            q('DELETE FROM display_edits WHERE id=?', [$pendingRow['id']]); // newest request replaces the older one
        }
        q('INSERT INTO display_edits (display_id,status,payload,ip_hash,created_at) VALUES (?,?,?,?,?)', [$id, 'pending', json_encode($payload, JSON_UNESCAPED_UNICODE), ip_hash(), now()]);
        $editId = (int)db()->lastInsertId();
        if (setting('notify_email') !== '') {
            send_mail(setting('notify_email'), 'Change request: ' . $disp['name'],
                "The owner of \"" . $disp['name'] . "\" has proposed changes to their listing.\n\nReview them here:\n" . base_url() . "/admin/edits.php?id=$editId\n");
        }
        header('Location: edit.php?t=' . $token . '&sent=1');
        exit;
    }
    // validation failed: redisplay what they typed
    $pending = array_merge($pending, array_intersect_key($d, EDIT_FIELDS), ['cats' => $catIds]);
}

// values to show: pending proposal if any, otherwise the live listing
$v = array_merge($disp, array_intersect_key($pending, EDIT_FIELDS));
$selCats = isset($pending['cats']) ? array_map('intval', $pending['cats']) : $curCats;
$galExisting = gallery_list($disp['gallery']);
$galPendRm = gallery_list($pending['remove_gallery'] ?? []);
$galWaiting = array_values(array_unique(array_merge(gallery_list($pending['new_gallery'] ?? []), gallery_list($_SESSION['edit_keep'][$id]['gallery'] ?? []))));
$kLogo = $_SESSION['edit_keep'][$id]['logo'] ?? '';
$kPhoto = $_SESSION['edit_keep'][$id]['photo'] ?? '';
$shownLogo = $kLogo !== '' ? $kLogo : (array_key_exists('new_logo', $pending) && $pending['new_logo'] !== '' ? $pending['new_logo'] : (!empty($pending['remove_logo']) ? '' : $disp['logo']));
$shownPhoto = $kPhoto !== '' ? $kPhoto : (array_key_exists('new_photo', $pending) && $pending['new_photo'] !== '' ? $pending['new_photo'] : (!empty($pending['remove_photo']) ? '' : $disp['photo']));
$fv = make_form_token();

edit_page_open($title, 'Edit your listing');
?>
<h2>✏️ Update “<?= e($disp['name']) ?>”</h2>
<p class="muted">Make your changes below and press <b>Send changes for approval</b>. Our team reviews every change before it appears on the map.
  <?php if ($disp['status'] === 'hidden'): ?>(Your listing is currently hidden. Ask us if you would like it shown again.)<?php endif; ?></p>
<p style="text-align:right;margin:0 0 8px"><a href="sign.php?d=<?= (int)$id ?>" target="_blank" rel="noopener"><i class="fa-solid fa-print"></i> Print a yard sign with a QR code</a></p>
<?php if (isset($_GET['renewed'])): ?><div class="ok-banner">🎄 Thank you! You are confirmed for <?= (int)season_year() ?>. Your display stays on the map.</div>
<?php elseif (renewal_active() && (int)$disp['season_confirmed'] !== season_year()): ?>
<div class="ok-banner" style="border-color:#ffd166">
  <b>🎅 Are you decorating in <?= (int)season_year() ?>?</b><br>Please confirm so visitors don't drive to a dark house. You can still update your details below first.
  <form method="post" action="edit.php?t=<?= e($token) ?>" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="do" value="confirm_season">
    <button class="btn" type="submit">Yes, we're decorating this year!</button></form>
</div>
<?php endif; ?>
<?php if (isset($_GET['live'])): ?><div class="ok-banner">✅ Saved! Your changes are live on the map now.</div><?php endif; ?>
<?php if (isset($_GET['sent'])): ?><div class="ok-banner">✅ Thank you! Your changes were sent and are waiting for review. You can come back to this page and send more changes any time.
  <?php if (!empty($pending['new_logo']) || !empty($pending['new_photo']) || !empty($pending['remove_logo']) || !empty($pending['remove_photo'])): ?><br>📷 Pictures received:
    <?= !empty($pending['new_logo']) ? 'new logo ✔ ' : '' ?><?= !empty($pending['new_photo']) ? 'new photo ✔ ' : '' ?><?= !empty($pending['remove_logo']) ? 'logo removal ✔ ' : '' ?><?= !empty($pending['remove_photo']) ? 'photo removal ✔' : '' ?>
    <small>(They show on the map once approved. The previews below are what you sent.)</small><?php endif; ?></div><?php endif; ?>
<?php if ($pendingRow && !isset($_GET['sent'])): ?><div class="ok-banner">⏳ You have changes waiting for review (sent <?= e(date('M j, g:ia', strtotime($pendingRow['created_at']))) ?>). The form shows them. Sending again replaces them.</div><?php endif; ?>
<?php if ($errors): ?><div class="form-error" role="alert" id="form-error"><?= e(implode(' ', $errors)) ?></div><?php endif; ?>

<form method="post" action="edit.php?t=<?= e($token) ?>" enctype="multipart/form-data" novalidate autocomplete="off" id="edit-form">
  <input type="hidden" name="t" value="<?= e($token) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="form_token" value="<?= e($fv) ?>">
  <input type="hidden" name="lat" id="f-lat" value="<?= e($v['lat']) ?>">
  <input type="hidden" name="lng" id="f-lng" value="<?= e($v['lng']) ?>">
  <div class="hp" aria-hidden="true"><label>Fax <input type="text" name="company_fax" tabindex="-1" autocomplete="off"></label></div>

  <fieldset><legend>About your display</legend>
    <label>Display name <input name="name" maxlength="80" required value="<?= e($v['name']) ?>"></label>
    <label>Description (optional) <textarea name="description" rows="4" maxlength="1200"><?= e($v['description']) ?></textarea></label>
    <div class="field-label">Display types</div>
    <div class="checks">
      <?php foreach ($cats as $c): ?>
      <label class="check" style="--c:<?= e($c['color']) ?>"><input type="checkbox" name="categories[]" value="<?= (int)$c['id'] ?>" <?= in_array((int)$c['id'], $selCats, true) ? 'checked' : '' ?>><span><?= e($c['emoji']) ?> <?= e($c['label']) ?></span></label>
      <?php endforeach; ?>
    </div>
    <label>Radio station for the music show <input name="music_station" maxlength="24" value="<?= e($v['music_station']) ?>" placeholder="88.1 FM"></label>
    <div class="checks"><label class="check" style="--c:#ff9f1c"><input type="checkbox" name="halloween" value="1" id="f-hal" <?= $v['halloween'] ? 'checked' : '' ?>><span>🎃 We decorate for Halloween too</span></label></div>
    <label id="hal-notes" <?= $v['halloween'] ? '' : 'hidden' ?>>Halloween notes <input name="halloween_notes" maxlength="200" value="<?= e($v['halloween_notes']) ?>"></label>
    <label>Other holidays <input name="other_holidays" maxlength="120" value="<?= e($v['other_holidays']) ?>"></label>
  </fieldset>

  <fieldset><legend>Where to find you</legend>
    <label>Street address <input name="address" id="f-address" maxlength="160" required value="<?= e($v['address']) ?>"></label>
    <div class="grid3">
      <label>City <input name="city" id="f-city" maxlength="60" value="<?= e($v['city']) ?>"></label>
      <label>State <input name="state" id="f-state" maxlength="30" value="<?= e($v['state']) ?>"></label>
      <label>ZIP <input name="zip" id="f-zip" maxlength="10" value="<?= e($v['zip']) ?>"></label>
    </div>
    <button class="btn small" type="button" id="btn-geocode"><i class="fa-solid fa-location-dot"></i> Find my address on the map</button>
    <small id="geo-status" class="muted"></small>
    <div id="mini-map" data-lat="<?= e($v['lat']) ?>" data-lng="<?= e($v['lng']) ?>" <?= $v['lat'] === null ? 'hidden' : '' ?>></div>
    <small class="muted">Drag the pin to the exact spot if needed. If you change your address, press the button above.</small>
  </fieldset>

  <fieldset><legend>Visiting info</legend>
    <div class="grid2">
      <label>Lights on <input type="date" name="season_start" value="<?= e($v['season_start']) ?>"></label>
      <label>Lights off <input type="date" name="season_end" value="<?= e($v['season_end']) ?>"></label>
    </div>
    <label>Nightly hours <input name="hours" maxlength="160" value="<?= e($v['hours']) ?>"></label>
    <label>Admission <input name="admission" maxlength="120" value="<?= e($v['admission']) ?>"></label>
    <label>Donation link <input name="donation_url" maxlength="255" value="<?= e($v['donation_url']) ?>"></label>
    <label>Parking / viewing tips <input name="parking" maxlength="160" value="<?= e($v['parking']) ?>"></label>
    <div class="checks"><label class="check" style="--c:#4cc9f0"><input type="checkbox" name="accessible" value="1" <?= $v['accessible'] ? 'checked' : '' ?>><span>♿ Wheelchair / stroller friendly</span></label></div>
  </fieldset>

  <fieldset><legend>Logo, photo &amp; links</legend>
    <div class="grid2">
      <div>
        <label>Logo <input type="file" name="logo" data-shrink data-max="800" data-png="1" accept="image/png,image/jpeg,image/gif,image/webp"></label>
        <?php if ($shownLogo): ?><div class="cur-img"><img src="<?= e(upload_url($shownLogo)) ?>" alt="Current logo"><label class="check" style="--c:#e63946"><input type="checkbox" name="remove_logo" value="1"><span>Remove</span></label></div><?php endif; ?>
      </div>
      <div>
        <label>Display photo <input type="file" name="photo" data-shrink data-max="1600" accept="image/png,image/jpeg,image/gif,image/webp"></label>
        <?php if ($shownPhoto): ?><div class="cur-img"><img src="<?= e(upload_url($shownPhoto)) ?>" alt="Current photo"><label class="check" style="--c:#e63946"><input type="checkbox" name="remove_photo" value="1"><span>Remove</span></label></div><?php endif; ?>
      </div>
    </div>
    <label>More photos <small class="muted">(up to <?= GALLERY_MAX ?> in total, they wait for approval)</small> <input type="file" name="gallery[]" multiple data-shrink data-max="1600" accept="image/png,image/jpeg,image/gif,image/webp"></label>
    <?php if ($galExisting || $galWaiting): ?><div style="display:flex;gap:12px;flex-wrap:wrap;margin:6px 0">
      <?php foreach ($galExisting as $g): ?><div class="cur-img"><img src="<?= e(upload_url($g)) ?>" alt="Extra photo"><label class="check" style="--c:#e63946"><input type="checkbox" name="remove_gallery[]" value="<?= e($g) ?>" <?= in_array($g, $galPendRm, true) ? 'checked' : '' ?>><span>Remove</span></label></div><?php endforeach; ?>
      <?php foreach ($galWaiting as $g): ?><div class="cur-img"><img src="<?= e(upload_url($g)) ?>" alt="New extra photo"><small class="muted">waiting for approval</small><label class="check" style="--c:#e63946"><input type="checkbox" name="remove_gallery[]" value="<?= e($g) ?>"><span>Remove</span></label></div><?php endforeach; ?>
    </div><?php endif; ?>
    <label><i class="fa-solid fa-circle-play"></i> Video of your show <small class="muted">(YouTube / Facebook link)</small> <input name="video_url" maxlength="255" value="<?= e($v['video_url'] ?? '') ?>"></label>
      <p class="muted" style="margin:10px 0 2px"><i class="fa-solid fa-wand-magic-sparkles"></i> <b>Animated show?</b> Remote Falcon lets visitors request songs from their phone; PulseMesh lets them listen to the music on their phone:</p>
          <div class="grid2">
            <label><i class="fa-solid fa-hand-pointer"></i> Remote Falcon link <input name="remote_falcon_url" maxlength="255" value="<?= e($v['remote_falcon_url'] ?? '') ?>"></label>
            <label><i class="fa-solid fa-headphones"></i> PulseMesh link (listen to the music) <input name="pulsemesh_url" maxlength="255" value="<?= e($v['pulsemesh_url'] ?? '') ?>"></label>
          </div>
    <label><i class="fa-solid fa-globe"></i> Website <input name="website" maxlength="255" value="<?= e($v['website']) ?>"></label>
    <div class="grid2">
      <label><i class="fa-brands fa-facebook"></i> Facebook <input name="facebook" maxlength="255" value="<?= e($v['facebook']) ?>"></label>
      <label><i class="fa-brands fa-instagram"></i> Instagram <input name="instagram" maxlength="255" value="<?= e($v['instagram']) ?>"></label>
      <label><i class="fa-brands fa-tiktok"></i> TikTok <input name="tiktok" maxlength="255" value="<?= e($v['tiktok']) ?>"></label>
      <label><i class="fa-brands fa-youtube"></i> YouTube <input name="youtube" maxlength="255" value="<?= e($v['youtube']) ?>"></label>
      <label><i class="fa-brands fa-x-twitter"></i> X / Twitter <input name="x_url" maxlength="255" value="<?= e($v['x_url']) ?>"></label>
      <label><i class="fa-solid fa-link"></i> Other link <input name="other_url" maxlength="255" value="<?= e($v['other_url']) ?>"></label>
    </div>
  </fieldset>

  <fieldset><legend>Contact <small>(private, never shown on the map)</small></legend>
    <div class="grid2">
      <label>Your name <input name="contact_name" maxlength="80" value="<?= e($v['contact_name']) ?>"></label>
      <label>Email <input type="email" name="contact_email" maxlength="120" required value="<?= e($v['contact_email']) ?>"></label>
    </div>
  </fieldset>

  <div class="form-actions">
    <button class="btn primary" type="submit"><i class="fa-solid fa-paper-plane"></i> Send changes for approval</button>
  </div>
</form>
<?php edit_page_close(true); ?>
