<?php
/**
 * Built-in image captcha (used when Cloudflare Turnstile keys are not set).
 * Draws distorted characters with GD only, no fonts required.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
if (!installed()) {
    http_response_code(404);
    exit;
}
start_session();

if (!rate_limit('captcha:' . ip_hash(), 60, 600)) {
    http_response_code(429);
    exit;
}

$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$code = '';
for ($i = 0; $i < 5; $i++) {
    $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
}
$_SESSION['captcha'] = ['h' => hash_hmac('sha256', $code, secret()), 'exp' => time() + 600, 'tries' => 0];

$W = 190;
$H = 60;
$img = imagecreatetruecolor($W, $H);
$bg = imagecolorallocate($img, 250, 244, 232);
imagefill($img, 0, 0, $bg);

// background noise
for ($i = 0; $i < 7; $i++) {
    $c = imagecolorallocate($img, random_int(150, 220), random_int(150, 220), random_int(150, 220));
    imagesetthickness($img, random_int(1, 2));
    imageline($img, random_int(0, $W), random_int(0, $H), random_int(0, $W), random_int(0, $H), $c);
}
for ($i = 0; $i < 220; $i++) {
    $c = imagecolorallocate($img, random_int(120, 230), random_int(120, 230), random_int(120, 230));
    imagesetpixel($img, random_int(0, $W - 1), random_int(0, $H - 1), $c);
}

$palette = [[178, 34, 34], [22, 101, 52], [30, 64, 150], [120, 53, 15], [88, 28, 135]];
$x = 12;
for ($i = 0; $i < strlen($code); $i++) {
    // draw one glyph small, rotate, scale up
    $gw = 14;
    $gh = 18;
    $g = imagecreatetruecolor($gw, $gh);
    $gbg = imagecolorallocate($g, 250, 244, 232);
    imagefill($g, 0, 0, $gbg);
    $col = $palette[random_int(0, count($palette) - 1)];
    imagestring($g, 5, 2, 1, $code[$i], imagecolorallocate($g, $col[0], $col[1], $col[2]));
    $rot = imagerotate($g, random_int(-22, 22), $gbg);
    $rw = imagesx($rot);
    $rh = imagesy($rot);
    $scale = random_int(26, 32) / 10;
    $dw = (int)($rw * $scale);
    $dh = (int)($rh * $scale);
    $y = random_int(2, max(2, $H - $dh - 2));
    imagecopyresampled($img, $rot, $x, $y, 0, 0, $dw, $dh, $rw, $rh);
    $x += $dw - random_int(0, 4);
    imagedestroy($g);
    imagedestroy($rot);
}

// strike-through lines on top
for ($i = 0; $i < 3; $i++) {
    $c = imagecolorallocate($img, random_int(60, 160), random_int(60, 160), random_int(60, 160));
    imagesetthickness($img, 2);
    imageline($img, 0, random_int(8, $H - 8), $W, random_int(8, $H - 8), $c);
}

header('Content-Type: image/png');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
imagepng($img);
imagedestroy($img);
