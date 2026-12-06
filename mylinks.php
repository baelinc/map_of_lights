<?php
/**
 * "Lost your edit link?" Owners enter the email they listed with; we email ONE message containing a fresh private
 * edit link for every approved display with that contact email. The page always gives the same answer, so it can't
 * be used to discover which emails are on file.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
if (!installed()) {
    header('Location: setup.php');
    exit;
}
start_session();
$title = setting('site_title');
$error = '';
$done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (!empty($_POST['company_fax']) || !empty($_POST['url_confirm'])) {
        $done = true; // honeypot: pretend success
    } elseif (!rate_limit('mylinks:ip:' . ip_hash(), 6, 3600)) {
        $error = 'Too many requests from your network. Please try again in a while.';
    } elseif (check_form_token((string)($_POST['form_token'] ?? '')) !== 'ok') {
        $error = 'Please wait a few seconds and press the button again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        $okCaptcha = true;
        if (turnstile_enabled()) {
            $okCaptcha = turnstile_verify((string)($_POST['cf-turnstile-response'] ?? ''));
        } else {
            $cap = $_SESSION['captcha'] ?? null;
            unset($_SESSION['captcha']);
            $given = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['captcha'] ?? '')));
            $okCaptcha = $cap && $cap['exp'] >= time() && $given !== '' && hash_equals($cap['h'], hash_hmac('sha256', $given, secret()));
        }
        if (!$okCaptcha) {
            $error = turnstile_enabled() ? 'Please complete the human check and try again.' : 'The letters did not match. Please try again with the new picture.';
        } else {
            $done = true;
            // at most 3 emails per address per day, so nobody can keep resetting someone else's links
            if (rate_limit('mylinks:mail:' . hash('sha256', $email), 3, 86400)) {
                $list = rows('SELECT id,name,contact_name FROM displays WHERE LOWER(contact_email)=? AND status IN ("approved","hidden") ORDER BY name', [$email]);
                if ($list) {
                    $lines = '';
                    foreach ($list as $d) {
                        $lines .= "• " . $d['name'] . "\n  " . edit_link_url((int)$d['id'], false) . "\n\n";
                    }
                    $n = count($list);
                    $body = "Hi" . ($list[0]['contact_name'] ? ' ' . $list[0]['contact_name'] : '') . ",\n\n"
                        . "Someone (hopefully you) asked for the private edit " . ($n > 1 ? "links" : "link") . " for your " . ($n > 1 ? "displays" : "display") . " on the $title:\n\n"
                        . $lines
                        . "Use a link to update your details, hours, photos, logo and links. Changes are reviewed by our team before they appear on the map. "
                        . "Please keep these links private. \n\n"
                        . "If you did not ask for this, you can ignore this email.\n";
                    send_mail($email, 'Your private edit ' . ($n > 1 ? 'links' : 'link') . ' for ' . $title, $body);
                }
            }
        }
    }
}
$ftoken = make_form_token();
$ts = turnstile_enabled();
?><!doctype html>
<html lang="en" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Get your edit link · <?= e($title) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Mountains+of+Christmas:wght@700&family=Nunito:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="<?= e(asset_v('assets/style.css')) ?>">
<?php if ($ts): ?><script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script><?php endif; ?>
</head><body>
<header class="topbar"><div class="topbar-inner"><div class="brand"><span class="brand-star">🎄</span><div><h1><?= e($title) ?></h1><p>Update your listing</p></div></div></div></header>
<div class="modal static"><div class="modal-card">
<?php if ($done): ?>
  <div class="done"><div class="done-emoji">📬</div><h2>Check your email</h2>
  <p class="muted">If that address is listed on any display, we just sent one email with a private edit link for each of them. It can take a few minutes, and it may land in spam.</p>
  <p><a class="btn small" href="./">Back to the map</a></p></div>
<?php else: ?>
  <h2>Get your private edit link</h2>
  <p class="muted">Enter the contact email you used when you added your display. We will email you one message with a private link for every display that uses that address.</p>
  <?php if ($error): ?><div class="form-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="mylinks.php" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="form_token" value="<?= e($ftoken) ?>">
    <div style="position:absolute;left:-9999px" aria-hidden="true"><input name="company_fax" tabindex="-1" autocomplete="off"><input name="url_confirm" tabindex="-1" autocomplete="off"></div>
    <label>Your email <input type="email" name="email" required maxlength="120" autocomplete="email" autofocus></label>
    <?php if ($ts): ?>
      <div class="cf-turnstile" data-sitekey="<?= e(setting('turnstile_site')) ?>" data-theme="dark"></div>
    <?php else: ?>
      <div class="captcha-row"><img src="captcha.php?r=<?= time() ?>" alt="Captcha letters" width="190" height="60"></div>
      <label>Type the letters you see <input name="captcha" maxlength="8" autocomplete="off" autocapitalize="characters" required></label>
    <?php endif; ?>
    <p><button class="btn" type="submit"><i class="fa-regular fa-envelope"></i> Email me my links</button> <a class="btn ghost" href="./">Cancel</a></p>
  </form>
<?php endif; ?>
</div></div></body></html>
