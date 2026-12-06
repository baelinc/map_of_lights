<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_admin();

function admin_head(string $title, string $active = ''): void
{
    $pending = (int)val('SELECT COUNT(*) FROM displays WHERE status="pending"');
    $edits = (int)val('SELECT COUNT(*) FROM display_edits WHERE status="pending"');
    $unread = (int)val('SELECT COUNT(*) FROM messages WHERE is_read=0');
    // quietly look for a new version at most twice a day (short timeout so a slow GitHub never slows the admin)
    require_once __DIR__ . '/../includes/updater.php';
    $uc = json_decode(setting('update_cache', '{}'), true) ?: [];
    if (is_full_admin() && (time() - (int)($uc['ts'] ?? 0)) > 43200 && (time() - (int)($_SESSION['upd_try'] ?? 0)) > 3600) {
        $_SESSION['upd_try'] = time();
        $uc = upd_latest(true, 3);
    }
    $updateReady = is_full_admin() && !empty($uc['sha']) && setting('installed_sha') !== '' && setting('installed_sha') !== $uc['sha'];
    $nav = [
        'dash'       => ['index.php',      'fa-gauge-high',      'Dashboard'],
        'renewals'   => ['renewals.php',   'fa-rotate',          'Yearly renewal'],
        'messages'   => ['messages.php',   'fa-envelope',        'Messages'],
        'edits'      => ['edits.php',      'fa-pen-to-square',   'Change requests'],
        'edit'       => ['edit.php',       'fa-plus',            'Add display'],
        'voting'     => ['voting.php',     'fa-trophy',          "People's Choice"],
        'analytics'  => ['analytics.php',  'fa-chart-line',      'Analytics'],
        'facebook'   => ['facebook.php',   'fa-brands fa-facebook', 'Facebook'],
        'area'       => ['area.php',       'fa-draw-polygon',    'Service area'],
        'notices'    => ['notices.php',    'fa-bell',            'Pop-up notices'],
        'categories' => ['categories.php', 'fa-tags',            'Display types'],
        'sponsors'   => ['sponsors.php',   'fa-handshake',       'Sponsors'],
        'backups'    => ['backups.php',    'fa-life-ring',       'Backups'],
        'updates'    => ['updates.php',    'fa-cloud-arrow-down', 'Updates'],
        'settings'   => ['settings.php',   'fa-gear',            'Settings'],
    ];
    if (!is_full_admin()) {
        unset($nav['updates']);
    }
    $nav['security'] = ['security.php', 'fa-shield-halved', is_full_admin() ? 'Security & users' : 'My security'];
    if (!is_full_admin()) {
        $nav = array_filter($nav, fn($k) => in_array(basename($k[0]), MOD_PAGES, true));
    }
    ?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<?php if ($ic = site_icon()): ?><link rel="icon" type="image/png" href="../<?= e(upload_url($ic['i64'])) ?>"><?php endif; ?>
<title><?= e($title) ?> · Admin</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;700;800&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="../<?= e(asset_v('assets/admin.css')) ?>">
</head><body>
<div class="shell">
  <nav class="side">
    <div class="logo">🎄 <?= e(setting('site_title')) ?></div>
    <?php foreach ($nav as $k => [$href, $icon, $label]): ?>
      <a class="nav <?= $active === $k ? 'active' : '' ?>" href="<?= $href ?>"><i class="<?= strpos($icon, 'fa-brands') === 0 ? '' : 'fa-solid ' ?><?= $icon ?>"></i> <?= $label ?>
        <?php if ($k === 'dash' && $pending): ?><span class="badge-n"><?= $pending ?></span><?php endif; ?>
        <?php if ($k === 'edits' && $edits): ?><span class="badge-n"><?= $edits ?></span><?php endif; ?>
        <?php if ($k === 'updates' && $updateReady): ?><span class="badge-n">new</span><?php endif; ?>
        <?php if ($k === 'messages' && $unread): ?><span class="badge-n"><?= $unread ?></span><?php endif; ?></a>
    <?php endforeach; ?>
    <a class="nav" href="../" target="_blank"><i class="fa-solid fa-map"></i> View site</a>
    <div class="spacer"></div>
    <form method="post" action="logout.php"><?= csrf_field() ?><button class="btn ghost" style="width:100%" type="submit"><i class="fa-solid fa-right-from-bracket"></i> Log out</button></form>
  </nav>
  <main class="main">
    <?php if (setting('maintenance_on') === '1'): ?><div class="flash err"><i class="fa-solid fa-screwdriver-wrench"></i> Maintenance mode is ON: visitors cannot see the site. <a href="settings.php">Turn it off</a></div><?php endif; ?>
    <?php if ($f = flash()): ?><div class="flash <?= $f[1] === 'err' ? 'err' : 'ok' ?>"><?= e($f[0]) ?></div><?php endif; ?>
<?php
}

