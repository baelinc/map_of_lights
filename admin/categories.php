<?php
declare(strict_types=1);
require __DIR__ . '/_layout.php';

function color_ok($c): string
{
    return preg_match('/^#[0-9a-fA-F]{6}$/', (string)$c) ? strtolower((string)$c) : '#ffd166';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    $cid = (int)($_POST['id'] ?? 0);
    $label = clean_text($_POST['label'] ?? '', 40);
    $emoji = mb_substr(clean_text($_POST['emoji'] ?? '', 8), 0, 4) ?: '🎄';
    $color = color_ok($_POST['color'] ?? '');
    $sort = (int)($_POST['sort'] ?? 0);

    if ($do === 'add') {
        if ($label === '') {
            flash('Please enter a name for the new type.', 'err');
        } else {
            $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $label), '-')) ?: 'type';
            $base = $slug;
            for ($i = 2; val('SELECT 1 FROM categories WHERE slug=?', [$slug]); $i++) {
                $slug = $base . '-' . $i;
            }
            q('INSERT INTO categories (slug,label,emoji,color,sort) VALUES (?,?,?,?,?)', [$slug, $label, $emoji, $color, $sort ?: ((int)val('SELECT MAX(sort) FROM categories') + 1)]);
            flash('Added "' . $label . '".');
        }
    } elseif ($do === 'save' && $cid) {
        if ($label === '') {
            flash('A type needs a name.', 'err');
        } else {
            q('UPDATE categories SET label=?, emoji=?, color=?, sort=? WHERE id=?', [$label, $emoji, $color, $sort, $cid]);
            flash('Saved.');
        }
    } elseif ($do === 'delete' && $cid) {
        $n = (int)val('SELECT COUNT(*) FROM display_categories WHERE category_id=?', [$cid]);
        q('DELETE FROM categories WHERE id=?', [$cid]);
        flash("Deleted. It was removed from $n display(s).");
    }
    header('Location: categories.php');
    exit;
}

$cats = rows('SELECT c.*, (SELECT COUNT(*) FROM display_categories dc WHERE dc.category_id=c.id) AS n FROM categories c ORDER BY sort,id');
admin_head('Display types', 'categories');
?>
<h1>Display types</h1>
<p class="muted">These are the categories people pick from (static, animated with music, inflatables…) and filter by on the map. The first type on a display decides its pin icon and color.</p>

<div class="box form">
  <h2>Add a new type</h2>
  <form method="post" class="cat-row" style="border:0;padding:0">
    <?= csrf_field() ?><input type="hidden" name="do" value="add">
    <label>Emoji <input name="emoji" maxlength="4" value="🎁"></label>
    <label>Name <input name="label" maxlength="40" required placeholder="e.g. Light Tunnel"></label>
    <label>Color <input type="color" name="color" value="#ffd166"></label>
    <label>Order <input name="sort" type="number" value="0"></label>
    <button class="btn primary" type="submit">Add</button>
  </form>
</div>

<div class="box form">
  <h2>Existing types</h2>
  <?php foreach ($cats as $c): ?>
    <div class="cat-wrap">
      <form method="post" class="cat-row" style="border:0;padding:0;flex:1">
        <?= csrf_field() ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <label>Emoji <input name="emoji" maxlength="4" value="<?= e($c['emoji']) ?>"></label>
        <label>Name <small>(<?= (int)$c['n'] ?> in use)</small> <input name="label" maxlength="40" value="<?= e($c['label']) ?>" required></label>
        <label>Color <input type="color" name="color" value="<?= e($c['color']) ?>"></label>
        <label>Order <input type="number" name="sort" value="<?= (int)$c['sort'] ?>"></label>
        <button class="btn" type="submit">Save</button>
      </form>
      <form method="post" data-confirm="Delete &quot;<?= e($c['label']) ?>&quot;? It will be removed from <?= (int)$c['n'] ?> display(s).">
        <?= csrf_field() ?><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <button class="btn ghost" type="submit" title="Delete"><i class="fa-regular fa-trash-can"></i></button>
      </form>
    </div>
  <?php endforeach; ?>
</div>
<?php admin_foot(); ?>
