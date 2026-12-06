<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
if (!installed()) {
    header('Location: setup.php');
    exit;
}
send_security_headers();

$S = settings_all();
maybe_daily_backup();
$cats = rows('SELECT * FROM categories ORDER BY sort,id');
$sponsors = rows('SELECT * FROM sponsors WHERE active=1 ORDER BY sort,id');
$title = $S['site_title'];
$canonical = base_url() . '/';
// link previews (Facebook, iMessage, etc.): a shared ?d=ID link shows that display's own photo, name and details
$ogTitle = $title;
$ogDesc = $S['tagline'];
$ogImage = base_url() . '/assets/share.jpg';
$ogAlt = $title;
$shareId = (int)($_GET['d'] ?? 0);
if ($shareId > 0 && ($sd = row('SELECT * FROM displays WHERE id=? AND status="approved"', [$shareId]))) {
    $canonical = base_url() . '/?d=' . $shareId;
    $ogTitle = $sd['name'] . ' · ' . $title;
    $bits = [];
    $cl = rows('SELECT c.emoji, c.label FROM categories c JOIN display_categories dc ON dc.category_id=c.id WHERE dc.display_id=? ORDER BY c.sort', [$shareId]);
    if ($cl) {
        $bits[] = implode(', ', array_map(fn($c) => $c['label'], $cl));
    }
    if (trim($sd['address'] . $sd['city']) !== '') {
        $bits[] = trim($sd['address'] . ', ' . $sd['city'], ', ');
    }
    if ($sd['hours'] !== '') {
        $bits[] = $sd['hours'];
    }
    $desc = trim(preg_replace('/\s+/', ' ', (string)$sd['description']));
    $ogDesc = implode(' · ', $bits) . ($desc !== '' ? '. ' . mb_strimwidth($desc, 0, 140, '…') : '');
    $img = $sd['photo'] !== '' ? $sd['photo'] : $sd['logo'];
    if ($img !== '') {
        $ogImage = base_url() . '/uploads/' . rawurlencode($img);
    }
    $ogAlt = $sd['name'];
}
$count = (int)val('SELECT COUNT(*) FROM displays WHERE status="approved"');

$notices = [];
$nowStr = date('Y-m-d H:i');
$preview = 0;
if (isset($_GET['preview_notice']) && admin_logged_in()) {
    $preview = (int)$_GET['preview_notice'];
}
foreach (rows('SELECT * FROM notices ORDER BY id') as $n) {
    $isPrev = $preview && (int)$n['id'] === $preview;
    if (!$isPrev && notice_status($n) !== 'live') {
        continue;
    }
    $url = $n['button_url'] !== '' && preg_match('~^https?://~i', $n['button_url']) ? $n['button_url'] : '';
    $notices[] = [
        'id' => (int)$n['id'], 'v' => substr(md5($n['updated_at']), 0, 8), 'title' => $n['title'], 'message' => $n['message'],
        'emoji' => $n['emoji'], 'style' => $n['style'], 'btn' => $url ? $n['button_text'] : '', 'url' => $url,
        'freq' => $isPrev ? 'always' : $n['frequency'], 'install' => (int)$n['show_install'] === 1,
    ];
}
if ($preview) {
    $notices = array_values(array_filter($notices, function ($n) use ($preview) { return $n['id'] === $preview; }));
}

