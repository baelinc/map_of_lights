<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

/** A rough starting shape for Southwest Louisiana (Calcasieu, Cameron, Beauregard, Allen, Jeff Davis and nearby). Adjust it on the map. */
const SWLA_STARTER = [[31.20, -93.55], [31.20, -92.55], [30.45, -92.30], [29.75, -92.30], [29.55, -93.00], [29.60, -93.85], [30.05, -93.93], [30.55, -93.75], [31.00, -93.70]];

// Data for the county picker (admin only)
if (isset($_GET['data'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, max-age=3600');
    if ($_GET['data'] === 'index') {
        if (!is_file(__DIR__ . '/../includes/counties/index.json')) {
            http_response_code(404);
            exit('[]');
        }
        readfile(__DIR__ . '/../includes/counties/index.json');
    } elseif (preg_match('/^\d{2}$/', (string)($_GET['shape'] ?? '')) && is_file(__DIR__ . '/../includes/counties/shapes/' . $_GET['shape'] . '.json')) {
        readfile(__DIR__ . '/../includes/counties/shapes/' . $_GET['shape'] . '.json');
    } else {
        echo '{}';
    }
    exit;
}

$test = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $pts = [];
    foreach ((array)(json_decode((string)($_POST['poly'] ?? '[]'), true) ?: []) as $p) {
        if (is_array($p) && count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1]) && abs((float)$p[0]) <= 90 && abs((float)$p[1]) <= 180) {
            $pts[] = [round((float)$p[0], 5), round((float)$p[1], 5)];
        }
    }
    $pts = array_slice($pts, 0, 300);
    $known = [];
    foreach (county_index() as $s) {
        foreach ($s['c'] as $c) {
            $known[$c[0]] = true;
        }
    }
    $cnts = [];
    foreach ((array)(json_decode((string)($_POST['counties'] ?? '[]'), true) ?: []) as $f) {
        if (is_string($f) && isset($known[$f])) {
            $cnts[$f] = $f;
        }
    }
    $cnts = array_slice(array_values($cnts), 0, 400);

    if ($do === 'save') {
        $on = !empty($_POST['area_on']);
        if ($on && count($pts) < 3 && !$cnts) {
            flash('To turn the area check on, draw a shape (at least 3 points) or tick at least one county/parish. Nothing was saved.', 'err');
        } else {
            set_setting('area_on', $on ? '1' : '0');
            set_setting('area_name', clean_text($_POST['area_name'] ?? '', 80));
            set_setting('area_poly', json_encode(count($pts) >= 3 ? $pts : []));
            set_setting('area_counties', json_encode($cnts));
            set_setting('area_action', ($_POST['area_action'] ?? '') === 'flag' ? 'flag' : 'block');
            set_setting('area_notice_on', !empty($_POST['area_notice_on']) ? '1' : '0');
            set_setting('area_message', clean_text($_POST['area_message'] ?? '', 600, true));
            flash('Service area saved.');
        }
        header('Location: area.php');
        exit;
    }
    if ($do === 'test') {
        $addr = ['address' => clean_text($_POST['t_address'] ?? '', 160), 'city' => clean_text($_POST['t_city'] ?? '', 80),
            'state' => clean_text($_POST['t_state'] ?? '', 40), 'zip' => clean_text($_POST['t_zip'] ?? '', 12)];
        if (count($pts) < 3 && !$cnts) {
            $test = ['res' => 'none'];
        } else {
            $g = geocode('', ['street' => $addr['address'], 'city' => $addr['city'], 'state' => $addr['state'], 'zip' => $addr['zip']]);
            if ($g) {
                [$st, $cty] = area_point_status((float)$g[0], (float)$g[1], $pts, $cnts);
                $test = ['res' => $st, 'lat' => $g[0], 'lng' => $g[1], 'label' => $g[2] ?? '',
                    'county' => $cty ? (county_label($cty['fips']) ?: $cty['name']) : ''];
            } else {
                $test = ['res' => 'nogeo'];
            }
        }
        $_SESSION['area_draft'] = ['poly' => $pts, 'counties' => $cnts, 'form' => array_intersect_key($_POST, array_flip(['area_on', 'area_name', 'area_action', 'area_notice_on', 'area_message']))];
        $_SESSION['area_test'] = $test + ['addr' => $addr];
        header('Location: area.php?tested=1');
        exit;
    }
}

