<?php
/**
 * Privacy-friendly analytics endpoint. Stores no cookies, no IP addresses and no personal data.
 * "visitor" is a one-way hash that changes every day, so it can only count unique visitors per day.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
http_response_code(204);
if (!installed() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    exit;
}
if (setting('analytics_on', '1') !== '1') {
    exit;
}
$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|curl|wget|python|headless|monitor|lighthouse/i', $ua)) {
    exit;
}
// never count the site owner/admins while they are signed in
if (!empty($_COOKIE[session_name()])) {
    start_session();
    if (!empty($_SESSION['admin_id'])) {
        exit;
    }
    session_write_close();
}
$raw = file_get_contents('php://input', false, null, 0, 2048);
$in = json_decode((string)$raw, true);
if (!is_array($in)) {
    exit;
}
$allowed = ['view', 'open', 'directions', 'website', 'social', 'call', 'share', 'tour_add', 'donate', 'video', 'interactive'];
$type = (string)($in['t'] ?? '');
if (!in_array($type, $allowed, true)) {
    exit;
}
if (!rate_limit('track:' . ip_hash(), 400, 3600)) {
    exit;
}
$did = (int)($in['d'] ?? 0);
if ($did > 0 && !val('SELECT 1 FROM displays WHERE id=? AND status="approved"', [$did])) {
    $did = 0;
}
// where the visitor came from: ?utm_source= wins, otherwise the referring site's host name only
$src = strtolower(trim((string)($in['s'] ?? '')));
$src = preg_replace('/[^a-z0-9._\- ]/', '', $src);
$src = substr((string)$src, 0, 40);
if ($src === '') {
    $src = 'direct';
}
$host = strtolower((string)parse_url(base_url(), PHP_URL_HOST));
if ($src === $host || $src === 'www.' . $host) {
    $src = 'direct';
}
$src = preg_replace('/^(www|m|l|lm|mobile)\./', '', $src);
if (preg_match('/(^|\.)(facebook|fb)\.com$|^fb\.me$|^lm\.facebook\.com$/', $src)) {
    $src = 'facebook';
}
$device = preg_match('/Mobi|Android|iPhone|iPad/i', $ua) ? 'mobile' : 'desktop';
$day = gmdate('Y-m-d', time() - 6 * 3600); // roughly Central time
$visitor = substr(hash_hmac('sha256', client_ip() . '|' . $ua . '|' . $day, secret()), 0, 16);
// location: reuse what we already worked out for this visitor today, otherwise look it up
$g = row('SELECT country,region,city,county FROM analytics_events WHERE day=? AND visitor=? AND country<>"" LIMIT 1', [$day, $visitor]);
$geo = $g ? [$g['country'], $g['region'], $g['city'], $g['county']] : visitor_geo();
$ret = !empty($in['r']) ? 1 : 0;
q('INSERT INTO analytics_events (day,type,display_id,visitor,src,device,country,region,city,county,is_return) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
    [$day, $type, $did, $visitor, $src, $device, $geo[0], $geo[1], $geo[2], $geo[3], $ret]);
// keep about 14 months
if (random_int(1, 200) === 1) {
    q('DELETE FROM analytics_events WHERE day < ?', [gmdate('Y-m-d', time() - 430 * 86400)]);
}
