<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_ui.php';

requireAuth();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_item') {
        $iid   = (int)($_POST['item_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        if ($title) {
            $filename = trim($_POST['existing_filename'] ?? '');
            $type     = $_POST['type'] ?? 'text';
            // Image upload for image-type items
            if (!empty($_FILES['image']['tmp_name'])) {
                $mime = mime_content_type($_FILES['image']['tmp_name']);
                $extMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];
                if (isset($extMap[$mime])) {
                    $filename = 'lib_' . uniqid() . '.' . $extMap[$mime];
                    move_uploaded_file($_FILES['image']['tmp_name'], UPLOADS_DIR . $filename);
                    @chmod(UPLOADS_DIR . $filename, 0644);
                    $type = 'image';
                }
            }
            if ($iid) {
                q('UPDATE library_items SET title=?,keywords=?,category=?,content=?,filename=?,type=? WHERE id=?',
                  [$title, trim($_POST['keywords'] ?? ''), trim($_POST['category'] ?? ''),
                   $_POST['content'] ?? '', $filename, $type, $iid]);
            } else {
                q('INSERT INTO library_items (type,title,keywords,category,content,filename,created_by) VALUES (?,?,?,?,?,?,?)',
                  [$type, $title, trim($_POST['keywords'] ?? ''), trim($_POST['category'] ?? ''),
                   $_POST['content'] ?? '', $filename, currentUserId()]);
            }
            $msg = 'ok:Library item saved.';
        } else {
            $msg = 'err:Title is required.';
        }
    }

    if ($action === 'delete_item') {
        $it = row('SELECT * FROM library_items WHERE id=?', [(int)$_POST['item_id']]);
        if ($it) {
            if ($it['filename'] && file_exists(UPLOADS_DIR . $it['filename'])) @unlink(UPLOADS_DIR . $it['filename']);
            q('DELETE FROM library_items WHERE id=?', [$it['id']]);
            $msg = 'ok:Item deleted.';
        }
    }
}

// ── Search / filter ───────────────────────────────────────────────────────
$search = trim($_GET['q'] ?? '');
$filter = trim($_GET['type'] ?? '');
$sql    = 'SELECT l.*, u.name AS creator FROM library_items l LEFT JOIN users u ON u.id=l.created_by WHERE 1=1';
$params = [];
if ($filter) { $sql .= ' AND l.type=?'; $params[] = $filter; }
if ($search) {
    $sql .= ' AND (l.title LIKE ? OR l.keywords LIKE ? OR l.content LIKE ? OR l.category LIKE ?)';
    $like = "%$search%";
    array_push($params, $like, $like, $like, $like);
}
$sql  .= ' ORDER BY l.created_at DESC LIMIT 200';
$items = rows($sql, $params);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Library — IWW Proposals</title>
  <?= adminStyles() ?>
</head>
<body>
<?= adminNav('library') ?>

