<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

/** Applies an approved change request to the live display. */
function apply_edit(array $edit): void
{
    $pl = json_decode($edit['payload'], true) ?: [];
    $id = (int)$edit['display_id'];
    $disp = row('SELECT * FROM displays WHERE id=?', [$id]);
    if (!$disp) {
        return;
    }
    $sets = [];
    $vals = [];
    foreach (array_keys(EDIT_FIELDS) as $k) {
        if (array_key_exists($k, $pl)) {
            $sets[] = "$k=?";
            $vals[] = $pl[$k];
        }
    }
    // images
    $logo = $disp['logo'];
    $photo = $disp['photo'];
    if (!empty($pl['new_logo'])) { delete_upload($logo); $logo = $pl['new_logo']; }
    elseif (!empty($pl['remove_logo'])) { delete_upload($logo); $logo = ''; }
    if (!empty($pl['new_photo'])) { delete_upload($photo); $photo = $pl['new_photo']; }
    elseif (!empty($pl['remove_photo'])) { delete_upload($photo); $photo = ''; }
    $sets[] = 'logo=?'; $vals[] = $logo;
    $sets[] = 'photo=?'; $vals[] = $photo;
    // extra photos: keep what's there, drop the ones the owner removed, add the new ones (max GALLERY_MAX)
    $gal = gallery_list($disp['gallery']);
    $rm = gallery_list($pl['remove_gallery'] ?? []);
    $gone = array_intersect($gal, $rm);
    $gal = array_values(array_diff($gal, $rm));
    delete_gallery_files($gone);
    foreach (gallery_list($pl['new_gallery'] ?? []) as $nf) {
        if (count($gal) < GALLERY_MAX) { $gal[] = $nf; } else { delete_upload($nf); }
    }
    $sets[] = 'gallery=?'; $vals[] = json_encode($gal);
    $sets[] = 'updated_at=?'; $vals[] = now();
    $vals[] = $id;
    q('UPDATE displays SET ' . implode(',', $sets) . ' WHERE id=?', $vals);
    if (isset($pl['cats']) && is_array($pl['cats'])) {
        set_display_categories($id, array_map('intval', $pl['cats']));
    }
}

function discard_edit_images(array $edit): void
{
    $pl = json_decode($edit['payload'], true) ?: [];
    delete_upload($pl['new_logo'] ?? '');
    delete_upload($pl['new_photo'] ?? '');
    delete_gallery_files(gallery_list($pl['new_gallery'] ?? []));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $eid = (int)($_POST['id'] ?? 0);
    $do = (string)($_POST['do'] ?? '');
    $edit = row('SELECT * FROM display_edits WHERE id=? AND status="pending"', [$eid]);
    if (!$edit) {
        flash('That request was already handled.', 'err');
        header('Location: edits.php');
        exit;
    }
    $disp = row('SELECT * FROM displays WHERE id=?', [$edit['display_id']]);
    $pl = json_decode($edit['payload'], true) ?: [];
    if ($do === 'approve') {
        if (($pl['lat'] ?? null) === null && !empty($pl['addr_changed'])) {
            flash('The new address could not be placed on the map. Open the display, set the pin, then approve again. (Or reject this request.)', 'err');
            header('Location: edits.php?id=' . $eid);
            exit;
        }
        apply_edit($edit);
        q('UPDATE display_edits SET status="approved", reviewed_at=? WHERE id=?', [now(), $eid]);
        $to = (string)($pl['contact_email'] ?? $disp['contact_email'] ?? '');
        if ($to !== '' && setting('email_submitters') === '1') {
            send_mail($to, 'Your changes are live', "Hi,\n\nThe changes you sent for \"" . ($pl['name'] ?? $disp['name']) . "\" were approved and are now on the " . setting('site_title') . ":\n" . base_url() . "/?d=" . (int)$edit['display_id'] . "\n\nThank you!\n");
        }
        flash('Changes approved and published.');
    } elseif ($do === 'reject') {
        $note = clean_text($_POST['note'] ?? '', 300);
        discard_edit_images($edit);
        q('UPDATE display_edits SET status="rejected", note=?, reviewed_at=? WHERE id=?', [$note, now(), $eid]);
        $to = (string)($disp['contact_email'] ?? '');
        if (!empty($_POST['notify']) && $to !== '') {
            send_mail($to, 'About your requested changes', "Hi,\n\nWe weren't able to apply the changes you sent for \"" . $disp['name'] . "\"." . ($note ? "\n\nNote from our team: $note" : '') . "\n\nYour current listing is unchanged. You can send updated changes using your edit link.\n");
        }
        flash('Change request rejected. The live listing was not changed.');
    }
    header('Location: edits.php');
    exit;
}

