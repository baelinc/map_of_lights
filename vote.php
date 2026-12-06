<?php
/**
 * People's Choice voting. One vote per visitor connection per display per season; limits stop ballot stuffing.
 * POST (JSON): {"d": displayId, "a": "vote"|"unvote", "ft": formToken}  with X-CSRF-Token header.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function vote_out(array $a, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($a);
    exit;
}
if (!installed() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    vote_out(['ok' => false], 405);
}
if (setting('voting_on', '1') !== '1') {
    vote_out(['ok' => false, 'msg' => 'Voting is closed right now.'], 403);
}
$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|curl|wget|python|headless|scrapy/i', $ua)) {
    vote_out(['ok' => false], 403);
}
if (!csrf_ok()) {
    vote_out(['ok' => false, 'msg' => 'Please refresh the page and try again.'], 403);
}
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 1024), true);
if (!is_array($in)) {
    vote_out(['ok' => false], 400);
}
$ft = check_form_token((string)($in['ft'] ?? ''));
if ($ft === 'fast') {
    vote_out(['ok' => false, 'msg' => 'Hold on a moment, then try again.'], 429);
}
if ($ft !== 'ok') {
    vote_out(['ok' => false, 'msg' => 'Please refresh the page and try again.'], 403);
}
$id = (int)($in['d'] ?? 0);
$act = ($in['a'] ?? 'vote') === 'unvote' ? 'unvote' : 'vote';
if (!val('SELECT 1 FROM displays WHERE id=? AND status="approved"', [$id])) {
    vote_out(['ok' => false, 'msg' => 'That display is not available.'], 404);
}
$season = season_year();
$voter = ip_hash();
if (!rate_limit('vote:min:' . $voter, 12, 60) || !rate_limit('vote:day:' . $voter, 40, 86400)) {
    vote_out(['ok' => false, 'msg' => 'You are voting very quickly. Please try again later.'], 429);
}
if ($act === 'vote') {
    // at most 15 different displays per connection per day
    $today = (int)val('SELECT COUNT(*) FROM votes WHERE voter=? AND season=? AND created_at>=?', [$voter, $season, date('Y-m-d 00:00:00')]);
    $already = (bool)val('SELECT 1 FROM votes WHERE display_id=? AND season=? AND voter=?', [$id, $season, $voter]);
    if (!$already && $today >= 15) {
        vote_out(['ok' => false, 'msg' => 'You have used all of your votes for today. Come back tomorrow!'], 429);
    }
    q('INSERT OR IGNORE INTO votes (display_id,season,voter,created_at) VALUES (?,?,?,?)', [$id, $season, $voter, now()]);
} else {
    q('DELETE FROM votes WHERE display_id=? AND season=? AND voter=?', [$id, $season, $voter]);
}
vote_out(['ok' => true, 'count' => (int)val('SELECT COUNT(*) FROM votes WHERE display_id=? AND season=?', [$id, $season]), 'voted' => $act === 'vote']);