function admin_foot(string $script = ''): void
{
    ?>
  </main>
</div>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="../<?= e(asset_v('assets/imgshrink.js')) ?>"></script>
<script src="../<?= e(asset_v('assets/admin.js')) ?>"></script>
<?php foreach (array_filter(explode(',', $script)) as $s): ?><script src="../<?= e(asset_v('assets/' . $s)) ?>"></script>
<?php endforeach; ?>
</body></html>
<?php
}

function status_badge(string $s): string
{
    return '<span class="st ' . e($s) . '">' . e(ucfirst($s)) . '</span>';
}

function back_to(string $default = 'index.php'): void
{
    $to = (string)($_POST['back'] ?? '');
    // only allow relative admin pages
    if (!preg_match('~^[a-z_]+\.php(\?[A-Za-z0-9_=&%.-]*)?$~', $to)) {
        $to = $default;
    }
    header('Location: ' . $to);
    exit;
}

/** Approve a display: make sure it has coordinates, publish it and (optionally) email the submitter. */
function do_approve(int $id): array
{
    $d = row('SELECT * FROM displays WHERE id=?', [$id]);
    if (!$d) {
        return [false, 'Display not found.'];
    }
    if ($d['lat'] === null || $d['lng'] === null) {
        $g = geocode('', ['street' => $d['address'], 'city' => $d['city'], 'state' => $d['state'], 'zip' => $d['zip']]);
        if (!$g) {
            return [false, 'Could not find that address automatically. Please drop the pin on the map, then approve.'];
        }
        q('UPDATE displays SET lat=?, lng=? WHERE id=?', [$g[0], $g[1], $id]);
    }
    q('UPDATE displays SET status="approved", approved_at=?, updated_at=?, reject_reason="" WHERE id=?', [now(), now(), $id]);
    if ($d['status'] !== 'approved' && setting('email_submitters') === '1' && $d['contact_email'] !== '') {
        issue_edit_link($id, 'approved'); // emails the approval note plus the owner's private edit link
    }
    $msg = '"' . $d['name'] . '" is now live on the map.';
    if ($d['status'] !== 'approved' && setting('fb_on') === '1' && fb_ready()) {
        [$fbOk, $fbMsg] = fb_post_display($id); // a Facebook problem never blocks the approval
        $msg .= $fbOk ? ' ' . $fbMsg : ' (The Facebook post did not go through: ' . rtrim($fbMsg, '. ') . '. You can retry from the display\'s edit page.)';
    }
    return [true, $msg];
}

function do_delete(int $id): void
{
    $d = row('SELECT logo,photo,gallery FROM displays WHERE id=?', [$id]);
    if ($d) {
        foreach (rows('SELECT payload FROM display_edits WHERE display_id=?', [$id]) as $e) {
            $pl = json_decode($e['payload'], true) ?: [];
            delete_upload($pl['new_logo'] ?? '');
            delete_upload($pl['new_photo'] ?? '');
            delete_gallery_files(gallery_list($pl['new_gallery'] ?? []));
        }
        delete_upload($d['logo']);
        delete_upload($d['photo']);
        delete_gallery_files(gallery_list($d['gallery']));
        q('DELETE FROM displays WHERE id=?', [$id]);
    }
}

function status_badge_custom(string $label, string $cls): string
{
    return '<span class="st ' . e($cls) . '">' . e($label) . '</span>';
}


/**
 * Creates a fresh private edit link for a display (any older link stops working) and emails it to the contact
 * address on file. Returns [url, mailed]. The raw token is never stored; only its hash is.
 */
function issue_edit_link(int $id, string $context = 'resend', bool $regen = true): array
{
    $d = row('SELECT * FROM displays WHERE id=?', [$id]);
    if (!$d) {
        return ['', false];
    }
    $url = edit_link_url($id, $regen);
    $mailed = false;
    if ($d['contact_email'] !== '') {
        $hi = 'Hi' . ($d['contact_name'] ? ' ' . $d['contact_name'] : '') . ",\n\n";
        $intro = $context === 'approved'
            ? "Great news: \"" . $d['name'] . "\" has been approved and is now live on the " . setting('site_title') . ":\n" . base_url() . "/?d=$id\n\n"
            : "Here is your private link to update your \"" . $d['name'] . "\" listing on the " . setting('site_title') . ".\n\n";
        $body = $hi . $intro
            . "You can change your details, hours, photos, logo and links any time using your private edit link:\n$url\n\n"
            . "Changes are reviewed by our team before they appear on the map. Please keep this link private, because anyone with it can propose changes to your listing. "
            . "If you lose it or it gets shared, just ask us for a new one.\n\nThank you for sharing the holiday cheer!\n";
        $mailed = send_mail($d['contact_email'], $context === 'approved' ? 'Your lights are on the map! (+ your private edit link)' : 'Your private link to edit your light display', $body);
    }
    return [$url, $mailed];
}