<div class="wrap">
  <div style="display:flex;align-items:center;gap:1rem;margin-bottom:.4rem;flex-wrap:wrap">
    <h1 style="font-size:1.3rem;flex:1">Content Library</h1>
    <button class="btn btn-primary" onclick="editItem(null)">+ Add Item</button>
  </div>
  <p style="color:var(--gray);font-size:.84rem;margin-bottom:1.6rem">Reusable text blocks and images — searchable by title, keywords, and content.</p>

  <?php if ($msg): [$kind,$text] = explode(':', $msg, 2); ?>
    <div class="flash flash-<?= $kind ?>"><?= htmlspecialchars($text) ?></div>
  <?php endif; ?>

  <form method="GET" style="display:flex;gap:.7rem;margin-bottom:1.6rem">
    <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search title, keywords, content…"
           style="flex:1;padding:.6rem .95rem;background:var(--card);border:1px solid var(--border);border-radius:8px;color:var(--white);font-size:.9rem">
    <select name="type" style="padding:.6rem .8rem;background:var(--card);border:1px solid var(--border);border-radius:8px;color:var(--white);font-size:.86rem">
      <option value="">All types</option>
      <option value="text"  <?= $filter==='text'?'selected':'' ?>>Text blocks</option>
      <option value="image" <?= $filter==='image'?'selected':'' ?>>Images</option>
    </select>
    <button type="submit" class="btn btn-primary">Search</button>
    <?php if ($search || $filter): ?><a href="library.php" class="btn btn-ghost">Clear</a><?php endif; ?>
  </form>

  <?php if (empty($items)): ?>
    <div style="text-align:center;padding:4rem;color:var(--gray)">
      <?= $search ? 'No items match your search.' : 'Library is empty. Save text blocks from the proposal editor, or add items here.' ?>
    </div>
  <?php else: ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:1.1rem">
      <?php foreach ($items as $it): ?>
        <div class="card" style="padding:1.1rem;display:flex;flex-direction:column;gap:.5rem">
          <div style="display:flex;align-items:center;gap:.5rem">
            <span style="font-size:.64rem;padding:.14rem .5rem;border-radius:20px;font-weight:700;text-transform:uppercase;
                  background:<?= $it['type']==='image'?'rgba(245,200,66,.14)':'rgba(6,196,176,.14)' ?>;
                  color:<?= $it['type']==='image'?'#f5c842':'#06c4b0' ?>">
              <?= $it['type'] ?>
            </span>
            <?php if ($it['category']): ?>
              <span style="font-size:.68rem;color:var(--gray)"><?= htmlspecialchars($it['category']) ?></span>
            <?php endif; ?>
          </div>
          <div style="font-weight:700;font-size:.92rem"><?= htmlspecialchars($it['title']) ?></div>
          <?php if ($it['type'] === 'image' && $it['filename']): ?>
            <img src="<?= UPLOADS_URL . htmlspecialchars($it['filename']) ?>" style="width:100%;border-radius:7px;aspect-ratio:16/10;object-fit:cover">
          <?php else: ?>
            <div style="font-size:.78rem;color:var(--light);line-height:1.5;max-height:72px;overflow:hidden">
              <?= htmlspecialchars(mb_substr($it['content'], 0, 180)) ?>…
            </div>
          <?php endif; ?>
          <?php if ($it['keywords']): ?>
            <div style="font-size:.7rem;color:var(--teal)">🏷 <?= htmlspecialchars($it['keywords']) ?></div>
          <?php endif; ?>
          <div style="display:flex;gap:.5rem;margin-top:auto;padding-top:.5rem;align-items:center">
            <button class="btn btn-ghost btn-sm" onclick='editItem(<?= json_encode([
                'id'=>$it['id'],'type'=>$it['type'],'title'=>$it['title'],'keywords'=>$it['keywords'],
                'category'=>$it['category'],'content'=>$it['content'],'filename'=>$it['filename']
            ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
            <form method="POST" onsubmit="return confirm('Delete this item?')" style="margin-left:auto">
              <input type="hidden" name="action" value="delete_item">
              <input type="hidden" name="item_id" value="<?= $it['id'] ?>">
              <button type="submit" class="btn btn-danger btn-sm">Delete</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<!-- Edit modal -->
<div class="modal-bg" id="edit-modal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <h2 style="font-size:1.1rem;margin-bottom:1.2rem" id="edit-title">Add Library Item</h2>
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="action" value="save_item">
      <input type="hidden" name="item_id" id="f-id" value="0">
      <input type="hidden" name="existing_filename" id="f-filename" value="">
      <div class="field">
        <label>Type</label>
        <select name="type" id="f-type" onchange="toggleType()">
          <option value="text">Text block</option>
          <option value="image">Image</option>
        </select>
      </div>
      <div class="field"><label>Title *</label><input type="text" name="title" id="f-title" required></div>
      <div class="field"><label>Keywords (comma-separated, for search)</label><input type="text" name="keywords" id="f-keywords"></div>
      <div class="field"><label>Category</label><input type="text" name="category" id="f-category" placeholder="e.g. About Us, Process, Guarantees"></div>
      <div class="field" id="row-content"><label>Text Content</label><textarea name="content" id="f-content" rows="8"></textarea></div>
      <div class="field" id="row-image" style="display:none">
        <label>Image File</label>
        <input type="file" name="image" accept="image/*">
        <div id="f-preview" style="margin-top:.5rem"></div>
      </div>
      <div style="display:flex;gap:.75rem;justify-content:flex-end;margin-top:1.2rem">
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('edit-modal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Item</button>
      </div>
    </form>
  </div>
</div>

<script>
function editItem(it) {
  document.getElementById('edit-title').textContent = it ? 'Edit Library Item' : 'Add Library Item';
  document.getElementById('f-id').value       = it ? it.id : 0;
  document.getElementById('f-type').value     = it ? it.type : 'text';
  document.getElementById('f-title').value    = it ? it.title : '';
  document.getElementById('f-keywords').value = it ? it.keywords : '';
  document.getElementById('f-category').value = it ? it.category : '';
  document.getElementById('f-content').value  = it ? it.content : '';
  document.getElementById('f-filename').value = it ? (it.filename || '') : '';
  document.getElementById('f-preview').innerHTML = (it && it.filename)
    ? '<img src="<?= UPLOADS_URL ?>' + it.filename + '" style="max-height:90px;border-radius:6px">' : '';
  toggleType();
  document.getElementById('edit-modal').classList.add('open');
}
function toggleType() {
  const isImg = document.getElementById('f-type').value === 'image';
  document.getElementById('row-content').style.display = isImg ? 'none' : 'block';
  document.getElementById('row-image').style.display   = isImg ? 'block' : 'none';
}
</script>
</body></html>