$boot = [
    'notices' => $notices,
    'area' => area_enforced() ? ['poly' => area_poly(), 'counties' => area_counties() !== [], 'msg' => area_message(), 'flag' => setting('area_action') === 'flag'] : null,
    'lat'   => (float)$S['map_lat'],
    'lng'   => (float)$S['map_lng'],
    'zoom'  => (int)$S['map_zoom'],
    'snow'  => $S['snow_default'] === '1',
    'title' => $title,
    'open'  => $S['allow_submissions'] === '1',
    'csrf'  => csrf_token(),
    'ft'    => make_form_token(),
];
?><!doctype html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($shareId > 0 && isset($sd) && $sd ? $ogTitle : $title . ' · ' . $S['tagline']) ?></title>
<meta name="description" content="<?= e($S['tagline']) ?>. Interactive map of local Christmas light displays with photos, hours, music stations and social links.">
<link rel="canonical" href="<?= e($canonical) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e($title) ?>">
<meta property="og:title" content="<?= e($ogTitle) ?>">
<meta property="og:description" content="<?= e($ogDesc) ?>">
<meta property="og:url" content="<?= e($canonical) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta property="og:image:alt" content="<?= e($ogAlt) ?>">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= e($ogTitle) ?>">
<meta name="twitter:description" content="<?= e($ogDesc) ?>">
<meta name="twitter:image" content="<?= e($ogImage) ?>">
<meta name="theme-color" content="#0a0f24">
<link rel="manifest" href="manifest.php">
<?php $ic = site_icon(); ?>
<link rel="apple-touch-icon" href="<?= $ic ? e(upload_url($ic['i180'])) : 'assets/apple-touch-icon.png' ?>">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?= e(mb_substr($title, 0, 12)) ?>">
<?php if ($ic): ?><link rel="icon" type="image/png" href="<?= e(upload_url($ic['i64'])) ?>"><?php else: ?><link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Ctext y='.9em' font-size='90'%3E🎄%3C/text%3E%3C/svg%3E"><?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Mountains+of+Christmas:wght@700&family=Nunito:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.css">
<link rel="stylesheet" href="<?= e(asset_v('assets/style.css')) ?>">
</head>
<body>
<canvas id="snow" aria-hidden="true"></canvas>

<header class="topbar">
  <div class="bulbs" id="bulbs" aria-hidden="true"></div>
  <div class="topbar-inner">
    <div class="brand">
      <?php if ($S['site_logo'] !== ''): ?><img class="brand-logo" src="<?= e(upload_url($S['site_logo'])) ?>" alt="<?= e($title) ?>"><?php else: ?><span class="brand-star">🎄</span><?php endif; ?>
      <div<?= ($S['site_logo'] !== '' && $S['site_logo_only'] === '1') ? ' class="sr-only"' : '' ?>>
        <h1><?= e($title) ?></h1>
        <p><?= e($S['tagline']) ?></p>
      </div>
    </div>
    <div class="top-actions">
      <div class="countdown" id="countdown" title="Days until Christmas"></div>
      <button class="btn ghost" id="btn-snow" type="button" title="Toggle snow" aria-pressed="false"><i class="fa-regular fa-snowflake"></i><span class="hide-sm"> Snow</span></button>
      <button class="btn ghost" id="btn-theme" type="button" title="Switch map style"><i class="fa-solid fa-circle-half-stroke"></i><span class="hide-sm"> Day/Night</span></button>
      <button class="btn ghost" id="btn-share" type="button" title="Share this site"><i class="fa-solid fa-share-nodes"></i><span class="hide-sm"> Share</span></button>
      <?php if ($boot['open']): ?>
      <button class="btn primary" id="btn-add" type="button"><i class="fa-solid fa-plus"></i> Add your lights</button>
      <?php endif; ?>
    </div>
  </div>
</header>

<?php if (trim($S['announcement']) !== ''): ?>
<div class="announce"><i class="fa-solid fa-bullhorn"></i> <?= e($S['announcement']) ?></div>
<?php endif; ?>

