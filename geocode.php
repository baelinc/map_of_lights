<?php
/** Address lookup used by the "Find my address" buttons (runs on the server, so it works from any browser). */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
if (!installed()) {
    json_out(['ok' => false], 503);
}
if (!rate_limit('geo:' . ip_hash(), 30, 600)) {
    json_out(['ok' => false, 'error' => 'Too many lookups. Please wait a few minutes.'], 429);
}
// Pin check for the add-a-display form: is this spot inside the service area?
if (isset($_GET['check'])) {
    $la = $_GET['lat'] ?? '';
    $ln = $_GET['lng'] ?? '';
    if (!is_numeric($la) || !is_numeric($ln) || !area_enforced()) {
        json_out(['ok' => true, 'status' => 'inside']);
    }
    [$st] = area_point_status((float)$la, (float)$ln);
    json_out(['ok' => true, 'status' => $st]);
}
$p = [];
foreach (['address' => 'street', 'city' => 'city', 'state' => 'state', 'zip' => 'zip'] as $in => $k) {
    $p[$k] = clean_text($_GET[$in] ?? '', 160);
}
$g = ($p['street'] !== '') ? geocode('', $p) : null;
if (!$g) {
    json_out(['ok' => false, 'error' => 'not found']);
}
json_out(['ok' => true, 'lat' => $g[0], 'lng' => $g[1], 'label' => $g[2], 'approx' => $g[3]]);
