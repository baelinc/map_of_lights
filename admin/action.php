<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}
csrf_check();
$id = (int)($_POST['id'] ?? 0);
$do = (string)($_POST['do'] ?? '');
$d = row('SELECT * FROM displays WHERE id=?', [$id]);
if (!$d) {
    flash('That display no longer exists.', 'err');
    back_to();
}

switch ($do) {
    case 'approve':
        [$ok, $msg] = do_approve($id);
        flash($msg, $ok ? 'ok' : 'err');
        if (!$ok) {
            header('Location: edit.php?id=' . $id);
            exit;
        }
        break;
    case 'fb_post':
        if (!is_full_admin()) {
            flash('Only a full admin can post to Facebook.', 'err');
            break;
        }
        [$fbOk, $fbMsg] = fb_post_display($id, true);
        flash($fbMsg, $fbOk ? 'ok' : 'err');
        if (!empty($_POST['back'])) {
            back_to();
        }
        header('Location: edit.php?id=' . $id);
        exit;
    case 'reject':
        $reason = clean_text($_POST['reason'] ?? '', 300);
        q('UPDATE displays SET status="rejected", reject_reason=?, updated_at=? WHERE id=?', [$reason, now(), $id]);
        flash('Rejected "' . $d['name'] . '".');
        break;
    case 'hide':
        q('UPDATE displays SET status="hidden", updated_at=? WHERE id=?', [now(), $id]);
        flash('"' . $d['name'] . '" is hidden from the map.');
        break;
    case 'unhide':
        q('UPDATE displays SET status="approved", updated_at=? WHERE id=?', [now(), $id]);
        flash('"' . $d['name'] . '" is back on the map.');
        break;
    case 'feature':
    case 'unfeature':
        q('UPDATE displays SET featured=?, updated_at=? WHERE id=?', [$do === 'feature' ? 1 : 0, now(), $id]);
        flash($do === 'feature' ? 'Featured "' . $d['name'] . '".' : 'Removed featured status.');
        break;
    case 'send_link':
        $fromList = !empty($_POST['back']);
        if ($d['contact_email'] === '' || !in_array($d['status'], ['approved', 'hidden'], true)) {
            flash($d['contact_email'] === '' ? 'There is no contact email on file for this display. Add one first.' : 'Links can only be sent for approved or hidden displays.', 'err');
            $fromList ? back_to() : header('Location: edit.php?id=' . $id);
            exit;
        }
        $regen = ($_POST['mode'] ?? 'new') !== 'same';
        $hadLink = current_edit_link_url($id) !== null;
        [$url, $mailed] = issue_edit_link($id, 'resend', $regen);
        $kind = ($regen || !$hadLink) ? 'A NEW private edit link' : 'The SAME private edit link';
        flash(($mailed ? "$kind was emailed to " . $d['contact_email'] . '. ' : "$kind is ready but the email could not be sent (check Settings > Send emails from). ")
            . (($regen || !$hadLink) ? 'Any older link no longer works. ' : 'Their existing link still works. ') . 'Direct link: ' . $url, $mailed ? 'ok' : 'err');
        if ($fromList) {
            back_to();
        }
        header('Location: edit.php?id=' . $id);
        exit;
    case 'make_link':
        $url = new_edit_link_url($id);
        flash('A new edit link was created (nothing was emailed). Any older link no longer works. It is shown on this page.');
        header('Location: edit.php?id=' . $id);
        exit;
    case 'revoke_link':
        q('UPDATE displays SET edit_token_hash="", edit_token_enc="", edit_token_at="" WHERE id=?', [$id]);
        flash('The owner\'s edit link has been turned off.');
        header('Location: edit.php?id=' . $id);
        exit;
    case 'delete':
        if (!is_full_admin()) {
            flash('Only a full admin can permanently delete a display. Use Hide or Reject instead.', 'err');
            break;
        }
        do_delete($id);
        flash('Deleted "' . $d['name'] . '" permanently.');
        break;
    default:
        flash('Unknown action.', 'err');
}
back_to();
