<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

$cats = [];
foreach (rows('SELECT dc.display_id, c.label FROM display_categories dc JOIN categories c ON c.id=dc.category_id ORDER BY c.sort') as $r) {
    $cats[$r['display_id']][] = $r['label'];
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="displays-' . date('Y-m-d') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // Excel-friendly UTF-8
$cols = ['id', 'status', 'name', 'address', 'city', 'state', 'zip', 'lat', 'lng', 'types', 'halloween', 'other_holidays', 'music_station',
    'hours', 'season_start', 'season_end', 'admission', 'website', 'facebook', 'instagram', 'tiktok', 'youtube', 'x_url', 'remote_falcon_url', 'pulsemesh_url',
    'contact_name', 'contact_email', 'featured', 'created_at'];
fputcsv($out, $cols);

// Guard against spreadsheet formula injection from public submissions
$safe = static function ($v) {
    $v = (string)$v;
    return ($v !== '' && !is_numeric($v) && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
};
foreach (rows('SELECT * FROM displays ORDER BY id') as $d) {
    $line = [];
    foreach ($cols as $c) {
        $line[] = $c === 'types' ? implode('; ', $cats[$d['id']] ?? []) : $safe($d[$c] ?? '');
    }
    fputcsv($out, $line);
}
fclose($out);
