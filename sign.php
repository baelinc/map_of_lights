<?php
/** Printable yard sign for one approved display: big QR code that opens its page on the map. */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
if (!installed()) {
    header('Location: setup.php');
    exit;
}
$id = (int)($_GET['d'] ?? 0);
$d = row('SELECT * FROM displays WHERE id=? AND status="approved"', [$id]);
if (!$d) {
    http_response_code(404);
    exit('That display is not on the map yet.');
}
$title = setting('site_title');
$url = base_url() . '/?d=' . $id . '&utm_source=sign';
$host = preg_replace('~^https?://~', '', base_url());
$sp = row('SELECT * FROM sponsors WHERE active=1 ORDER BY sort,id LIMIT 1');
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Yard sign · <?= e($d['name']) ?></title>
<link rel="stylesheet" href="<?= e(asset_v('assets/sign.css')) ?>">
</head><body>
<div class="bar no-print">
  <button id="print" type="button">🖨️ Print this sign</button>
  <a href="./?d=<?= $id ?>">← Back</a>
  <span>Tip: print on regular paper at 100% size, then put it in a clear page protector or laminate it for the weather. Print in "black &amp; white" to save ink.</span>
</div>
<main class="sheet">
  <div class="topline">🎄 <?= e($title) ?> 🎄</div>
  <h1>Find our lights on the map!</h1>
  <p class="who"><?= e($d['name']) ?></p>
  <div class="qrbox"><div id="qr" data-url="<?= e($url) ?>" aria-label="QR code"></div></div>
  <p class="scan">📱 Point your phone camera here to see our hours, music station, and more!</p>
  <p class="addr">…and discover every other light display near you at<br><b><?= e($host) ?></b></p>
  <?php if ($d['logo'] !== ''): ?><img class="logo" src="uploads/<?= e(rawurlencode($d['logo'])) ?>" alt=""><?php endif; ?>
  <?php if ($sp): ?><div class="spons">Map of Lights is brought to you by <b><?= e($sp['name']) ?></b></div><?php endif; ?>
</main>
<script src="assets/qrcode.js"></script>
<script src="<?= e(asset_v('assets/sign.js')) ?>"></script>
</body></html>
