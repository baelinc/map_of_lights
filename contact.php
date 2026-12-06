<?php
/**
 * Public "contact us" form. Visitors never see the owner's email address; the message is stored in the admin
 * (Messages) and emailed to the notification address with Reply-To set to the sender.
 */
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
send_security_headers();
header('Cache-Control: no-store');
if (!installed()) {
    header('Location: setup.php');
    exit;
}
start_session();
$title = setting('site_title');
$topics = ['General question', 'Problem with the website', 'Question about my display listing', 'Sponsorship / partnership', 'Something else'];
$error = '';
$done = false;
$v = ['name' => '', 'email' => '', 'topic' => $topics[0], 'message' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $v['name'] = clean_text($_POST['name'] ?? '', 80);
    $v['email'] = strtolower(clean_text($_POST['email'] ?? '', 120));
    $v['topic'] = in_array($_POST['topic'] ?? '', $topics, true) ? (string)$_POST['topic'] : $topics[0];
    $v['message'] = clean_text($_POST['message'] ?? '', 3000, true);

    if (!empty($_POST['company_fax']) || !empty($_POST['url_confirm'])) {
        $done = true; // honeypot tripped: pretend it worked, send nothing
    } elseif (!rate_limit('contact:ip:' . ip_hash(), 4, 3600) || !rate_limit('contact:ipday:' . ip_hash(), 10, 86400)) {
        $error = 'You have sent several messages already. Please try again later.';
    } elseif (check_form_token((string)($_POST['form_token'] ?? '')) !== 'ok') {
        $error = 'That was too fast, or the page expired. Please wait a few seconds and press Send again.';
    } elseif ($v['name'] === '' || !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter your name and a valid email address so we can reply.';
    } elseif (mb_strlen($v['message']) < 10) {
        $error = 'Please write a short message (at least a sentence).';
    } elseif (preg_match_all('~https?://|www\.|\[url~i', $v['message']) > 2) {
        $error = 'Please remove some of the links from your message.';
    } elseif (preg_match('/\b(viagra|casino|crypto|bitcoin|forex|seo services|backlinks?|escort|porn|betting|cbd|guest post)\b/i', $v['message'] . ' ' . $v['name'])) {
        $error = 'Your message looks like spam. If this is a mistake, please try rewording it.';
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
        } elseif (val('SELECT 1 FROM messages WHERE body=? AND email=? AND created_at>?', [$v['message'], $v['email'], gmdate('Y-m-d H:i:s', time() - 86400)])) {
            $done = true; // exact duplicate in the last day: already received
        } else {
            $to = setting('notify_email');
            $mailed = false;
            if ($to !== '') {
                $mailed = send_mail($to, '[' . $title . '] ' . $v['topic'] . ' from ' . $v['name'],
                    "New message from the contact form on $title\n\nName: {$v['name']}\nEmail: {$v['email']}\nTopic: {$v['topic']}\n\n{$v['message']}\n\n"
                    . "(Just hit Reply to answer. It also appears under Messages in your admin.)\n", $v['email']);
            }
            q('INSERT INTO messages (name,email,topic,body,ip_hash,emailed,created_at) VALUES (?,?,?,?,?,?,?)',
                [$v['name'], $v['email'], $v['topic'], $v['message'], ip_hash(), $mailed ? 1 : 0, now()]);
            $done = true;
        }
    }
}
$ftoken = make_form_token();
$ts = turnstile_enabled();
?><!doctype html>
<html lang="en" data-theme="dark"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Contact us · <?= e($title) ?></title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Mountains+of+Christmas:wght@700&family=Nunito:wght@400;600;700;800&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="<?= e(asset_v('assets/style.css')) ?>">
<?php if ($ts): ?><script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script><?php endif; ?>
</head><body>
<header class="topbar"><div class="topbar-inner"><div class="brand"><span class="brand-star">🎄</span><div><h1><?= e($title) ?></h1><p>Contact us</p></div></div></div></header>
<div class="modal static"><div class="modal-card">
<?php if ($done): ?>
  <div class="done"><div class="done-emoji">💌</div><h2>Message sent!</h2>
  <p class="muted">Thank you for reaching out. We will reply to the email address you gave as soon as we can.</p>
  <p><a class="btn small" href="./">Back to the map</a></p></div>
<?php else: ?>
  <h2>Contact us</h2>
  <p class="muted">Questions, problems, or ideas? Send us a message and we will reply by email.</p>
  <?php if ($error): ?><div class="form-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="contact.php" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="form_token" value="<?= e($ftoken) ?>">
    <div style="position:absolute;left:-9999px" aria-hidden="true"><input name="company_fax" tabindex="-1" autocomplete="off"><input name="url_confirm" tabindex="-1" autocomplete="off"></div>
    <label>Your name <input name="name" required maxlength="80" value="<?= e($v['name']) ?>" autocomplete="name"></label>
    <label>Your email <input type="email" name="email" required maxlength="120" value="<?= e($v['email']) ?>" autocomplete="email"></label>
    <label>What is this about?
      <select name="topic"><?php foreach ($topics as $t): ?><option <?= $v['topic'] === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
    <label>Message <textarea name="message" rows="6" required minlength="10" maxlength="3000"><?= e($v['message']) ?></textarea></label>
    <?php if ($ts): ?>
      <div class="cf-turnstile" data-sitekey="<?= e(setting('turnstile_site')) ?>" data-theme="dark"></div>
    <?php else: ?>
      <div class="captcha-row"><img src="captcha.php?r=<?= time() ?>" alt="Captcha letters" width="190" height="60"></div>
      <label>Type the letters you see <input name="captcha" maxlength="8" autocomplete="off" autocapitalize="characters" required></label>
    <?php endif; ?>
    <p><button class="btn" type="submit"><i class="fa-regular fa-paper-plane"></i> Send message</button> <a class="btn ghost" href="./">Cancel</a></p>
  </form>
<?php endif; ?>
</div></div></body></html>