<main class="app">
  <aside class="panel" id="panel">
    <div class="tabs" role="tablist">
      <button class="tab active" id="tab-explore" role="tab" type="button"><i class="fa-solid fa-compass"></i> Explore <span class="pill" id="count-pill"><?= $count ?></span></button>
      <button class="tab" id="tab-tour" role="tab" type="button"><i class="fa-solid fa-route"></i> My Tour <span class="pill" id="tour-pill">0</span></button>
    </div>

    <section id="view-list" class="view">
      <div class="search">
        <i class="fa-solid fa-magnifying-glass"></i>
        <input id="q" type="search" placeholder="Search by name, street or keyword…" autocomplete="off" aria-label="Search displays">
      </div>
      <button type="button" class="btn small filters-btn" id="btn-filters" aria-expanded="false"><i class="fa-solid fa-sliders"></i> Filters</button>
      <div class="filters" id="filters">
      <div class="chips" id="chips">
        <?php foreach ($cats as $c): ?>
        <button type="button" class="chip" data-cat="<?= (int)$c['id'] ?>" style="--c:<?= e($c['color']) ?>"><span><?= e($c['emoji']) ?></span> <?= e($c['label']) ?></button>
        <?php endforeach; ?>
      </div>
      <div class="toggles">
        <button type="button" class="chip tog" id="f-halloween"><span>🎃</span> Also does Halloween</button>
        <button type="button" class="chip tog" id="f-on"><span>🔆</span> Lights on now</button>
        <button type="button" class="chip tog" id="f-free"><span>🎟️</span> Free</button>
      </div>
      </div>
      <div class="listbar">
        <span id="result-count" class="muted"></span>
        <label class="sort">Sort
          <select id="sort">
            <option value="featured">Featured first</option>
            <option value="name">A → Z</option>
            <option value="near">Nearest to me</option>
            <option value="new">Newest</option>
            <option value="loved">Most loved ❤️</option>
          </select>
        </label>
        <button type="button" class="link" id="btn-clear">Clear filters</button>
      </div>
      <div id="list" class="list" aria-live="polite"></div>
      <div id="empty" class="empty" hidden>
        <div class="empty-emoji">🦌</div>
        <p>No displays match those filters yet.</p>
        <button class="btn small" id="btn-clear2" type="button">Clear filters</button>
      </div>
    </section>

    <section id="view-detail" class="view" hidden></section>

    <section id="view-tour" class="view" hidden>
      <div class="tour-head">
        <h2>🛷 My Light Tour</h2>
        <p class="muted">Tap the <i class="fa-regular fa-heart"></i> on any display to add it here. We'll line them up and open the route in Google Maps.</p>
      </div>
      <p class="muted tiny" id="tour-dist" hidden></p>
      <div id="tour-list" class="list"></div>
      <div class="tour-actions" id="tour-actions" hidden>
        <button class="btn small" id="tour-optimize" type="button"><i class="fa-solid fa-wand-magic-sparkles"></i> Best order</button>
        <a class="btn primary small" id="tour-go" target="_blank" rel="noopener"><i class="fa-solid fa-diamond-turn-right"></i> Open route</a>
        <button class="btn ghost small" id="tour-share" type="button"><i class="fa-solid fa-share-nodes"></i> Share tour</button>
        <button class="btn ghost small" id="tour-clear" type="button"><i class="fa-regular fa-trash-can"></i> Clear</button>
      </div>
      <div class="tour-actions" id="tour-more"></div>
      <p class="muted tiny" id="tour-note" hidden>Google Maps takes about 10 stops per link, so longer tours open in parts. Each part starts where the last one ended.</p>
    </section>
  </aside>

  <div class="mapwrap">
    <div id="map" aria-label="Map of holiday light displays"></div>
    <div class="map-fabs">
      <button class="fab" id="btn-locate" type="button" title="Show displays near me" aria-label="Near me"><i class="fa-solid fa-location-crosshairs"></i></button>
      <button class="fab" id="btn-fit" type="button" title="Show all displays" aria-label="Show all"><i class="fa-solid fa-expand"></i></button>
    </div>
    <div class="legend" id="legend" hidden></div>
    <div class="loading" id="loading"><div class="spinner"></div> Hanging the lights…</div>
  </div>
</main>