$draft = !empty($_GET['tested']) ? ($_SESSION['area_draft'] ?? null) : null;
$test = !empty($_GET['tested']) ? ($_SESSION['area_test'] ?? null) : null;
unset($_SESSION['area_draft'], $_SESSION['area_test']);
$f = $draft['form'] ?? null;
$poly = $draft['poly'] ?? area_poly();
$cnts = $draft['counties'] ?? area_counties();
$val = fn(string $k, string $def = '') => $f !== null ? (string)($f[$k] ?? '') : setting($k, $def);
$on = $f !== null ? !empty($f['area_on']) : setting('area_on') === '1';
$noticeOn = $f !== null ? !empty($f['area_notice_on']) : setting('area_notice_on') === '1';
$disp = rows('SELECT id,name,lat,lng,status FROM displays WHERE lat IS NOT NULL AND lng IS NOT NULL AND status IN ("approved","pending")');
$mapData = ['poly' => $poly, 'counties' => $cnts, 'starter' => SWLA_STARTER, 'lat' => (float)setting('map_lat'), 'lng' => (float)setting('map_lng'), 'zoom' => (int)setting('map_zoom') ?: 8,
    'displays' => array_map(fn($d) => ['id' => (int)$d['id'], 'n' => $d['name'], 'lat' => (float)$d['lat'], 'lng' => (float)$d['lng']], $disp),
    'test' => $test && isset($test['lat']) ? ['lat' => $test['lat'], 'lng' => $test['lng'], 'res' => $test['res']] : null];

admin_head('Service area', 'area');
?>
<h1><i class="fa-solid fa-draw-polygon"></i> Service area</h1>
<p class="muted">Only want displays from one part of the world? Tick the counties or parishes you accept, and/or draw an area on the map. When someone adds a display (or moves one to a new address), the site looks the address up and checks whether it falls in one of your counties or inside your shape. If it doesn't, they see your message. You can also show the notice at the top of the form, change the wording any time, or switch all of this off.</p>

