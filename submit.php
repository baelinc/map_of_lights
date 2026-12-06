<?php
/**
 * Public submission endpoint with layered bot protection:
 *   1. Session-bound CSRF token
 *   2. Signed, time-stamped form token only issued to browsers that run our JavaScript
 *   3. Hidden honeypot field
 *   4. Minimum fill-in time (people are never faster than a few seconds)
 *   5. Cloudflare Turnstile (when keys are set) or the built-in image captcha
 *   6. Per-IP and global rate limits
 *   7. Spam heuristics + duplicate detection
 *   8. Nothing goes live until an admin approves it
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();

if (!installed()) {
    json_out(['ok' => false, 'error' => 'Site is not installed yet.'], 503);
}
start_session();

/* ---------------- GET: hand out tokens ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['action'] ?? '') !== 'token') {
        json_out(['ok' => false], 400);
    }
    json_out([
        'ok'      => true,
        'csrf'    => csrf_token(),
        'token'   => make_form_token(),
        'open'    => setting('allow_submissions') === '1',
        'captcha' => turnstile_enabled() ? 'turnstile' : 'image',
        'sitekey' => turnstile_enabled() ? setting('turnstile_site') : '',
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false], 405);
}

/* ---------------- POST: handle submission ---------------- */
if (post_too_big()) {
    json_out(['ok' => false, 'error' => 'Your images were too large for the server. Please choose smaller images and try again.', 'refresh_token' => true], 413);
}
if (setting('allow_submissions') !== '1') {
    json_out(['ok' => false, 'error' => 'New submissions are currently closed.'], 403);
}
if (!csrf_ok()) {
    json_out(['ok' => false, 'error' => 'Your session expired. Please close this form and open it again.', 'refresh' => true], 403);
}
if (!rate_limit('post:' . ip_hash(), 25, 3600)) {
    json_out(['ok' => false, 'error' => 'Too many attempts. Please try again later.'], 429);
}

// Honeypot: real people never see or fill this field. Pretend success so bots learn nothing.
if (trim((string)($_POST['company_fax'] ?? '')) !== '' || trim((string)($_POST['url_confirm'] ?? '')) !== '') {
    json_out(['ok' => true, 'message' => 'Thank you! Your display has been submitted for review.']);
}

$tok = check_form_token((string)($_POST['form_token'] ?? ''));
if ($tok === 'fast') {
    json_out(['ok' => false, 'error' => 'That was fast! Please take a moment to double-check your details, then submit again.', 'refresh_token' => true], 422);
}
if ($tok !== 'ok') {
    json_out(['ok' => false, 'error' => 'Your form expired. Please close it and open it again.', 'refresh' => true], 422);
}

// Quotas on actual submissions
if (!rate_peek('sub-h:' . ip_hash(), 3, 3600) || !rate_peek('sub-d:' . ip_hash(), 6, 86400) || !rate_peek('sub-all', 150, 86400)) {
    json_out(['ok' => false, 'error' => 'You have submitted several displays recently. Please try again later.'], 429);
}

// Captcha
if (turnstile_enabled()) {
    if (!turnstile_verify((string)($_POST['cf-turnstile-response'] ?? ''))) {
        json_out(['ok' => false, 'error' => 'Please complete the human check and try again.', 'captcha' => true], 422);
    }
} else {
    $cap = $_SESSION['captcha'] ?? null;
    unset($_SESSION['captcha']); // one try per image
    $given = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['captcha'] ?? '')));
    if (!$cap || $cap['exp'] < time() || $given === '' || !hash_equals($cap['h'], hash_hmac('sha256', $given, secret()))) {
        json_out(['ok' => false, 'error' => 'The letters did not match. Here is a fresh image, please try again.', 'captcha' => true], 422);
    }
}

[$d, $catIds, $errors] = clean_display($_POST);

if (!$catIds) {
    $errors[] = 'Please choose at least one display type.';
}
if ($d['contact_email'] === '') {
    $errors[] = 'Please add a contact email so we can reach you about your listing (it is never shown publicly).';
}

// Spam heuristics
$blob = strtolower($d['name'] . ' ' . $d['description'] . ' ' . $d['hours'] . ' ' . $d['admission'] . ' ' . $d['parking']);
if (preg_match_all('~https?://|www\.~', $blob) > 1) {
    $errors[] = 'Please keep links in the website and social media boxes instead of the description.';
}
if (preg_match('/\b(viagra|casino|crypto|bitcoin|forex|loan|seo services|escort|porn|betting|cbd)\b/i', $blob)) {
    $errors[] = 'Your submission looks like spam. If this is a mistake, please contact us directly.';
}

