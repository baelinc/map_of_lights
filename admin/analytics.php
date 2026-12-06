<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'reset' && ($_POST['confirm'] ?? '') === 'RESET') {
        q('DELETE FROM analytics_events');
        flash('All analytics data was deleted.');
    } else {
        flash('To delete the data, type RESET in the box.', 'err');
    }
    header('Location: analytics.php');
    exit;
}

$range = (int)($_GET['days'] ?? 30);
if (!in_array($range, [7, 30, 90, 365], true)) {
    $range = 30;
}
$today = gmdate('Y-m-d', time() - 6 * 3600);
$from = gmdate('Y-m-d', time() - 6 * 3600 - ($range - 1) * 86400);

$tot = fn(string $type) => (int)val('SELECT COUNT(*) FROM analytics_events WHERE day>=? AND type=?', [$from, $type]);
$visitorDays = (int)val('SELECT COUNT(*) FROM (SELECT DISTINCT day, visitor FROM analytics_events WHERE day>=? AND type="view")', [$from]);
$views = $tot('view');
$opens = $tot('open');
$dir = $tot('directions');
$links = $tot('website') + $tot('social') + $tot('donate') + $tot('video') + $tot('interactive');
$tour = $tot('tour_add');
$calls = $tot('call');
$todayVisitors = (int)val('SELECT COUNT(DISTINCT visitor) FROM analytics_events WHERE day=? AND type="view"', [$today]);

// daily series
$byDay = [];
foreach (rows('SELECT day, COUNT(DISTINCT visitor) v, SUM(type="view") pv FROM analytics_events WHERE day>=? GROUP BY day', [$from]) as $r) {
    $byDay[$r['day']] = [(int)$r['v'], (int)$r['pv']];
}
$series = [];
for ($i = $range - 1; $i >= 0; $i--) {
    $d = gmdate('Y-m-d', time() - 6 * 3600 - $i * 86400);
    $series[] = [$d, $byDay[$d][0] ?? 0, $byDay[$d][1] ?? 0];
}
$max = max(1, ...array_column($series, 1));

