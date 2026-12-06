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
$p = [];
foreach (['address' => 'street', 'city' => 'city', 'state' => 'state', 'zip' => 'zip'] as $in => $k) {
    $p[$k] = clean_text($_GET[$in] ?? '', 160);
}
$g = ($p['street'] !== '') ? geocode('', $p) : null;
if (!$g) {
    json_out(['ok' => false, 'error' => 'not found']);
}
json_out(['ok' => true, 'lat' => $g[0], 'lng' => $g[1], 'label' => $g[2], 'approx' => $g[3]]);