$viewId = (int)($_GET['id'] ?? 0);
$view = $viewId ? row('SELECT * FROM display_edits WHERE id=?', [$viewId]) : null;

admin_head('Change requests', 'edits');
if ($view):
    $disp = row('SELECT * FROM displays WHERE id=?', [$view['display_id']]);
    $pl = json_decode($view['payload'], true) ?: [];
    $catLabels = array_column(rows('SELECT id,label FROM categories'), 'label', 'id');
    $oldCats = array_map('intval', array_column(rows('SELECT category_id FROM display_categories WHERE display_id=?', [$view['display_id']]), 'category_id'));
    $newCats = array_map('intval', $pl['cats'] ?? $oldCats);
    $fmt = function ($k, $val) {
        if (in_array($k, ['halloween', 'accessible'], true)) {
            return $val ? 'Yes' : 'No';
        }
        return ($val === null || $val === '') ? '(empty)' : (string)$val;
    };
    $changes = [];
    foreach (EDIT_FIELDS as $k => $label) {
        if (array_key_exists($k, $pl) && (string)$pl[$k] !== (string)($disp[$k] ?? '')) {
            if (in_array($k, ['lat', 'lng'], true) && abs((float)$pl[$k] - (float)$disp[$k]) < 0.000002) {
                continue;
            }
            $changes[$label] = [$fmt($k, $disp[$k] ?? ''), $fmt($k, $pl[$k])];
        }
    }
    $nm = function (array $ids) use ($catLabels) { return implode(', ', array_map(function ($i) use ($catLabels) { return $catLabels[$i] ?? '?'; }, $ids)) ?: '(none)'; };
    if (array_diff($oldCats, $newCats) || array_diff($newCats, $oldCats)) {
        $changes['Display types'] = [$nm($oldCats), $nm($newCats)];
    }
    $logoChange = !empty($pl['new_logo']) || !empty($pl['remove_logo']);
    $photoChange = !empty($pl['new_photo']) || !empty($pl['remove_photo']);
    $galNew = gallery_list($pl['new_gallery'] ?? []);
    $galRm = array_intersect(gallery_list($disp['gallery'] ?? '[]'), gallery_list($pl['remove_gallery'] ?? []));
    $galChange = $galNew || $galRm;
?>
<h1>Review changes</h1>
<p class="muted">For <b><?= e($disp['name'] ?? '?') ?></b> · sent <?= e($view['created_at']) ?> · <?= status_badge($view['status'] === 'approved' ? 'approved' : ($view['status'] === 'rejected' ? 'rejected' : 'pending')) ?>
  · <a href="edit.php?id=<?= (int)$view['display_id'] ?>">Open the full listing</a></p>

