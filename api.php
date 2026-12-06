<?php
/** Public read-only JSON feed of approved displays. No private data (emails, notes) is ever exposed here. */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
if (!installed()) {
    json_out(['error' => 'not installed'], 503);
}
header('X-Content-Type-Options: nosniff');

$cats = rows('SELECT id,slug,label,emoji,color FROM categories ORDER BY sort,id');
$map = [];
foreach (rows('SELECT dc.display_id, dc.category_id FROM display_categories dc JOIN displays d ON d.id=dc.display_id WHERE d.status="approved"') as $r) {
    $map[$r['display_id']][] = (int)$r['category_id'];
}

$voteCount = [];
foreach (rows('SELECT display_id, COUNT(*) n FROM votes WHERE season=? GROUP BY display_id', [season_year()]) as $vr) {
    $voteCount[(int)$vr['display_id']] = (int)$vr['n'];
}
$out = [];
foreach (rows('SELECT * FROM displays WHERE status="approved" AND lat IS NOT NULL AND lng IS NOT NULL ORDER BY featured DESC, name COLLATE NOCASE') as $d) {
    $id = (int)$d['id'];
    $out[] = [
        'id'          => $id,
        'name'        => $d['name'],
        'address'     => $d['address'],
        'city'        => $d['city'],
        'state'       => $d['state'],
        'zip'         => $d['zip'],
        'lat'         => (float)$d['lat'],
        'lng'         => (float)$d['lng'],
        'description' => $d['description'],
        'hours'       => $d['hours'],
        'start'       => $d['season_start'],
        'end'         => $d['season_end'],
        'halloween'   => (int)$d['halloween'] === 1,
        'hnotes'      => $d['halloween_notes'],
        'other'       => $d['other_holidays'],
        'station'     => $d['music_station'],
        'admission'   => $d['admission'],
        'donate'      => $d['donation_url'],
        'parking'     => $d['parking'],
        'accessible'  => (int)$d['accessible'] === 1,
        'logo'        => upload_url($d['logo']),
        'photo'       => upload_url($d['photo']),
        'gallery'     => array_map(fn($g) => upload_url($g), gallery_list($d['gallery'] ?? '[]')),
        'video'       => $d['video_url'] ?? '',
        'rf'          => $d['remote_falcon_url'] ?? '',
        'pm'          => $d['pulsemesh_url'] ?? '',
        'links'       => array_filter([
            'website'   => $d['website'],
            'facebook'  => $d['facebook'],
            'instagram' => $d['instagram'],
            'tiktok'    => $d['tiktok'],
            'youtube'   => $d['youtube'],
            'x'         => $d['x_url'],
            'other'     => $d['other_url'],
        ]),
        'featured'    => (int)$d['featured'] === 1,
        'cats'        => $map[$id] ?? [],
        'votes'       => $voteCount[$id] ?? 0,
    ];
}

$sponsors = [];
foreach (rows('SELECT * FROM sponsors WHERE active=1 ORDER BY sort,id') as $s) {
    $sponsors[] = ['name' => $s['name'], 'text' => $s['text'], 'url' => $s['url'], 'logo' => upload_url($s['logo'])];
}

header('Cache-Control: no-cache, must-revalidate'); // approved changes must show up immediately
echo json_encode([
    'categories' => $cats,
    'displays'   => $out,
    'sponsors'   => $sponsors,
    'voting'     => setting('voting_on', '1') === '1',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
