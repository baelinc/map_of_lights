<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
$ic = installed() ? site_icon() : null;
$title = installed() ? setting('site_title') : 'Map of Lights';
echo json_encode([
    'name' => $title,
    'short_name' => trim(mb_substr($title, 0, 12)),
    'description' => 'Find local Christmas light displays near you.',
    'start_url' => './?utm_source=app',
    'scope' => './',
    'display' => 'standalone',
    'orientation' => 'portrait',
    'background_color' => '#0a0f24',
    'theme_color' => '#0a0f24',
    'icons' => $ic ? [
        ['src' => upload_url($ic['i192']), 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => upload_url($ic['i512']), 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => upload_url($ic['m512']), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ] : [
        ['src' => 'assets/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => 'assets/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => 'assets/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