// Duplicate listing
$dup = val('SELECT COUNT(*) FROM displays WHERE status IN ("pending","approved") AND (lower(name)=lower(?) OR lower(address)=lower(?))', [$d['name'], $d['address']]);
if ((int)$dup > 0) {
    $errors[] = 'This display (or address) is already listed or waiting for review. Need a change? Please contact us.';
}

// Service area (only when the admin turned it on and drew an area)
$areaNote = '';
if (!$errors && area_enforced()) {
    [$where, $alat, $alng, $acounty] = area_check($d);
    if ($where === 'outside' && setting('area_action') !== 'flag') {
        json_out(['ok' => false, 'error' => area_message(), 'out_of_area' => true, 'refresh_token' => true], 422);
    }
    if ($where === 'outside') {
        $areaNote = 'OUTSIDE the service area' . ($acounty !== '' ? ' (location is in ' . $acounty . ')' : '') . ' - please review.';
    } elseif ($where === 'unknown') {
        $areaNote = 'Could not verify the address is inside the service area - please check the pin.';
    }
}

if ($errors) {
    json_out(['ok' => false, 'error' => implode(' ', $errors), 'errors' => $errors, 'refresh_token' => true], 422);
}

// Images
[$logo, $e1] = save_image($_FILES['logo'] ?? null, 'logo', 512, true);
[$photo, $e2] = save_image($_FILES['photo'] ?? null, 'photo', 1400, false);
[$gallery, $e5] = save_gallery_uploads($_FILES['gallery'] ?? null, GALLERY_MAX);
if ($e1 || $e2 || $e5) {
    delete_upload($logo);
    delete_upload($photo);
    delete_gallery_files($gallery);
    json_out(['ok' => false, 'error' => $e1 ?: ($e2 ?: implode(' ', $e5)), 'refresh_token' => true], 422);
}

// Location: trust the pin the visitor placed, otherwise look the address up ourselves.
if ($d['lat'] === null) {
    $g = geocode('', ['street' => $d['address'], 'city' => $d['city'], 'state' => $d['state'], 'zip' => $d['zip']]);
    if ($g) {
        [$d['lat'], $d['lng']] = $g;
    }
}

$cols = ['name', 'address', 'city', 'state', 'zip', 'lat', 'lng', 'description', 'hours', 'season_start', 'season_end',
    'halloween', 'halloween_notes', 'other_holidays', 'music_station', 'admission', 'donation_url', 'parking', 'accessible',
    'website', 'facebook', 'instagram', 'tiktok', 'youtube', 'x_url', 'other_url', 'video_url', 'remote_falcon_url', 'pulsemesh_url', 'contact_name', 'contact_email'];
$vals = [];
foreach ($cols as $c) {
    $vals[] = $d[$c];
}
$cols = array_merge($cols, ['admin_notes', 'logo', 'photo', 'gallery', 'status', 'source', 'ip_hash', 'created_at', 'updated_at']);
$vals = array_merge($vals, [$areaNote, $logo ?? '', $photo ?? '', json_encode($gallery), 'pending', 'public', ip_hash(), now(), now()]);

try {
    q('INSERT INTO displays (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', $vals);
    $id = (int)db()->lastInsertId();
    set_display_categories($id, $catIds);
} catch (Throwable $ex) {
    error_log('Submission failed: ' . $ex->getMessage());
    delete_upload($logo);
    delete_upload($photo);
    delete_gallery_files($gallery);
    json_out(['ok' => false, 'error' => 'Sorry, something went wrong saving your display. Please try again.'], 500);
}

rate_limit('sub-h:' . ip_hash(), 3, 3600);
rate_limit('sub-d:' . ip_hash(), 6, 86400);
rate_limit('sub-all', 150, 86400);

$notify = setting('notify_email');
if ($notify !== '') {
    send_mail($notify, 'New light display awaiting approval: ' . $d['name'],
        "A new display was submitted to " . setting('site_title') . ":\n\n"
        . $d['name'] . "\n" . $d['address'] . ' ' . $d['city'] . ' ' . $d['state'] . "\n\n"
        . "Review it here:\n" . base_url() . "/admin/edit.php?id=$id\n");
}

json_out(['ok' => true, 'message' => 'Thank you! Your display has been submitted and will appear on the map once it has been approved.']);
