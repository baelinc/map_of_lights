<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $sid = (int)($_POST['id'] ?? 0);

    if ($do === 'heading') {
        set_setting('sponsor_heading', clean_text($_POST['sponsor_heading'] ?? '', 60) ?: 'Proudly sponsored by');
        flash('Heading saved.');
    } elseif ($do === 'delete' && $sid) {
        $s = row('SELECT logo FROM sponsors WHERE id=?', [$sid]);
        if ($s) {
            delete_upload($s['logo']);
            q('DELETE FROM sponsors WHERE id=?', [$sid]);
            flash('Sponsor removed.');
        }
    } elseif ($do === 'add' || $do === 'save') {
        $name = clean_text($_POST['name'] ?? '', 80);
        $text = clean_text($_POST['text'] ?? '', 300);
        $url = clean_url($_POST['url'] ?? '');
        $sort = (int)($_POST['sort'] ?? 0);
        $active = !empty($_POST['active']) ? 1 : 0;
        $err = '';
        if ($name === '') {
            $err = 'The sponsor needs a name.';
        } elseif ($url === false) {
            $err = 'That sponsor website address does not look right.';
        }
        $old = $do === 'save' ? row('SELECT * FROM sponsors WHERE id=?', [$sid]) : null;
        [$logo, $e1] = save_image($_FILES['logo'] ?? null, 'logo', 600, true);
        if ($e1) {
            $err = $e1;
        }
        if ($err) {
            delete_upload($logo);
            flash($err, 'err');
        } elseif ($do === 'add') {
            q('INSERT INTO sponsors (name,text,url,logo,sort,active) VALUES (?,?,?,?,?,?)', [$name, $text, $url, $logo ?? '', $sort ?: ((int)val('SELECT MAX(sort) FROM sponsors') + 1), $active]);
            flash('Sponsor added.');
        } elseif ($old) {
            $keep = $old['logo'];
            if (!empty($_POST['remove_logo']) && !$logo) {
                delete_upload($keep);
                $keep = '';
            }
            if ($logo) {
                delete_upload($keep);
                $keep = $logo;
            }
            q('UPDATE sponsors SET name=?,text=?,url=?,logo=?,sort=?,active=? WHERE id=?', [$name, $text, $url, $keep, $sort, $active, $sid]);
            flash('Sponsor saved.');
        }
    }
    header('Location: sponsors.php');
    exit;
}

$sponsors = rows('SELECT * FROM sponsors ORDER BY sort,id');
admin_head('Sponsors', 'sponsors');
?>
<h1>Page sponsor</h1>
<p class="muted">Sponsors appear in the footer at the bottom of the map page with their logo, a line of text and a link to their site. Use one sponsor (like Christmas on the Hill) or several.</p>

<div class="box form">
  <h2>Section heading</h2>
  <form method="post" style="display:flex;gap:10px;align-items:end">
    <?= csrf_field() ?><input type="hidden" name="do" value="heading">
    <label style="flex:1;margin:0">Text shown above the sponsor(s) <input name="sponsor_heading" maxlength="60" value="<?= e(setting('sponsor_heading')) ?>"></label>
    <button class="btn" type="submit">Save</button>
  </form>
</div>

<?php foreach ($sponsors as $s): ?>
<div class="box form">
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
    <div class="grid2">
      <label>Sponsor name <input name="name" required maxlength="80" value="<?= e($s['name']) ?>"></label>
      <label>Website link <input name="url" maxlength="255" value="<?= e($s['url']) ?>" placeholder="https://christmasonthehill.com"></label>
    </div>
    <label>Text <textarea name="text" rows="2" maxlength="300"><?= e($s['text']) ?></textarea></label>
    <div class="grid2">
      <div>
        <label>Logo <input type="file" name="logo" data-shrink data-max="800" data-png="1" accept="image/png,image/jpeg,image/gif,image/webp"></label>
        <?php if ($s['logo']): ?><div class="img-prev"><img src="<?= e(upload_url($s['logo'], '../')) ?>" alt=""><label class="inline"><input type="checkbox" name="remove_logo" value="1"> Remove logo</label></div><?php endif; ?>
      </div>
      <div class="grid2">
        <label>Order <input type="number" name="sort" value="<?= (int)$s['sort'] ?>"></label>
        <label class="inline" style="align-self:end"><input type="checkbox" name="active" value="1" <?= $s['active'] ? 'checked' : '' ?>> Show on site</label>
      </div>
    </div>
    <p style="display:flex;gap:10px;margin-bottom:0">
      <button class="btn primary" type="submit">Save sponsor</button>
    </p>
  </form>
  <form method="post" data-confirm="Remove this sponsor?" style="margin-top:8px">
    <?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
    <button class="btn ghost sm" type="submit"><i class="fa-regular fa-trash-can"></i> Delete</button>
  </form>
</div>
<?php endforeach; ?>

<div class="box form">
  <h2>Add a sponsor</h2>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="do" value="add"><input type="hidden" name="active" value="1">
    <div class="grid2">
      <label>Sponsor name <input name="name" required maxlength="80"></label>
      <label>Website link <input name="url" maxlength="255" placeholder="https://"></label>
    </div>
    <label>Text <textarea name="text" rows="2" maxlength="300"></textarea></label>
    <label>Logo <input type="file" name="logo" data-shrink data-max="800" data-png="1" accept="image/png,image/jpeg,image/gif,image/webp"></label>
    <p><button class="btn primary" type="submit">Add sponsor</button></p>
  </form>
</div>
<?php admin_foot(); ?>