<footer class="footer">
  <div class="footer-inner">
    <?php if ($sponsors): ?>
    <section class="sponsors" aria-label="Page sponsor">
      <h2><?= e($S['sponsor_heading']) ?></h2>
      <div class="sponsor-list">
        <?php foreach ($sponsors as $sp): ?>
          <?php $url = $sp['url']; ?>
          <div class="sponsor">
            <?php if ($sp['logo'] !== ''): ?>
              <?php if ($url): ?><a href="<?= e($url) ?>" target="_blank" rel="noopener sponsored"><?php endif; ?>
              <img class="sponsor-logo" src="<?= e(upload_url($sp['logo'])) ?>" alt="<?= e($sp['name']) ?> logo" loading="lazy">
              <?php if ($url): ?></a><?php endif; ?>
            <?php endif; ?>
            <div class="sponsor-body">
              <h3><?= e($sp['name']) ?></h3>
              <?php if ($sp['text'] !== ''): ?><p><?= e($sp['text']) ?></p><?php endif; ?>
              <?php if ($url): ?><a class="sponsor-link" href="<?= e($url) ?>" target="_blank" rel="noopener sponsored">Visit <?= e(preg_replace('~^www\.~', '', (string)parse_url($url, PHP_URL_HOST))) ?> <i class="fa-solid fa-arrow-up-right-from-square"></i></a><?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="about">
      <p><?= nl2br(e($S['about_text'])) ?></p>
      <?php if ($boot['open']): ?>
        <p><button class="btn small" type="button" id="btn-add2"><i class="fa-solid fa-plus"></i> Add your display to the map</button></p>
      <?php endif; ?>
      <p><a href="#" id="install-app" hidden><i class="fa-solid fa-mobile-screen-button"></i> Install this as an app on your phone</a></p>
      <p><a href="contact.php" rel="nofollow"><i class="fa-regular fa-comment-dots"></i> Contact us</a></p>
      <p><a href="mylinks.php" rel="nofollow"><i class="fa-regular fa-envelope"></i> Already on the map? Get your private edit link</a></p>
      <p class="muted" style="font-size:.78rem">📊 We count visits to improve this map. No cookies and no personal data are saved, and your IP address is not stored. An approximate city is looked up from it. Browsers that send "Do Not Track" are not counted.</p>
      <?php if (trim($S['footer_text']) !== ''): ?><p class="muted"><?= e($S['footer_text']) ?></p><?php endif; ?>
    </section>
    <p class="fineprint">
      © <?= date('Y') ?> <?= e($title) ?> ·
      Map data © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors ·
      Please enjoy displays respectfully from the street.
    </p>
  </div>
</footer>