<form method="post" id="area-form"><?= csrf_field() ?><input type="hidden" name="do" value="save">
  <input type="hidden" name="poly" id="poly-field" value="<?= e(json_encode($poly)) ?>">
  <input type="hidden" name="counties" id="counties-field" value="<?= e(json_encode($cnts)) ?>">
  <div class="box form">
    <h2>1. Choose counties / parishes <small class="muted">(optional)</small></h2>
    <p class="muted">Pick a state, then tick the counties or parishes you accept. You can choose from several states. An address is accepted if it is in any ticked county <b>or</b> inside the shape you draw below.</p>
    <div class="grid2">
      <label>State <select id="co-state"><option value="">Loading…</option></select></label>
      <label>Find <input id="co-filter" placeholder="Type to filter" autocomplete="off"></label>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin:6px 0">
      <button class="btn sm" type="button" id="co-all">Tick all in this state</button>
      <button class="btn sm ghost" type="button" id="co-none">Untick all in this state</button>
    </div>
    <div id="co-list" style="max-height:220px;overflow:auto;display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:2px 12px;padding:8px;border:1px solid #8884;border-radius:10px"></div>
    <p id="co-chosen" style="margin-top:10px"></p>
  </div>

  <div class="box form">
    <h2>2. Or draw a shape <small class="muted">(optional)</small></h2>
    <p class="muted">Click the map to drop corner points, working your way around the edge. Drag a point to move it. Your ticked counties show as orange outlines. Dots on the map are existing displays; orange dots are displays that would be <b>outside</b> the shape.</p>
    <div id="area-map" data-map="<?= e(json_encode($mapData)) ?>" style="height:460px;border-radius:12px"></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin:10px 0">
      <button class="btn sm" type="button" id="area-undo"><i class="fa-solid fa-rotate-left"></i> Undo last point</button>
      <button class="btn sm" type="button" id="area-clear"><i class="fa-regular fa-trash-can"></i> Clear the shape</button>
      <button class="btn sm ghost" type="button" id="area-starter"><i class="fa-solid fa-wand-magic-sparkles"></i> Start from a Southwest Louisiana shape</button>
    </div>
    <p class="muted" id="area-summary"></p>
  </div>

  <div class="box form">
    <h2>3. Settings and wording</h2>
    <label class="inline"><input type="checkbox" name="area_on" value="1" <?= $on ? 'checked' : '' ?>> <b>Check addresses against the area</b> (needs a drawn shape)</label>
    <label>Name of the area <small class="muted">(used where the message says {area}; leave blank to use the names of the ticked counties)</small> <input name="area_name" maxlength="80" value="<?= e($val('area_name')) ?>" placeholder="Southwest Louisiana"></label>
    <label>If an address is outside the area
      <select name="area_action">
        <option value="block" <?= $val('area_action', 'block') !== 'flag' ? 'selected' : '' ?>>Don't accept it, and show the message</option>
        <option value="flag" <?= $val('area_action', 'block') === 'flag' ? 'selected' : '' ?>>Accept it, but mark it for me to review</option>
      </select></label>
    <label class="inline"><input type="checkbox" name="area_notice_on" value="1" <?= $noticeOn ? 'checked' : '' ?>> Show this notice at the top of the "Add your lights" form (works even without a drawn shape)</label>
    <label>Message <small class="muted">(leave blank for the standard wording; use {area} for the name above)</small>
      <textarea name="area_message" rows="3" maxlength="600" placeholder="<?= e(AREA_DEFAULT_MESSAGE) ?>"><?= e($val('area_message')) ?></textarea></label>
    <p class="muted">Preview: <i><?= e(str_replace('{area}', trim($val('area_name')) ?: 'our service area', trim($val('area_message')) ?: AREA_DEFAULT_MESSAGE)) ?></i></p>
    <button class="btn primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    <p class="muted">To remove the restriction completely: untick both boxes (or clear the shape) and Save.</p>
  </div>

  <div class="box form">
    <h2>4. Try an address</h2>
    <p class="muted">Tests against the counties and shape above (even before you save).</p>
    <div class="grid2">
      <label>Street address <input name="t_address" maxlength="160" value="<?= e($test['addr']['address'] ?? '') ?>"></label>
      <label>City <input name="t_city" maxlength="80" value="<?= e($test['addr']['city'] ?? '') ?>"></label>
      <label>State <input name="t_state" maxlength="40" value="<?= e($test['addr']['state'] ?? '') ?>" placeholder="LA"></label>
      <label>ZIP <input name="t_zip" maxlength="12" value="<?= e($test['addr']['zip'] ?? '') ?>"></label>
    </div>
    <button class="btn" type="submit" name="do" value="test"><i class="fa-solid fa-magnifying-glass-location"></i> Test this address</button>
    <?php if ($test): ?>
      <p style="margin-top:10px"><?php
        if ($test['res'] === 'inside') echo '<span class="st approved">INSIDE</span> This address is inside the area and would be accepted.';
        elseif ($test['res'] === 'outside') echo '<span class="st rejected">OUTSIDE</span> This address is outside the area. The visitor would see your message.';
        elseif ($test['res'] === 'none') echo 'Tick some counties or draw a shape first.';
        elseif ($test['res'] === 'nogeo') echo 'We could not find that address. Try adding the city, state and ZIP, or check the spelling. (A real submission with an address we cannot place is held for your review with a note.)';
        else echo 'The address was found, but we could not tell which county it is in. (A real submission would be held for your review with a note.)';
      ?><?= !empty($test['county']) ? ' <span class="muted">County: <b>' . e($test['county']) . '</b>.</span>' : '' ?><?= isset($test['label']) && $test['label'] ? ' <span class="muted">Found: ' . e($test['label']) . '</span>' : '' ?></p>
    <?php endif; ?>
  </div>
</form>
<?php admin_foot('area.js'); ?>