$topDisplays = rows('SELECT d.id, d.name,
        SUM(e.type="open") opens, SUM(e.type="directions") dirs, SUM(e.type IN ("website","social","donate","video","interactive")) links,
        SUM(e.type="tour_add") tours, SUM(e.type="share") shares
    FROM analytics_events e JOIN displays d ON d.id=e.display_id
    WHERE e.day>=? AND e.display_id>0 GROUP BY d.id ORDER BY opens DESC, dirs DESC LIMIT 25', [$from]);
$sources = rows('SELECT src, COUNT(DISTINCT day||visitor) n FROM analytics_events WHERE day>=? AND type="view" GROUP BY src ORDER BY n DESC LIMIT 12', [$from]);
$devices = rows('SELECT device, COUNT(DISTINCT day||visitor) n FROM analytics_events WHERE day>=? AND type="view" GROUP BY device', [$from]);
$devTotal = max(1, array_sum(array_column($devices, 'n')));
$subs = (int)val('SELECT COUNT(*) FROM displays WHERE created_at>=?', [$from]);
$newV = (int)val('SELECT COUNT(*) FROM (SELECT day, visitor FROM analytics_events WHERE day>=? AND type="view" GROUP BY day, visitor HAVING MAX(is_return)=0)', [$from]);
$retV = (int)val('SELECT COUNT(*) FROM (SELECT day, visitor FROM analytics_events WHERE day>=? AND type="view" GROUP BY day, visitor HAVING MAX(is_return)=1)', [$from]);
$geoSql = fn(string $col, string $extra = '') => rows("SELECT $col AS k, COUNT(DISTINCT day||visitor) n FROM analytics_events WHERE day>=? AND type='view' AND country<>'' $extra GROUP BY $col ORDER BY n DESC LIMIT 12", [$from]);
$countries = $geoSql('country');
$states = $geoSql('region', "AND region<>''");
$counties = rows("SELECT county||', '||region AS k, COUNT(DISTINCT day||visitor) n FROM analytics_events WHERE day>=? AND type='view' AND county<>'' GROUP BY county, region ORDER BY n DESC LIMIT 12", [$from]);
$cities = rows("SELECT city||', '||region AS k, COUNT(DISTINCT day||visitor) n FROM analytics_events WHERE day>=? AND type='view' AND city<>'' GROUP BY city, region ORDER BY n DESC LIMIT 15", [$from]);
$unknownLoc = (int)val("SELECT COUNT(DISTINCT day||visitor) FROM analytics_events WHERE day>=? AND type='view' AND country=''", [$from]);
$bars = function (array $list, string $color) {
    if (!$list) { echo '<p class="muted">No data yet.</p>'; return; }
    $m = max(1, (int)$list[0]['n']);
    foreach ($list as $r) {
        echo '<div style="margin:8px 0"><div style="display:flex;justify-content:space-between;gap:10px"><span>' . e($r['k']) . '</span><b>' . (int)$r['n'] . '</b></div>'
           . '<svg width="100%" height="8"><rect width="100%" height="8" rx="4" fill="#232d57"/><rect width="' . round($r['n'] / $m * 100) . '%" height="8" rx="4" fill="' . $color . '"/></svg></div>';
    }
};
$srcMax = max(1, ...array_map('intval', array_column($sources, 'n') ?: [1]));
$total = (int)val('SELECT COUNT(*) FROM analytics_events');

admin_head('Analytics', 'analytics');
?>
<h1><i class="fa-solid fa-chart-line"></i> Analytics</h1>
<p class="muted">Privacy-friendly: no cookies, no IP addresses and no personal data are stored. Visitors who send "Do Not Track", search-engine bots, and you while signed in are not counted. Unique visitors are counted per day, so someone who comes back on another day counts again.
<?php if (setting('analytics_on', '1') !== '1'): ?><b style="color:var(--gold)"> Collection is currently turned OFF in Settings.</b><?php endif; ?></p>

<p>
<?php foreach ([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last year'] as $d => $l): ?>
  <a class="btn sm <?= $range === $d ? '' : 'ghost' ?>" href="?days=<?= $d ?>"><?= $l ?></a>
<?php endforeach; ?>
</p>

<div class="stats">
  <div class="stat"><b><?= number_format($visitorDays) ?></b>Visitors</div>
  <div class="stat"><b><?= $retV + $newV ? round($retV / ($retV + $newV) * 100) : 0 ?>%</b>Returning visitors</div>
  <div class="stat"><b><?= number_format($views) ?></b>Page views</div>
  <div class="stat"><b><?= number_format($opens) ?></b>Displays opened</div>
  <div class="stat ok"><b><?= number_format($dir) ?></b>Directions taps</div>
  <div class="stat"><b><?= number_format($links) ?></b>Website / social clicks</div>
  <div class="stat"><b><?= number_format($tour) ?></b>Added to My Tour</div>
  <div class="stat"><b><?= number_format($subs) ?></b>Displays submitted</div>
  <div class="stat"><b><?= number_format($todayVisitors) ?></b>Visitors today</div>
</div>

<div class="panel-box">
  <h3>Visitors per day</h3>
  <?php
  $W = 900; $H = 180; $n = count($series); $bw = $W / $n;
  ?>
  <svg viewBox="0 0 <?= $W ?> <?= $H + 26 ?>" width="100%" role="img" aria-label="Visitors per day">
    <?php foreach ($series as $i => [$d, $v, $pv]):
        $h = $pv / $max * $H; $hv = $v / $max * $H; $x = $i * $bw; ?>
      <rect x="<?= round($x + 1, 1) ?>" y="<?= round($H - $h, 1) ?>" width="<?= round(max(1, $bw - 2), 1) ?>" height="<?= round($h, 1) ?>" fill="#3b4a86"><title><?= e($d) ?>: <?= $pv ?> page views, <?= $v ?> visitors</title></rect>
      <rect x="<?= round($x + 1, 1) ?>" y="<?= round($H - $hv, 1) ?>" width="<?= round(max(1, $bw - 2), 1) ?>" height="<?= round($hv, 1) ?>" fill="#ffd166"><title><?= e($d) ?>: <?= $v ?> visitors</title></rect>
    <?php endforeach; ?>
    <line x1="0" y1="<?= $H ?>" x2="<?= $W ?>" y2="<?= $H ?>" stroke="#56628f"/>
    <text x="0" y="<?= $H + 18 ?>" fill="#9fb0c8" font-size="13"><?= e($series[0][0]) ?></text>
    <text x="<?= $W ?>" y="<?= $H + 18 ?>" fill="#9fb0c8" font-size="13" text-anchor="end"><?= e($series[$n - 1][0]) ?></text>
    <text x="<?= $W ?>" y="12" fill="#9fb0c8" font-size="13" text-anchor="end">peak <?= $max ?> views/day</text>
  </svg>
  <small class="muted"><span style="color:#ffd166">■</span> visitors &nbsp; <span style="color:#6f7fc4">■</span> page views</small>
</div>

<div class="panel-box">
  <h3>Most popular displays</h3>
  <?php if (!$topDisplays): ?><p class="muted">Nothing yet. Once visitors start opening displays they will show up here.</p><?php else: ?>
  <div class="table-wrap"><table class="tbl">
    <tr><th>Display</th><th>Opened</th><th>Directions</th><th>Website/social</th><th>My Tour</th><th>Shared</th></tr>
    <?php foreach ($topDisplays as $t): ?>
      <tr><td><a href="edit.php?id=<?= (int)$t['id'] ?>"><?= e($t['name']) ?></a></td><td><?= (int)$t['opens'] ?></td><td><?= (int)$t['dirs'] ?></td><td><?= (int)$t['links'] ?></td><td><?= (int)$t['tours'] ?></td><td><?= (int)$t['shares'] ?></td></tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>
</div>

<div class="grid2" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px">
  <div class="panel-box">
    <h3>Where visitors come from</h3>
    <?php if (!$sources): ?><p class="muted">No data yet.</p><?php endif; ?>
    <?php foreach ($sources as $s): ?>
      <div style="margin:8px 0"><div style="display:flex;justify-content:space-between"><span><?= e($s['src']) ?></span><b><?= (int)$s['n'] ?></b></div>
      <svg width="100%" height="8"><rect width="100%" height="8" rx="4" fill="#232d57"/><rect width="<?= round($s['n'] / $srcMax * 100) ?>%" height="8" rx="4" fill="#ff8a80"/></svg></div>
    <?php endforeach; ?>
    <small class="muted">"direct" = typed the address, used a bookmark, or scanned the QR code without a tag. Links ending in <code>?utm_source=facebook</code> are counted as that source.</small>
  </div>
  <div class="panel-box">
    <h3>Phones vs. computers</h3>
    <?php foreach ($devices as $dv): $pct = round($dv['n'] / $devTotal * 100); ?>
      <div style="margin:8px 0"><div style="display:flex;justify-content:space-between"><span><?= $dv['device'] === 'mobile' ? '📱 Phone / tablet' : '💻 Computer' ?></span><b><?= $pct ?>%</b></div>
      <svg width="100%" height="8"><rect width="100%" height="8" rx="4" fill="#232d57"/><rect width="<?= $pct ?>%" height="8" rx="4" fill="#7ee787"/></svg></div>
    <?php endforeach; ?>
    <?php if (!$devices): ?><p class="muted">No data yet.</p><?php endif; ?>
    <small class="muted"><?= number_format($calls) ?> tap(s) on a phone number in this period.</small>
  </div>
</div>

<div class="panel-box">
  <h3>New vs. returning visitors</h3>
  <?php $nv = max(1, $newV + $retV); ?>
  <div style="display:flex;justify-content:space-between"><span>🆕 First visit from that browser</span><b><?= $newV ?> (<?= round($newV / $nv * 100) ?>%)</b></div>
  <svg width="100%" height="10"><rect width="100%" height="10" rx="5" fill="#232d57"/><rect width="<?= round($newV / $nv * 100) ?>%" height="10" rx="5" fill="#38bdf8"/></svg>
  <div style="display:flex;justify-content:space-between;margin-top:10px"><span>🔁 Came back on a later day</span><b><?= $retV ?> (<?= round($retV / $nv * 100) ?>%)</b></div>
  <svg width="100%" height="10"><rect width="100%" height="10" rx="5" fill="#232d57"/><rect width="<?= round($retV / $nv * 100) ?>%" height="10" rx="5" fill="#c084fc"/></svg>
  <small class="muted">A browser counts as "returning" when it visited on an earlier day. Clearing browser data, private windows, or switching phones makes someone look new again, and the starting point is when this feature was installed.</small>
</div>

<div class="panel-box">
  <h3>Where visitors are</h3>
  <p class="muted">Approximate, from the visitor's internet connection. Phone carriers and VPNs often show a nearby city or the wrong one, so use this as a guide, not an exact count.<?= $unknownLoc ? ' ' . number_format($unknownLoc) . ' visitor(s) have no location (lookup off, failed, or before this feature).' : '' ?></p>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:22px">
    <div><h4>Cities</h4><?php $bars($cities, '#ffd166'); ?></div>
    <div><h4>Parish / County</h4><?php $bars($counties, '#7ee787'); ?></div>
    <div><h4>State</h4><?php $bars($states, '#38bdf8'); ?></div>
    <div><h4>Country</h4><?php $bars($countries, '#ff8a80'); ?></div>
  </div>
</div>

<div class="panel-box">
  <h3>Delete all analytics data</h3>
  <p class="muted"><?= number_format($total) ?> events stored (older than about 14 months are removed automatically).</p>
  <form method="post" data-confirm="Delete ALL analytics data? This cannot be undone.">
    <?= csrf_field() ?><input type="hidden" name="do" value="reset">
    <input name="confirm" placeholder="Type RESET" style="max-width:160px"> <button class="btn sm danger" type="submit">Delete data</button>
  </form>
</div>
<?php admin_foot(); ?>