<?php if ($boot['open']): ?>
<!-- ================= Submission modal ================= -->
<div class="modal" id="modal" hidden role="dialog" aria-modal="true" aria-labelledby="modal-title">
  <div class="modal-card">
    <button class="modal-x" id="modal-x" type="button" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
    <div id="form-wrap">
      <h2 id="modal-title">🎁 Add your lights to the map</h2>
      <?php if ($S['area_notice_on'] === '1'): ?><div class="area-notice" role="note"><i class="fa-solid fa-location-dot"></i> <span><?= e(area_message()) ?></span></div><?php endif; ?>
      <p class="muted"><?= e($S['submission_notice']) ?> Fields marked <b class="req">*</b> are required.</p>
      <div class="form-error" id="form-error" hidden role="alert"></div>

      <form id="sub-form" enctype="multipart/form-data" novalidate autocomplete="off">
        <input type="hidden" name="_csrf" id="f-csrf">
        <input type="hidden" name="form_token" id="f-token">
        <input type="hidden" name="lat" id="f-lat">
        <input type="hidden" name="lng" id="f-lng">
        <!-- honeypots: invisible to people, irresistible to bots -->
        <div class="hp" aria-hidden="true">
          <label>Fax <input type="text" name="company_fax" tabindex="-1" autocomplete="off"></label>
          <label>Leave empty <input type="text" name="url_confirm" tabindex="-1" autocomplete="off"></label>
        </div>

        <fieldset>
          <legend>1 · About your display</legend>
          <label>Display name <b class="req">*</b>
            <input name="name" maxlength="80" required placeholder="The Johnson Family Lights">
          </label>
          <label>Tell people what to expect <b class="req">*</b>
            <textarea name="description" rows="4" maxlength="1200" placeholder="150,000 lights, 12 dancing trees, Santa's workshop and a mailbox for letters to the North Pole…"></textarea>
          </label>
          <div class="field-label">What kind of display is it? <b class="req">*</b> <small>Pick all that apply</small></div>
          <div class="checks">
            <?php foreach ($cats as $c): ?>
            <label class="check" style="--c:<?= e($c['color']) ?>"><input type="checkbox" name="categories[]" value="<?= (int)$c['id'] ?>"><span><?= e($c['emoji']) ?> <?= e($c['label']) ?></span></label>
            <?php endforeach; ?>
          </div>
          <label>Radio station for the music show <small>(if any, e.g. 88.1 FM)</small>
            <input name="music_station" maxlength="24" placeholder="88.1 FM">
          </label>
          <div class="field-label">Is it just Christmas, or more?</div>
          <div class="checks">
            <label class="check" style="--c:#ff9f1c"><input type="checkbox" name="halloween" value="1" id="f-hal"><span>🎃 We decorate for Halloween too</span></label>
          </div>
          <label id="hal-notes" hidden>Tell us about your Halloween display
            <input name="halloween_notes" maxlength="200" placeholder="Haunted walk-through, 12-foot skeleton, trick-or-treating…">
          </label>
          <label>Other holidays you decorate for <small>(optional)</small>
            <input name="other_holidays" maxlength="120" placeholder="Thanksgiving, 4th of July…">
          </label>
        </fieldset>

        <fieldset>
          <legend>2 · Where to find you</legend>
          <label>Street address <b class="req">*</b>
            <input name="address" id="f-address" maxlength="160" required placeholder="123 Candy Cane Lane">
          </label>
          <div class="grid3">
            <label>City <input name="city" id="f-city" maxlength="60"></label>
            <label>State <input name="state" id="f-state" maxlength="30"></label>
            <label>ZIP <input name="zip" id="f-zip" maxlength="10" inputmode="numeric"></label>
          </div>
          <button class="btn small" type="button" id="btn-geocode"><i class="fa-solid fa-location-dot"></i> Find my address on the map</button>
          <small id="geo-status" class="muted"></small>
          <div class="area-notice" id="area-warn" hidden role="alert"><i class="fa-solid fa-location-dot"></i> <span></span></div>
          <div id="mini-map" hidden></div>
          <small class="muted" id="mini-hint" hidden>Drag the pin to the exact spot if it is a little off.</small>
        </fieldset>

        <fieldset>
          <legend>3 · Visiting info</legend>
          <div class="grid2">
            <label>Lights on <input type="date" name="season_start"></label>
            <label>Lights off <input type="date" name="season_end"></label>
          </div>
          <label>Nightly hours <input name="hours" maxlength="160" placeholder="Nightly 5:30–10 pm · Fri/Sat until 11"></label>
          <label>Admission <input name="admission" maxlength="120" placeholder="Free! Donations go to the food pantry"></label>
          <label>Donation link <small>(optional)</small> <input name="donation_url" maxlength="255" placeholder="https://…"></label>
          <label>Parking / viewing tips <input name="parking" maxlength="160" placeholder="Park along Maple St. Please stay on the sidewalk."></label>
          <div class="checks"><label class="check" style="--c:#4cc9f0"><input type="checkbox" name="accessible" value="1"><span>♿ Wheelchair / stroller friendly</span></label></div>
        </fieldset>

        <fieldset>
          <legend>4 · Logo, photo &amp; links</legend>
          <div class="grid2">
            <label>Logo <small>(PNG or JPG, any size)</small>
              <input type="file" name="logo" data-shrink data-max="800" data-png="1" id="f-logo" accept="image/png,image/jpeg,image/gif,image/webp">
            </label>
            <label>Photo of your display <small>(optional)</small>
              <input type="file" name="photo" data-shrink data-max="1600" accept="image/png,image/jpeg,image/gif,image/webp">
            </label>
          </div>
          <label>More photos <small>(optional, up to 3)</small>
            <input type="file" name="gallery[]" multiple data-shrink data-max="1600" accept="image/png,image/jpeg,image/gif,image/webp">
          </label>
          <label><i class="fa-solid fa-circle-play"></i> Video of your show <small>(optional YouTube / Facebook link)</small> <input name="video_url" maxlength="255" placeholder="https://youtube.com/watch?v=..."></label>
          <img id="logo-preview" class="logo-preview" alt="" hidden>
          <p class="muted" style="margin:10px 0 2px"><i class="fa-solid fa-wand-magic-sparkles"></i> <b>Animated show?</b> Remote Falcon lets visitors request songs from their phone; PulseMesh lets them listen to the music on their phone:</p>
          <div class="grid2">
            <label><i class="fa-solid fa-hand-pointer"></i> Remote Falcon link <input name="remote_falcon_url" maxlength="255" placeholder="https://remotefalcon.com/…"></label>
            <label><i class="fa-solid fa-headphones"></i> PulseMesh link (listen to the music) <input name="pulsemesh_url" maxlength="255" placeholder="https://…"></label>
          </div>
          <label><i class="fa-solid fa-globe"></i> Website <input name="website" maxlength="255" placeholder="https://yourlights.com"></label>
          <div class="grid2">
            <label><i class="fa-brands fa-facebook"></i> Facebook <input name="facebook" maxlength="255" placeholder="facebook.com/yourpage"></label>
            <label><i class="fa-brands fa-instagram"></i> Instagram <input name="instagram" maxlength="255" placeholder="@yourhandle"></label>
            <label><i class="fa-brands fa-tiktok"></i> TikTok <input name="tiktok" maxlength="255" placeholder="@yourhandle"></label>
            <label><i class="fa-brands fa-youtube"></i> YouTube <input name="youtube" maxlength="255" placeholder="@yourchannel"></label>
            <label><i class="fa-brands fa-x-twitter"></i> X / Twitter <input name="x_url" maxlength="255" placeholder="@yourhandle"></label>
            <label><i class="fa-solid fa-link"></i> Other link <input name="other_url" maxlength="255" placeholder="https://…"></label>
          </div>
        </fieldset>

        <fieldset>
          <legend>5 · Contact <small>(private, never shown on the map)</small></legend>
          <div class="grid2">
            <label>Your name <input name="contact_name" maxlength="80" autocomplete="name"></label>
            <label>Email <b class="req">*</b> <input type="email" name="contact_email" maxlength="120" required autocomplete="email"></label>
          </div>
        </fieldset>

        <fieldset>
          <legend>6 · Quick human check</legend>
          <div id="captcha-image" hidden>
            <div class="captcha-row">
              <img id="captcha-img" alt="Captcha letters" width="190" height="60">
              <button type="button" class="btn ghost small" id="captcha-refresh" title="New image"><i class="fa-solid fa-rotate"></i></button>
            </div>
            <label>Type the letters you see <input name="captcha" id="f-captcha" maxlength="8" autocomplete="off" autocapitalize="characters"></label>
          </div>
          <div id="turnstile-box" hidden></div>
        </fieldset>

        <div class="form-actions">
          <button class="btn primary" type="submit" id="sub-btn"><i class="fa-solid fa-paper-plane"></i> Submit for approval</button>
          <button class="btn ghost" type="button" id="sub-cancel">Cancel</button>
        </div>
      </form>
    </div>

    <div id="form-done" hidden class="done">
      <div class="done-emoji">🎅</div>
      <h2>Thank you!</h2>
      <p id="done-msg"></p>
      <button class="btn primary" type="button" id="done-close">Back to the map</button>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (setting('install_fab') === '1'): ?>
<div id="install-fab" class="install-fab" hidden>
  <button type="button" id="install-fab-go" aria-label="Install this as an app"><i class="fa-solid fa-mobile-screen-button"></i><span>Install app</span></button>
  <button type="button" id="install-fab-x" class="x" aria-label="Hide this" title="Hide">&times;</button>
</div>
<?php endif; ?>
<script type="application/json" id="boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://unpkg.com/leaflet.markercluster@1.5.3/dist/leaflet.markercluster.js"></script>
<script src="<?= e(asset_v('assets/imgshrink.js')) ?>"></script>
<script src="<?= e(asset_v('assets/pwa.js')) ?>"></script>
<script src="<?= e(asset_v('assets/share.js')) ?>"></script>
<script src="<?= e(asset_v('assets/app.js')) ?>"></script>
</body>
</html>