<div class="box">
  <?php if (!$changes && !$logoChange && !$photoChange && !$galChange): ?>
    <p class="muted">No differences from the live listing.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Field</th><th>Now (live)</th><th>Proposed</th></tr></thead>
    <tbody>
    <?php foreach ($changes as $label => [$old, $new]): ?>
      <tr><td><b><?= e($label) ?></b></td><td class="muted"><?= nl2br(e($old)) ?></td><td style="color:#7bed9f"><?= nl2br(e($new)) ?></td></tr>
    <?php endforeach; ?>
    <?php if ($logoChange): ?><tr><td><b>Logo</b></td>
      <td><?= $disp['logo'] ? '<img src="' . e(upload_url($disp['logo'], '../')) . '" style="max-height:60px;border-radius:8px">' : '<span class="muted">(none)</span>' ?></td>
      <td><?= !empty($pl['new_logo']) ? '<img src="' . e(upload_url($pl['new_logo'], '../')) . '" style="max-height:60px;border-radius:8px">' : '<span style="color:#ff8b94">Remove logo</span>' ?></td></tr><?php endif; ?>
    <?php if ($photoChange): ?><tr><td><b>Photo</b></td>
      <td><?= $disp['photo'] ? '<img src="' . e(upload_url($disp['photo'], '../')) . '" style="max-height:80px;border-radius:8px">' : '<span class="muted">(none)</span>' ?></td>
      <td><?= !empty($pl['new_photo']) ? '<img src="' . e(upload_url($pl['new_photo'], '../')) . '" style="max-height:80px;border-radius:8px">' : '<span style="color:#ff8b94">Remove photo</span>' ?></td></tr><?php endif; ?>
    <?php if ($galChange): ?><tr><td><b>Extra photos</b></td>
      <td><?php foreach (gallery_list($disp['gallery'] ?? '[]') as $g): ?><img src="<?= e(upload_url($g, '../')) ?>" style="max-height:60px;border-radius:8px;margin:2px;<?= in_array($g, $galRm, true) ? 'opacity:.35;outline:2px solid #ff8b94' : '' ?>"><?php endforeach; ?><?= gallery_list($disp['gallery'] ?? '[]') ? '' : '<span class="muted">(none)</span>' ?></td>
      <td><?php foreach ($galNew as $g): ?><img src="<?= e(upload_url($g, '../')) ?>" style="max-height:60px;border-radius:8px;margin:2px"><?php endforeach; ?><?= $galNew ? '' : '' ?><?= $galRm ? '<div style="color:#ff8b94">Remove ' . count($galRm) . ' (faded at left)</div>' : '' ?></td></tr><?php endif; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php if ($view['status'] === 'pending'): ?>
<div class="box form">
  <div style="display:flex;gap:14px;flex-wrap:wrap;align-items:flex-start">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$view['id'] ?>"><input type="hidden" name="do" value="approve">
      <button class="btn ok" type="submit"><i class="fa-solid fa-check"></i> Approve &amp; publish</button></form>
    <form method="post" style="flex:1;min-width:260px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$view['id'] ?>"><input type="hidden" name="do" value="reject">
      <label style="margin-top:0">Reason if rejecting <small>(optional)</small> <input name="note" maxlength="300"></label>
      <label class="inline"><input type="checkbox" name="notify" value="1"> Email the owner</label><br>
      <button class="btn danger" type="submit" style="margin-top:8px"><i class="fa-solid fa-xmark"></i> Reject</button></form>
  </div>
</div>
<?php endif; ?>
<p><a href="edits.php">← All change requests</a></p>

<?php else:
    $pend = rows('SELECT e.*, d.name FROM display_edits e JOIN displays d ON d.id=e.display_id WHERE e.status="pending" ORDER BY e.id DESC');
    $done = rows('SELECT e.*, d.name FROM display_edits e JOIN displays d ON d.id=e.display_id WHERE e.status<>"pending" ORDER BY e.id DESC LIMIT 15');
?>
<h1>Change requests</h1>
<p class="muted">Owners update their listings through their private edit link. Nothing goes live until you approve it here. To give an owner their link, open the display and use <b>Email edit link</b>.</p>
<div class="box">
  <h2>Waiting for review (<?= count($pend) ?>)</h2>
  <?php if (!$pend): ?><p class="muted">Nothing waiting. 🎉</p><?php else: ?>
  <table><thead><tr><th>Display</th><th>Sent</th><th></th></tr></thead><tbody>
  <?php foreach ($pend as $r): ?>
    <tr><td><b><?= e($r['name']) ?></b></td><td><small><?= e(date('M j, g:ia', strtotime($r['created_at']))) ?></small></td>
    <td><a class="btn sm primary" href="?id=<?= (int)$r['id'] ?>">Review</a></td></tr>
  <?php endforeach; ?></tbody></table>
  <?php endif; ?>
</div>
<?php if ($done): ?>
<div class="box"><h2>Recently handled</h2>
  <table><tbody>
  <?php foreach ($done as $r): ?>
    <tr><td><?= e($r['name']) ?></td><td><?= status_badge($r['status']) ?></td><td><small><?= e(date('M j, g:ia', strtotime((string)$r['reviewed_at']))) ?></small></td><td><a href="?id=<?= (int)$r['id'] ?>">View</a></td></tr>
  <?php endforeach; ?></tbody></table>
</div>
<?php endif; ?>
<?php endif; ?>
<?php admin_foot(); ?>
